<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Database;

use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261224000000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class StreetTypeMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->apply(new Version20261122000000($this->connection, new NullLogger()), temporary: true);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function test_legacy_rows_survive_repeated_migration_and_types_are_distinct(): void
    {
        $this->insert('018f0000-0000-7000-8000-000000000001', 'owner', null, 'ул. Лесная', str_repeat('А', 25));
        $before = $this->connection->fetchAssociative('SELECT * FROM waybills_location');

        $this->migrate();
        $this->migrate();

        $after = $this->connection->fetchAssociative('SELECT * FROM waybills_location');
        self::assertNull($after['street_type']);
        unset($after['street_type']);
        self::assertSame($before, $after);
        $this->insert('018f0000-0000-7000-8000-000000000002', 'owner', 'street');
        $this->insert('018f0000-0000-7000-8000-000000000003', 'owner', 'avenue');
        $this->insert('018f0000-0000-7000-8000-000000000004', 'other', 'street');
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM waybills_location'));
        $this->connection->executeStatement("UPDATE waybills_location SET street_type = 'lane' WHERE id = '018f0000-0000-7000-8000-000000000003'");
        self::assertSame('lane', $this->connection->fetchOne("SELECT street_type FROM waybills_location WHERE id = '018f0000-0000-7000-8000-000000000003'"));
    }

    public function test_unique_index_rejects_same_owner_and_type(): void
    {
        $this->migrate();
        $this->insert('018f0000-0000-7000-8000-000000000001', 'owner', 'street');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->insert('018f0000-0000-7000-8000-000000000002', 'owner', 'street');
    }

    public function test_index_distinguishes_enterprise_and_zero_coordinates(): void
    {
        $this->migrate();
        $this->insert('018f0000-0000-7000-8000-000000000001', 'owner', 'street');
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_location (id, owner_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude, created_at, updated_at)
            SELECT '018f0000-0000-7000-8000-000000000002', owner_id, country, city, city_type, street_type, street, house, 'Склад', latitude, longitude, created_at, updated_at FROM waybills_location
            SQL);
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_location (id, owner_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude, created_at, updated_at)
            SELECT '018f0000-0000-7000-8000-000000000003', owner_id, country, city, city_type, street_type, street, house, enterprise, 0, 0, created_at, updated_at FROM waybills_location WHERE enterprise IS NULL
            SQL);
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM waybills_location'));
    }

    public function test_database_rejects_unbounded_or_unknown_type(): void
    {
        $this->migrate();
        $this->expectException(DriverException::class);
        $this->insert('018f0000-0000-7000-8000-000000000001', 'owner', str_repeat('x', 5000));
    }

    #[DataProvider('oversizedLegacyFields')]
    public function test_migration_rejects_oversized_legacy_data_without_changing_it(string $field, int $length): void
    {
        $id = '018f0000-0000-7000-8000-000000000001';
        $this->insert($id, 'owner', null);
        $value = str_repeat('Я', $length);
        $this->connection->update('waybills_location', [$field => $value], ['id' => $id]);
        $this->connection->beginTransaction();
        try {
            $this->migrate();
            self::fail('Миграция должна отклонить недопустимую длину.');
        } catch (DriverException $exception) {
            self::assertStringContainsString('превышает допустимую длину', $exception->getMessage());
            $this->connection->rollBack();
        }
        self::assertSame($value, $this->connection->fetchOne('SELECT '.$field.' FROM waybills_location WHERE id = ?', [$id]));
        self::assertFalse((bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'waybills_location'::regclass AND attname = 'street_type' AND NOT attisdropped)"));
    }

    /** @return iterable<array{string, int}> */
    public static function oversizedLegacyFields(): iterable
    {
        yield ['owner_id', 37];
        yield ['country', 256];
        yield ['city', 256];
        yield ['street', 256];
        yield ['house', 26];
        yield ['enterprise', 256];
    }

    #[DataProvider('oversizedDatabaseFields')]
    public function test_database_rejects_oversized_fields(string $field, int $length): void
    {
        $this->migrate();
        $id = '018f0000-0000-7000-8000-000000000001';
        $this->insert($id, 'owner', 'street');
        $this->expectException(DriverException::class);
        $this->connection->update('waybills_location', [$field => str_repeat('Я', $length)], ['id' => $id]);
    }

    /** @return iterable<array{string, int}> */
    public static function oversizedDatabaseFields(): iterable
    {
        yield from self::oversizedLegacyFields();
        yield ['city_type', 256];
    }

    public function test_hash_preserves_null_zero_and_field_boundaries(): void
    {
        $this->migrate();
        $this->insert('018f0000-0000-7000-8000-000000000001', 'owner', 'street');
        $this->connection->executeStatement('UPDATE waybills_location SET latitude = 0, longitude = 0, enterprise = NULL');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_location (id, owner_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude, created_at, updated_at)
            SELECT '018f0000-0000-7000-8000-000000000002', owner_id, country, city, city_type, street_type, street, house, '', '-0'::float8, '-0'::float8, created_at, updated_at FROM waybills_location
            SQL);
    }

    public function test_hash_is_unambiguous_for_delimiters_and_null_city_type(): void
    {
        $this->migrate();
        self::assertTrue((bool) $this->connection->fetchOne(<<<'SQL'
            SELECT pg_temp.waybills_location_address_hash('owner', 'ab', 'c', NULL, NULL, 'street', '1', NULL, NULL, NULL)
                 = pg_temp.waybills_location_address_hash('owner', 'ab', 'c', '', '', 'street', '1', '', NULL, NULL)
            SQL));
        self::assertFalse((bool) $this->connection->fetchOne(<<<'SQL'
            SELECT pg_temp.waybills_location_address_hash('owner', 'ab', 'c', NULL, NULL, 'street', '1', NULL, NULL, NULL)
                 = pg_temp.waybills_location_address_hash('owner', 'a', 'bc', NULL, NULL, 'street', '1', NULL, NULL, NULL)
            SQL));
    }

    public function test_multibyte_maximum_values_fit_the_real_unique_index(): void
    {
        $this->migrate();
        $text = '';
        for ($i = 0; $i < 870; ++$i) {
            $text .= mb_chr(0x4E00 + ($i * 79) % 20900);
        }
        $this->connection->insert('waybills_location', [
            'id' => '018f0000-0000-7000-8000-000000000001', 'owner_id' => str_repeat('o', 36),
            'country' => mb_substr($text, 0, 255), 'city' => mb_substr($text, 255, 255),
            'city_type' => 'urban_settlement', 'street_type' => 'boulevard', 'street' => mb_substr($text, 510, 80),
            'house' => mb_substr($text, 590, 25), 'enterprise' => mb_substr($text, 615, 255),
            'latitude' => 0, 'longitude' => 0, 'created_at' => '2026-01-01 00:00:00+00', 'updated_at' => '2026-01-01 00:00:00+00',
        ]);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM waybills_location'));
        self::assertSame(32, (int) $this->connection->fetchOne('SELECT octet_length(pg_temp.waybills_location_address_hash(owner_id, country, city, city_type, street_type, street, house, enterprise, latitude, longitude)) FROM waybills_location'));
    }

    public function test_rollback_refuses_to_discard_a_street_type(): void
    {
        $this->migrate();
        $this->insert('018f0000-0000-7000-8000-000000000001', 'owner', 'street');
        $migration = new Version20261224000000($this->connection, new NullLogger());
        $migration->down(new Schema());
        $this->expectException(DriverException::class);
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement(str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $query->getStatement()));
        }
    }

    private function migrate(): void
    {
        $this->apply(new Version20261224000000($this->connection, new NullLogger()));
    }

    private function apply(AbstractMigration $migration, bool $temporary = false): void
    {
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $sql = $temporary ? str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement()) : $query->getStatement();
            $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
            $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
        }
    }

    private function insert(string $id, string $owner, ?string $streetType, string $street = 'Лесная', string $house = '2'): void
    {
        $hasStreetType = (bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'waybills_location'::regclass AND attname = 'street_type' AND NOT attisdropped)");
        $data = ['id' => $id, 'owner_id' => $owner, 'country' => 'Россия', 'city' => 'Москва', 'city_type' => 'city', 'street' => $street, 'house' => $house, 'created_at' => '2026-01-01 00:00:00+00', 'updated_at' => '2026-01-01 00:00:00+00'];
        if ($hasStreetType) {
            $data['street_type'] = $streetType;
        }
        $this->connection->insert('waybills_location', $data);
    }
}
