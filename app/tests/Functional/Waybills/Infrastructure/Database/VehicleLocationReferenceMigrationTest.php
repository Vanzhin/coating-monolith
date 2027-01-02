<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Database;

use App\Shared\Infrastructure\Database\Migrations;
use App\Shared\Infrastructure\Database\Migrations\Version20261231000000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class VehicleLocationReferenceMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        self::assertSame('test_db', $this->connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $this->connection->getParams()['dbname'] ?? null);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('CREATE TEMPORARY TABLE migration_test_marker (id INT)');
        $this->connection->executeStatement('SET LOCAL search_path TO pg_temp');
        foreach ([
            Migrations\Version20261121000000::class, Migrations\Version20261121000001::class,
            Migrations\Version20261121000002::class, Migrations\Version20261121000003::class,
            Migrations\Version20261121000004::class, Migrations\Version20261121000005::class,
            Migrations\Version20261121000006::class, Migrations\Version20261121000007::class,
            Migrations\Version20261121000008::class, Migrations\Version20261121000009::class,
            Migrations\Version20261121000010::class, Migrations\Version20261130000000::class,
            Migrations\Version20261208000000::class, Migrations\Version20261210000000::class,
            Migrations\Version20261212000000::class,
        ] as $class) {
            $this->applyMigration(new $class($this->connection, new NullLogger()));
        }
        $this->connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE waybills_location (
                id UUID PRIMARY KEY, profile_id UUID NOT NULL REFERENCES waybills_driver_profile(id),
                country VARCHAR(255) NOT NULL, city VARCHAR(255) NOT NULL, city_type VARCHAR(255),
                street VARCHAR(255) NOT NULL, street_type TEXT, house VARCHAR(25) NOT NULL,
                enterprise VARCHAR(255), latitude DOUBLE PRECISION, longitude DOUBLE PRECISION,
                created_at TIMESTAMPTZ NOT NULL, updated_at TIMESTAMPTZ NOT NULL
            )
            SQL);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->close();
        parent::tearDown();
    }

    public function test_preserves_only_needed_departures_and_migrates_current_reference(): void
    {
        $location = $this->location();
        $initial = '{"country":"Россия","city":"Старая база","street":"","house":"","latitude":0,"longitude":0}';
        $vehicle = $this->vehicle($initial, '{"id":"'.$location.'","city":"Изменённая"}');
        $rootSheet = $this->sheet($vehicle, '2026-01-01', '2026-01-02');
        $root = $this->trip($vehicle, null, '2026-01-01');
        $second = $this->trip($vehicle, $root, '2026-01-01');
        $laterSheet = $this->sheet($vehicle, '2026-01-03', '2026-01-03');
        $last = $this->trip($vehicle, $second, '2026-01-03');
        $emptySheet = $this->sheet($vehicle, '2026-01-04', '2026-01-04');
        $fixed = '{"country":"Другой снимок","city":null,"street":"","house":""}';
        $fixedSheet = $this->sheet($vehicle, '2026-01-05', '2026-01-05', departure: $fixed);
        $draftSheet = $this->sheet($vehicle, '2026-01-06', '2026-01-06', locked: false);
        $this->trip($vehicle, $last, '2026-01-06', $draftSheet);
        $beforeTrips = $this->connection->fetchAllAssociative('SELECT * FROM waybills_route_log ORDER BY id');
        $beforeLocations = $this->connection->fetchAllAssociative('SELECT * FROM waybills_location ORDER BY id');

        $this->migrate();
        $this->migrate();

        self::assertSame($location, $this->connection->fetchOne('SELECT current_location_id FROM waybills_vehicle WHERE id = ?', [$vehicle]));
        self::assertTrue($this->jsonEquals($initial, $rootSheet));
        self::assertTrue($this->jsonEquals($initial, $emptySheet));
        self::assertTrue($this->jsonEquals($fixed, $fixedSheet));
        self::assertNull($this->departure($laterSheet));
        self::assertNull($this->departure($draftSheet));
        self::assertSame($beforeTrips, $this->connection->fetchAllAssociative('SELECT * FROM waybills_route_log ORDER BY id'));
        self::assertSame($beforeLocations, $this->connection->fetchAllAssociative('SELECT * FROM waybills_location ORDER BY id'));
        self::assertFalse($this->hasColumn('initial_location'));
        self::assertFalse($this->hasColumn('current_location'));
        self::assertTrue($this->hasColumn('current_location_id'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_constraint WHERE conrelid = 'waybills_vehicle'::regclass AND confrelid = 'waybills_location'::regclass AND contype = 'f'"));
        $this->connection->executeStatement('SAVEPOINT foreign_key_test');
        try {
            $this->connection->executeStatement('UPDATE waybills_vehicle SET current_location_id = ? WHERE id = ?', [(string) Uuid::v7(), $vehicle]);
            self::fail('Внешний ключ должен запрещать отсутствующую точку.');
        } catch (DriverException) {
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT foreign_key_test');
        }
    }

    public function test_root_is_determined_by_previous_link_not_a_vehicle_trip_outside_the_period(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $first = $this->trip($vehicle, null, '2026-01-01');
        $rootSheet = $this->sheet($vehicle, '2026-01-01', '2026-01-01');
        $sheet = $this->sheet($vehicle, '2026-01-02', '2026-01-03');
        $middle = $this->trip($vehicle, $first, '2026-01-02');
        $this->trip($vehicle, $middle, '2026-02-01');

        $this->migrate();

        self::assertNull($this->departure($sheet));
        self::assertTrue($this->jsonEquals('{"country":"Россия","city":null,"street":"","house":""}', $rootSheet));
    }

    public function test_approved_root_without_a_sheet_stops_without_changes(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $root = $this->trip($vehicle, null, '2026-01-01');
        $sheet = $this->sheet($vehicle, '2026-01-02', '2026-01-02');
        $before = $this->connection->fetchAssociative('SELECT initial_location::text, current_location::text FROM waybills_vehicle WHERE id = ?', [$vehicle]);
        $beforeTrip = $this->connection->fetchAssociative('SELECT * FROM waybills_route_log WHERE id = ?', [$root]);
        $this->connection->executeStatement('SAVEPOINT migration_attempt');
        try {
            $this->migrate();
            self::fail('Осиротевший корень должен остановить миграцию.');
        } catch (DriverException $exception) {
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT migration_attempt');
            self::assertStringContainsString($vehicle, $exception->getMessage());
            self::assertStringContainsString($root, $exception->getMessage());
        }
        self::assertSame($before, $this->connection->fetchAssociative('SELECT initial_location::text, current_location::text FROM waybills_vehicle WHERE id = ?', [$vehicle]));
        self::assertSame($beforeTrip, $this->connection->fetchAssociative('SELECT * FROM waybills_route_log WHERE id = ?', [$root]));
        self::assertNull($this->departure($sheet));
        self::assertFalse($this->hasColumn('current_location_id'));
    }

    public function test_approved_root_in_multiple_sheets_stops_even_with_saved_snapshots(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $root = $this->trip($vehicle, null, '2026-01-01');
        $snapshot = '{"country":"Снимок"}';
        $this->sheet($vehicle, '2026-01-01', '2026-01-01', departure: $snapshot);
        $this->sheet($vehicle, '2026-01-01', '2026-01-02', departure: $snapshot);
        $this->connection->executeStatement('SAVEPOINT migration_attempt');
        try {
            $this->migrate();
            self::fail('Корень нескольких листов должен остановить миграцию.');
        } catch (DriverException $exception) {
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT migration_attempt');
            self::assertStringContainsString($vehicle, $exception->getMessage());
            self::assertStringContainsString($root, $exception->getMessage());
        }
        self::assertTrue($this->hasColumn('initial_location'));
        self::assertFalse($this->hasColumn('current_location_id'));
    }

    public function test_draft_root_without_an_approved_sheet_does_not_block_migration(): void
    {
        $location = $this->location();
        $vehicle = $this->vehicle('{"country":"Старая"}', '{"id":"'.$location.'"}');
        $draft = $this->sheet($vehicle, '2026-01-01', '2026-01-01', locked: false);
        $root = $this->trip($vehicle, null, '2026-01-01', $draft);
        $beforeTrip = $this->connection->fetchAssociative('SELECT * FROM waybills_route_log WHERE id = ?', [$root]);

        $this->migrate();

        self::assertSame($location, $this->connection->fetchOne('SELECT current_location_id FROM waybills_vehicle WHERE id = ?', [$vehicle]));
        self::assertSame($beforeTrip, $this->connection->fetchAssociative('SELECT * FROM waybills_route_log WHERE id = ?', [$root]));
        self::assertNull($this->departure($draft));
    }

    public function test_existing_root_snapshot_is_not_replaced_and_vehicle_without_trips_is_migrated(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $snapshot = '{"country":"Зафиксированная","city":"История","street":"","house":""}';
        $sheet = $this->sheet($vehicle, '2026-01-01', '2026-01-01', departure: $snapshot);
        $this->trip($vehicle, null, '2026-01-01');
        $location = $this->location();
        $idle = $this->vehicle('{"country":"Старая"}', '{"id":"'.$location.'"}');

        $this->migrate();

        self::assertTrue($this->jsonEquals($snapshot, $sheet));
        self::assertSame($location, $this->connection->fetchOne('SELECT current_location_id FROM waybills_vehicle WHERE id = ?', [$idle]));
    }

    public function test_missing_invalid_and_unknown_current_ids_stop_without_any_changes(): void
    {
        foreach (['{}', '{"id":null}', '{"id":123}', '{"id":"wrong"}', '{"id":"'.Uuid::v7().'"}'] as $current) {
            $this->connection->executeStatement('SAVEPOINT test_case');
            $vehicle = $this->vehicle('{"country":"Старый"}', $current);
            $sheet = $this->sheet($vehicle, '2026-01-01', '2026-01-01');
            $this->assertMigrationFailsWithoutChanges($sheet, $vehicle);
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT test_case');
        }
    }

    public function test_disconnected_trips_stop_without_changes(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $sheet = $this->sheet($vehicle, '2026-01-01', '2026-01-03');
        $this->connection->executeStatement('ALTER TABLE waybills_route_log DROP CONSTRAINT uniq_waybills_route_log_previous');
        $this->trip($vehicle, null, '2026-01-01');
        $this->trip($vehicle, null, '2026-01-02');
        $this->assertMigrationFailsWithoutChanges($sheet, $vehicle);
    }

    public function test_cycles_and_foreign_predecessors_stop_without_changes(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $sheet = $this->sheet($vehicle, '2026-01-01', '2026-01-03');
        $first = $this->trip($vehicle, null, '2026-01-01');
        $second = $this->trip($vehicle, $first, '2026-01-01');
        $this->connection->executeStatement('UPDATE waybills_route_log SET previous_id = ? WHERE id = ?', [$second, $first]);
        $this->assertMigrationFailsWithoutChanges($sheet, $vehicle);

        $other = $this->vehicleWithLocation();
        $foreign = $this->trip($other, null, '2025-12-31');
        $this->sheet($other, '2025-12-31', '2025-12-31');
        $this->connection->executeStatement('ALTER TABLE waybills_route_log DROP CONSTRAINT fk_waybills_route_log_previous');
        $this->connection->executeStatement('UPDATE waybills_route_log SET previous_id = ? WHERE id = ?', [$foreign, $first]);
        $this->assertMigrationFailsWithoutChanges($sheet, $vehicle, 'некорректный предшественник');
    }

    public function test_overlapping_sheets_and_trips_without_a_route_stop_without_changes(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $sheet = $this->sheet($vehicle, '2026-01-01', '2026-01-02');
        $this->trip($vehicle, null, '2026-01-01');
        $other = $this->sheet($vehicle, '2026-01-01', '2026-01-01', departure: '{"country":"Снимок"}');
        $this->assertMigrationFailsWithoutChanges($sheet, $vehicle);

        $this->connection->executeStatement('DELETE FROM waybills_waybill WHERE id = ?', [$other]);
        $this->connection->executeStatement('ALTER TABLE waybills_waybill DROP CONSTRAINT chk_waybills_waybill_sealed');
        $this->connection->executeStatement('UPDATE waybills_waybill SET route_present = FALSE WHERE id = ?', [$sheet]);
        $this->assertMigrationFailsWithoutChanges($sheet, $vehicle);
    }

    public function test_failure_after_backfill_rolls_back_all_sheets_and_schema(): void
    {
        $vehicle = $this->vehicleWithLocation();
        $firstSheet = $this->sheet($vehicle, '2026-01-01', '2026-01-01');
        $badSheet = $this->sheet($vehicle, '2026-01-02', '2026-01-02');
        $firstId = '00000000-0000-4000-8000-000000000001';
        $badId = '00000000-0000-4000-8000-000000000002';
        $this->connection->executeStatement('UPDATE waybills_waybill SET id = ? WHERE id = ?', [$firstId, $firstSheet]);
        $this->connection->executeStatement('UPDATE waybills_waybill SET id = ? WHERE id = ?', [$badId, $badSheet]);
        $this->connection->executeStatement('ALTER TABLE waybills_route_log DROP CONSTRAINT uniq_waybills_route_log_previous');
        $this->trip($vehicle, null, '2026-01-02');
        $this->trip($vehicle, null, '2026-01-02');

        $this->assertMigrationFailsWithoutChanges($badId, $vehicle);
        self::assertNull($this->departure($firstId));
    }

    public function test_down_is_irreversible(): void
    {
        $this->expectException(IrreversibleMigration::class);
        (new Version20261231000000($this->connection, new NullLogger()))->down(new Schema());
    }

    private function assertMigrationFailsWithoutChanges(string $sheet, string $vehicle, ?string $message = null): void
    {
        $before = $this->connection->fetchAssociative('SELECT initial_location::text, current_location::text FROM waybills_vehicle WHERE id = ?', [$vehicle]);
        $this->connection->executeStatement('SAVEPOINT migration_attempt');
        try {
            $this->migrate();
            self::fail('Миграция должна остановиться.');
        } catch (DriverException $exception) {
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT migration_attempt');
            if (null !== $message) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
        self::assertSame($before, $this->connection->fetchAssociative('SELECT initial_location::text, current_location::text FROM waybills_vehicle WHERE id = ?', [$vehicle]));
        self::assertNull($this->departure($sheet));
        self::assertFalse($this->hasColumn('current_location_id'));
    }

    private function migrate(): void
    {
        $this->applyMigration(new Version20261231000000($this->connection, new NullLogger()));
    }

    private function applyMigration(AbstractMigration $migration): void
    {
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
            $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
        }
    }

    private function vehicleWithLocation(): string
    {
        return $this->vehicle('{"country":"Россия","city":null,"street":"","house":""}', '{"id":"'.$this->location().'"}');
    }

    private function vehicle(string $initial, string $current): string
    {
        $id = (string) Uuid::v7();
        static $number = 100;
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_vehicle (id, model, registration_number, fuel_types, default_fuel_type, initial_at,
                initial_location, current_location, initial_odometer, initial_fuel_remaining, current_odometer, fuel_remaining)
            VALUES (?, 'Модель', ?, '["АИ-95"]', 'АИ-95', '2026-01-01 00:00:00+00', ?::jsonb, ?::jsonb, 0, 0, 0, 0)
            SQL, [$id, 'a'.++$number.'bc77', $initial, $current]);

        return $id;
    }

    private function location(): string
    {
        $id = (string) Uuid::v7();
        $profile = (string) Uuid::v7();
        $this->connection->insert('waybills_driver_profile', ['id' => $profile, 'owner_id' => $profile, 'driver_details' => '{}', 'route_settings' => '{}']);
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_location (id, profile_id, country, city, street, house, created_at, updated_at)
            VALUES (?, ?, 'Россия', 'Москва', 'Ленина', '1', now(), now())
            SQL, [$id, $profile]);

        return $id;
    }

    private function sheet(string $vehicle, string $from, string $to, bool $locked = true, bool $route = true, ?string $departure = null): string
    {
        $id = (string) Uuid::v7();
        $this->connection->insert('waybills_waybill', [
            'id' => $id, 'vehicle_id' => $vehicle, 'number' => 1, 'locked' => $locked, 'route_present' => $route,
            'period_from' => $from.'T00:00:00.000000+00:00|UTC', 'period_to' => $to.'T23:59:59.999999+00:00|UTC',
            'odometer_start' => 0, 'odometer_end' => 0, 'fuel_start' => 0,
            'fuel' => '{"remaining":0}', 'approved_driver' => $locked ? '{}' : null,
            'approved_base' => $locked ? '{}' : null, 'approved_vehicle_model' => $locked ? 'Модель' : null,
            'approved_registration_number' => $locked ? 'a123bc77' : null, 'approved_departure' => $departure,
        ], ['locked' => Types::BOOLEAN, 'route_present' => Types::BOOLEAN]);

        return $id;
    }

    private function trip(string $vehicle, ?string $previous, string $date, ?string $draft = null): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement("INSERT INTO waybills_route_log (id, vehicle_id, previous_id, draft_waybill_id, occurred_at, location, distance, origin) VALUES (?, ?, ?, ?, ?::date, '{}'::jsonb, 1, 'manual')", [$id, $vehicle, $previous, $draft, $date]);

        return $id;
    }

    private function departure(string $sheet): mixed
    {
        return $this->connection->fetchOne('SELECT approved_departure FROM waybills_waybill WHERE id = ?', [$sheet]);
    }

    private function jsonEquals(string $json, string $sheet): bool
    {
        return (bool) $this->connection->fetchOne('SELECT approved_departure = ?::jsonb FROM waybills_waybill WHERE id = ?', [$json, $sheet]);
    }

    private function hasColumn(string $column): bool
    {
        return (bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'waybills_vehicle'::regclass AND attname = ? AND NOT attisdropped)", [$column]);
    }
}
