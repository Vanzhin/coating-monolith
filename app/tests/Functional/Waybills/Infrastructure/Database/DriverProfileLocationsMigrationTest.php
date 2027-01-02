<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Database;

use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261224000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261230000000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class DriverProfileLocationsMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('CREATE TEMPORARY TABLE waybills_driver_profile (id UUID PRIMARY KEY, owner_id TEXT NOT NULL UNIQUE, route_settings JSONB NOT NULL)');
        $this->connection->executeStatement('SET LOCAL search_path TO pg_temp');
        foreach ([Version20261122000000::class, Version20261224000000::class] as $class) {
            $migration = new $class($this->connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function test_moves_base_and_destinations_without_losing_duplicates(): void
    {
        $profile = (string) Uuid::v7();
        $base = $this->insertLocation('owner');
        $destination = $this->insertLocation('owner');
        $unused = $this->insertLocation('owner');
        $addressBefore = $this->connection->fetchAssociative('SELECT country, city, city_type, street, street_type, house, enterprise, latitude, longitude FROM waybills_location WHERE id = ?', [$destination]);
        $this->insertProfile($profile, 'owner', $base, [
            ['location' => ['id' => $destination], 'distance' => 12, 'enterprise' => null],
            ['location' => ['id' => $destination], 'distance' => 24, 'enterprise' => null],
        ]);

        $this->migrate();
        $this->migrate();

        self::assertSame($base, $this->connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile WHERE id = ?', [$profile]));
        $rows = $this->connection->fetchAllAssociative('SELECT id, location_id, distance FROM waybills_driver_destination ORDER BY distance');
        self::assertCount(2, $rows);
        self::assertSame([$destination, $destination], array_column($rows, 'location_id'));
        self::assertSame([12, 24], array_map('intval', array_column($rows, 'distance')));
        foreach ($rows as $row) {
            self::assertInstanceOf(UuidV7::class, Uuid::fromString($row['id']));
        }
        self::assertSame([$profile, $profile, $profile], $this->connection->fetchFirstColumn('SELECT profile_id FROM waybills_location ORDER BY id'));
        self::assertSame($profile, $this->connection->fetchOne('SELECT profile_id FROM waybills_location WHERE id = ?', [$unused]));
        self::assertSame($addressBefore, $this->connection->fetchAssociative('SELECT country, city, city_type, street, street_type, house, enterprise, latitude, longitude FROM waybills_location WHERE id = ?', [$destination]));
        self::assertFalse($this->hasLegacyColumn());
        self::assertFalse($this->hasColumn('waybills_location', 'owner_id'));
        self::assertFalse($this->hasColumn('waybills_driver_destination', 'driver_profile_id'));
    }

    public function test_missing_location_stops_before_changing_the_schema(): void
    {
        $profile = (string) Uuid::v7();
        $base = $this->insertLocation('owner');
        $this->insertProfile($profile, 'owner', $base, [['location' => ['id' => (string) Uuid::v7()], 'distance' => 12]]);
        $before = $this->connection->fetchOne('SELECT route_settings::text FROM waybills_driver_profile WHERE id = ?', [$profile]);

        try {
            $this->migrate();
            self::fail('Миграция должна остановиться при отсутствии адреса.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('отсутствует в справочнике', $exception->getMessage());
        }

        self::assertTrue($this->hasLegacyColumn());
        self::assertSame($before, $this->connection->fetchOne('SELECT route_settings::text FROM waybills_driver_profile WHERE id = ?', [$profile]));
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('waybills_driver_destination')"));
    }

    public function test_location_without_owner_profile_stops_migration(): void
    {
        $orphan = $this->insertLocation('owner-without-profile');

        try {
            $this->migrate();
            self::fail('Адрес без профиля должен остановить миграцию.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('нет профиля владельца', $exception->getMessage());
        }

        self::assertTrue($this->hasLegacyColumn());
        self::assertSame('owner-without-profile', $this->connection->fetchOne('SELECT owner_id FROM waybills_location WHERE id = ?', [$orphan]));
        self::assertFalse($this->hasColumn('waybills_location', 'profile_id'));
    }

    public function test_location_of_another_profile_stops_migration(): void
    {
        $firstProfile = (string) Uuid::v7();
        $secondProfile = (string) Uuid::v7();
        $firstBase = $this->insertLocation('first');
        $secondBase = $this->insertLocation('second');
        $this->insertProfile($firstProfile, 'first', $firstBase, [['location' => ['id' => $secondBase], 'distance' => 12]]);
        $this->insertProfile($secondProfile, 'second', $secondBase, []);

        try {
            $this->migrate();
            self::fail('Чужой адрес не должен переноситься как направление профиля.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('принадлежит другому профилю', $exception->getMessage());
        }

        self::assertTrue($this->hasLegacyColumn());
        self::assertSame('second', $this->connection->fetchOne('SELECT owner_id FROM waybills_location WHERE id = ?', [$secondBase]));
        self::assertFalse($this->hasColumn('waybills_location', 'profile_id'));
    }

    public function test_base_of_another_profile_stops_migration(): void
    {
        $firstProfile = (string) Uuid::v7();
        $secondProfile = (string) Uuid::v7();
        $foreignBase = $this->insertLocation('second');
        $this->insertProfile($firstProfile, 'first', $foreignBase, []);
        $this->insertProfile($secondProfile, 'second', $foreignBase, []);

        try {
            $this->migrate();
            self::fail('Чужой адрес не должен переноситься как база профиля.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('принадлежит другому профилю', $exception->getMessage());
        }

        self::assertTrue($this->hasLegacyColumn());
        self::assertFalse($this->hasColumn('waybills_location', 'profile_id'));
    }

    public function test_empty_catalog_allows_profile_without_base(): void
    {
        $this->migrate();
        $profile = (string) Uuid::v7();
        $this->connection->insert('waybills_driver_profile', ['id' => $profile, 'owner_id' => 'owner']);

        self::assertNull($this->connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile WHERE id = ?', [$profile]));
    }

    public function test_address_uniqueness_is_scoped_to_profile(): void
    {
        $first = $this->insertLocation('first');
        $second = $this->insertLocation('second');
        $this->connection->executeStatement('UPDATE waybills_location SET house = (SELECT house FROM waybills_location WHERE id = ?) WHERE id = ?', [$first, $second]);
        $this->insertProfile((string) Uuid::v7(), 'first', $first, []);
        $this->insertProfile((string) Uuid::v7(), 'second', $second, []);
        $this->migrate();
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM waybills_location'));

        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement(<<<'SQL'
                INSERT INTO waybills_location (id, profile_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude, created_at, updated_at)
                SELECT ?, profile_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude, created_at, updated_at
                FROM waybills_location WHERE id = ?
                SQL, [(string) Uuid::v7(), $first]);
            self::fail('Одинаковый адрес одного профиля должен быть уникален.');
        } catch (UniqueConstraintViolationException) {
            $this->connection->rollBack();
        }
    }

    private function migrate(): void
    {
        $migration = new Version20261230000000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $query->getStatement());
            $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
            $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
        }
    }

    private function insertLocation(string $owner): string
    {
        $id = (string) Uuid::v7();
        $this->connection->insert('waybills_location', [
            'id' => $id, 'owner_id' => $owner, 'country' => 'Россия', 'city' => 'Москва', 'city_type' => 'city',
            'street' => 'Ленина', 'house' => substr($id, -8), 'created_at' => '2026-01-01 00:00:00+00', 'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        return $id;
    }

    /** @param list<array<string, mixed>> $destinations */
    private function insertProfile(string $id, string $owner, string $base, array $destinations): void
    {
        $settings = json_encode(['base' => ['id' => $base], 'destinations' => $destinations], JSON_THROW_ON_ERROR);
        $this->connection->insert('waybills_driver_profile', ['id' => $id, 'owner_id' => $owner, 'route_settings' => $settings]);
    }

    private function hasLegacyColumn(): bool
    {
        return $this->hasColumn('waybills_driver_profile', 'route_settings');
    }

    private function hasColumn(string $table, string $column): bool
    {
        return (bool) $this->connection->fetchOne('SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = ?::regclass AND attname = ? AND NOT attisdropped)', [$table, $column]);
    }
}
