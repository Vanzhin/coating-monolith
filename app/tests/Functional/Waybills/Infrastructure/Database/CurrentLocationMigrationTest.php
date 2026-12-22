<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Database;

use App\Shared\Infrastructure\Database\Migrations\Version20261121000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000001;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000002;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000003;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000004;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000005;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000006;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000007;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000008;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000009;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000010;
use App\Shared\Infrastructure\Database\Migrations\Version20261130000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261208000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261210000000;
use App\Waybills\Domain\Aggregate\Route\Location;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class CurrentLocationMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        self::assertSame('test_db', $this->connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $this->connection->getParams()['dbname'] ?? null);
        foreach ([
            Version20261121000000::class,
            Version20261121000001::class,
            Version20261121000002::class,
            Version20261121000003::class,
            Version20261121000004::class,
            Version20261121000005::class,
            Version20261121000006::class,
            Version20261121000007::class,
            Version20261121000008::class,
            Version20261121000009::class,
            Version20261121000010::class,
            Version20261130000000::class,
            Version20261208000000::class,
        ] as $migrationClass) {
            $this->apply($migrationClass);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        parent::tearDown();
    }

    public function test_vehicle_without_approved_trips_takes_its_initial_location(): void
    {
        $initial = $this->historicalLocation('Россия', 'База', 'Складская', '1', latitude: 56.8, longitude: 60.6, id: Uuid::v7());
        $vehicleId = $this->insertVehicle($initial);
        $this->insertTrip($vehicleId, null, '2026-01-10', $this->historicalLocation('Россия', 'Черновик'), draft: true);

        $this->applyMigration();

        self::assertEquals($this->locationArray($initial), $this->currentLocation($vehicleId));
    }

    public function test_last_approved_trip_wins_over_a_later_draft(): void
    {
        $initial = $this->historicalLocation('Россия', 'База');
        $vehicleId = $this->insertVehicle($initial);
        $approved = $this->historicalLocation('Россия', 'Курган', 'Пичугина', '6 к 2', latitude: 55.44, longitude: 65.34, id: Uuid::v7());
        $approvedTrip = $this->insertTrip($vehicleId, null, '2026-01-10', $approved);
        $this->insertTrip($vehicleId, $approvedTrip, '2026-01-11', $this->historicalLocation('Россия', 'Черновик'), draft: true);

        $this->applyMigration();

        self::assertEquals($this->locationArray($approved), $this->currentLocation($vehicleId));
    }

    public function test_several_trips_on_the_same_day_follow_the_chain_not_the_date(): void
    {
        $vehicleId = $this->insertVehicle($this->historicalLocation('Россия', 'База'));
        $first = $this->insertTrip($vehicleId, null, '2026-01-10', $this->historicalLocation('Россия', 'Первая'));
        $middle = $this->insertTrip($vehicleId, $first, '2026-01-10', $this->historicalLocation('Россия', 'Средняя'));
        $last = $this->historicalLocation('Россия', 'Последняя');
        $this->insertTrip($vehicleId, $middle, '2026-01-10', $last);

        $this->applyMigration();

        self::assertEquals($this->locationArray($last), $this->currentLocation($vehicleId));
    }

    public function test_migrated_point_keeps_the_complete_location_snapshot(): void
    {
        $vehicleId = $this->insertVehicle($this->historicalLocation('Россия', 'База'));
        $point = $this->historicalLocation('Россия', 'Екатеринбург', 'Ирбитская', '8', 'Склад', latitude: 56.8, longitude: 60.6, id: Uuid::v7());
        $this->insertTrip($vehicleId, null, '2026-01-10', $point);

        $this->applyMigration();

        self::assertEquals($this->locationArray($point), $this->currentLocation($vehicleId));
    }

    public function test_repeated_migration_keeps_the_backfilled_point(): void
    {
        $vehicleId = $this->insertVehicle($this->historicalLocation('Россия', 'База'));
        $point = $this->historicalLocation('Россия', 'Курган');
        $this->insertTrip($vehicleId, null, '2026-01-10', $point);

        $this->applyMigration();
        $this->applyMigration();

        self::assertEquals($this->locationArray($point), $this->currentLocation($vehicleId));
    }

    public function test_approved_trip_pointing_to_a_draft_stops_the_migration_without_changes(): void
    {
        $vehicleId = $this->insertVehicle($this->historicalLocation('Россия', 'База'));
        $draft = $this->insertTrip($vehicleId, null, '2026-01-10', $this->historicalLocation('Россия', 'Черновик'), draft: true);
        $this->insertTrip($vehicleId, $draft, '2026-01-11', $this->historicalLocation('Россия', 'Утверждённая'));

        $before = $this->connection->fetchAssociative('SELECT initial_at, initial_location::text FROM waybills_vehicle WHERE id = ?', [$vehicleId]);

        try {
            $this->applyMigration();
            self::fail('Повреждённая цепочка должна остановить миграцию.');
        } catch (DriverException $exception) {
            self::assertSame('P0001', $exception->getSQLState());
            self::assertStringContainsString('неутверждённую', $exception->getMessage());
        }

        self::assertSame($before, $this->connection->fetchAssociative('SELECT initial_at, initial_location::text FROM waybills_vehicle WHERE id = ?', [$vehicleId]));
        self::assertFalse($this->hasCurrentLocationColumn());
    }

    public function test_cycle_of_approved_trips_stops_the_migration(): void
    {
        $vehicleId = $this->insertVehicle($this->historicalLocation('Россия', 'База'));
        $first = $this->insertTrip($vehicleId, null, '2026-01-10', $this->historicalLocation('Россия', 'Первая'));
        $second = $this->insertTrip($vehicleId, $first, '2026-01-11', $this->historicalLocation('Россия', 'Вторая'));
        $this->connection->executeStatement('UPDATE waybills_route_log SET previous_id = ? WHERE id = ?', [$second, $first]);

        try {
            $this->applyMigration();
            self::fail('Цикл в цепочке должен остановить миграцию.');
        } catch (DriverException $exception) {
            self::assertSame('P0001', $exception->getSQLState());
            self::assertStringContainsString('цепочка поездок', $exception->getMessage());
        }

        self::assertFalse($this->hasCurrentLocationColumn());
    }

    private function historicalLocation(string $country, string $city, string $street = '', string $house = '', ?string $enterprise = null, ?float $latitude = null, ?float $longitude = null, ?Uuid $id = null): Location
    {
        return Location::fromArray([
            'country' => $country, 'city' => $city, 'street' => $street, 'house' => $house,
            'enterprise' => $enterprise, 'latitude' => $latitude, 'longitude' => $longitude,
            'id' => null === $id ? null : (string) $id,
        ]);
    }

    private function applyMigration(): void
    {
        $this->apply(Version20261210000000::class);
    }

    /**
     * @param class-string<AbstractMigration> $migrationClass
     */
    private function apply(string $migrationClass): void
    {
        $migration = new $migrationClass($this->connection, new NullLogger());
        $migration->up(new Schema());
        $this->connection->beginTransaction();
        try {
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    private function insertVehicle(Location $initialLocation): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_vehicle (id, model, registration_number, fuel_types, default_fuel_type, initial_at, initial_location, initial_odometer, initial_fuel_remaining, current_odometer, fuel_remaining)
            VALUES (?, 'Модель', ?, '["АИ-95"]', 'АИ-95', '2026-01-01 00:00:00+00', ?::jsonb, 0, 0, 0, 0)
            SQL, [$id, 'a'.$this->registrationSuffix().'bc77', json_encode($this->locationArray($initialLocation), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        return $id;
    }

    private function insertTrip(string $vehicleId, ?string $previousId, string $date, Location $destination, bool $draft = false): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_route_log (id, vehicle_id, previous_id, occurred_at, location, enterprise, distance, origin)
            VALUES (?, ?, ?, ?, ?::jsonb, NULL, 1, 'manual')
            SQL, [$id, $vehicleId, $previousId, $date, json_encode($this->locationArray($destination), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        if ($draft) {
            $this->connection->executeStatement('UPDATE waybills_route_log SET draft_waybill_id = ? WHERE id = ?', [$this->draftId($vehicleId), $id]);
        }

        return $id;
    }

    private function draftId(string $vehicleId): string
    {
        $id = (string) Uuid::v7();
        $this->connection->insert('waybills_waybill', [
            'id' => $id,
            'vehicle_id' => $vehicleId,
            'number' => 1,
            'period_from' => '2026-01-10T00:00:00.000000+00:00|UTC',
            'period_to' => '2026-01-10T23:59:59.000000+00:00|UTC',
            'locked' => false,
            'route_present' => true,
            'odometer_start' => 0,
            'odometer_end' => 0,
            'fuel_start' => 0,
            'fuel' => '{"initial":0,"remaining":0,"type":"АИ-95","refuelings":null}',
            'absences' => '[]',
        ], ['locked' => Types::BOOLEAN, 'route_present' => Types::BOOLEAN]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function locationArray(Location $location): array
    {
        return json_decode((string) json_encode($location, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function currentLocation(string $vehicleId): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT current_location::text FROM waybills_vehicle WHERE id = ?', [$vehicleId]), true, flags: JSON_THROW_ON_ERROR);
    }

    private function hasCurrentLocationColumn(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('waybills_vehicle') AND attname = 'current_location' AND NOT attisdropped)");
    }

    private function registrationSuffix(): string
    {
        static $sequence = 100;
        ++$sequence;

        return sprintf('%03d', $sequence);
    }
}
