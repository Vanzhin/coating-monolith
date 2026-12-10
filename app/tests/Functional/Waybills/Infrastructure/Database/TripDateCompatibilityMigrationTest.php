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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class TripDateCompatibilityMigrationTest extends KernelTestCase
{
    private Connection $connection;
    private string $vehicleId;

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
        ] as $migrationClass) {
            $this->apply($migrationClass);
        }
        $this->vehicleId = (string) Uuid::v7();
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_vehicle (id, model, registration_number, fuel_types, default_fuel_type, initial_at, initial_location, initial_odometer, initial_fuel_remaining, current_odometer, fuel_remaining)
            VALUES (?, 'Модель', 'a123bc77', '["АИ-95"]', 'АИ-95', '2026-01-01 00:00:00+00', '{}', 0, 0, 0, 0)
            SQL, [$this->vehicleId]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        parent::tearDown();
    }

    public function test_empty_schema_converts_to_date_and_repeated_migration_is_noop(): void
    {
        $this->apply(Version20261208000000::class);
        $this->apply(Version20261208000000::class);

        self::assertSame('date', $this->connection->fetchOne("SELECT data_type FROM information_schema.columns WHERE table_schema LIKE 'pg_temp%' AND table_name = 'waybills_route_log' AND column_name = 'occurred_at'"));
    }

    public function test_compatible_history_preserves_ids_links_composition_and_displayed_days_repeatedly(): void
    {
        $waybillId = (string) Uuid::v7();
        $firstId = (string) Uuid::v7();
        $secondId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-11T23:59:59.000000+00:00|UTC', true, 2);
        $this->insertTrip($firstId, '2026-01-11T00:30:00.000000+03:00|+03:00');
        $this->insertTrip($secondId, '2026-01-11T00:00:00.000000+00:00|UTC', $firstId);
        $originalRows = $this->tripRows();
        $oldComposition = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT r.id
            FROM waybills_route_log r
            JOIN waybills_waybill w ON w.id = ?
            WHERE r.vehicle_id = w.vehicle_id AND r.draft_waybill_id IS NULL
              AND split_part(r.occurred_at, '|', 1)::timestamptz >= split_part(w.period_from, '|', 1)::timestamptz
              AND split_part(r.occurred_at, '|', 1)::timestamptz <= split_part(w.period_to, '|', 1)::timestamptz
            ORDER BY r.id
            SQL, [$waybillId]);

        $this->apply(Version20261208000000::class);
        $convertedRows = $this->tripRows();
        $newComposition = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT r.id
            FROM waybills_route_log r
            JOIN waybills_waybill w ON w.id = ?
            WHERE r.vehicle_id = w.vehicle_id AND r.draft_waybill_id IS NULL
              AND r.occurred_at >= SUBSTRING(w.period_from FROM 1 FOR 10)::date
              AND r.occurred_at <= SUBSTRING(w.period_to FROM 1 FOR 10)::date
            ORDER BY r.id
            SQL, [$waybillId]);
        $this->apply(Version20261208000000::class);

        $expectedRows = array_map(static fn (array $row): array => [...$row, 'occurred_at' => '2026-01-11'], $originalRows);
        self::assertSame($expectedRows, $convertedRows);
        self::assertSame($convertedRows, $this->tripRows());
        self::assertSame($oldComposition, $newComposition);
        self::assertSame([$firstId, $secondId], $this->chainIds());
        self::assertSame(['2026-01-11', '2026-01-11'], $this->connection->fetchFirstColumn('SELECT occurred_at FROM waybills_route_log ORDER BY id'));
        self::assertSame('date', $this->connection->fetchOne("SELECT data_type FROM information_schema.columns WHERE table_schema LIKE 'pg_temp%' AND table_name = 'waybills_route_log' AND column_name = 'occurred_at'"));
    }

    public function test_migration_preserves_exact_fuel_operations_and_other_event_timestamps(): void
    {
        $waybillId = (string) Uuid::v7();
        $refuelingId = (string) Uuid::v7();
        $reconciliationId = (string) Uuid::v7();
        $refuelingAt = '2026-01-11T00:30:00.123456+03:00|+03:00';
        $reconciliationAt = '2026-01-11T23:59:59.654321+00:00|UTC';
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-11T23:59:59.000000+00:00|UTC');
        $this->connection->insert('waybills_fuel_operation', [
            'id' => $refuelingId,
            'vehicle_id' => $this->vehicleId,
            'occurred_at' => $refuelingAt,
            'fuel_type' => 'АИ-95',
            'amount' => '1.00000000000000000001',
            'type' => 'refueling',
        ]);
        $this->connection->insert('waybills_fuel_operation', [
            'id' => $reconciliationId,
            'vehicle_id' => $this->vehicleId,
            'occurred_at' => $reconciliationAt,
            'fuel_type' => 'АИ-95',
            'amount' => 0,
            'type' => 'reconciliation',
            'waybill_id' => $waybillId,
        ]);
        $query = 'SELECT id, occurred_at, fuel_type, amount::text AS amount, type, waybill_id, draft_waybill_id, position FROM waybills_fuel_operation ORDER BY id';
        $operationsBefore = $this->connection->fetchAllAssociative($query);
        $waybillBefore = $this->connection->fetchAssociative('SELECT period_from, period_to, fuel FROM waybills_waybill WHERE id = ?', [$waybillId]);
        $vehicleBefore = $this->connection->fetchAssociative('SELECT initial_at, initial_location, initial_odometer, initial_fuel_remaining FROM waybills_vehicle WHERE id = ?', [$this->vehicleId]);

        $this->apply(Version20261208000000::class);

        self::assertSame($operationsBefore, $this->connection->fetchAllAssociative($query));
        self::assertSame($waybillBefore, $this->connection->fetchAssociative('SELECT period_from, period_to, fuel FROM waybills_waybill WHERE id = ?', [$waybillId]));
        self::assertSame($vehicleBefore, $this->connection->fetchAssociative('SELECT initial_at, initial_location, initial_odometer, initial_fuel_remaining FROM waybills_vehicle WHERE id = ?', [$this->vehicleId]));
        self::assertSame([$refuelingAt, $reconciliationAt], $this->connection->fetchFirstColumn('SELECT occurred_at FROM waybills_fuel_operation ORDER BY type DESC'));
        self::assertSame('text', $this->connection->fetchOne("SELECT data_type FROM information_schema.columns WHERE table_schema LIKE 'pg_temp%' AND table_name = 'waybills_fuel_operation' AND column_name = 'occurred_at'"));
    }

    public function test_migration_is_explicitly_irreversible_after_time_is_discarded(): void
    {
        $this->expectException(IrreversibleMigration::class);
        (new Version20261208000000($this->connection, new NullLogger()))->down(new Schema());
    }

    public function test_approved_waybill_with_added_displayed_day_trip_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $tripId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-10T12:00:00.000000+00:00|UTC');
        $this->insertTrip($tripId, '2026-01-10T23:30:00.000000+03:00|+03:00');

        $this->assertRejected($waybillId, 'меняет состав поездок');
    }

    public function test_approved_waybill_with_trip_lost_from_displayed_period_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $tripId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-10T23:00:00.000000+00:00|UTC', true, 1);
        $this->insertTrip($tripId, '2026-01-11T00:30:00.000000+03:00|+03:00');

        $this->assertRejected($waybillId, 'меняет состав поездок');
    }

    public function test_chain_whose_displayed_days_move_backwards_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $firstId = (string) Uuid::v7();
        $secondId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-11T23:59:59.000000+00:00|UTC', true, 2);
        $this->insertTrip($firstId, '2026-01-11T00:30:00.000000+03:00|+03:00');
        $this->insertTrip($secondId, '2026-01-10T23:30:00.000000+00:00|UTC', $firstId);

        $this->assertRejected($secondId, 'раньше предшественника');
    }

    public function test_draft_trip_outside_displayed_period_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $tripId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-10T23:00:00.000000+00:00|UTC', false, 1);
        $this->insertTrip($tripId, '2026-01-11T00:30:00.000000+03:00|+03:00', draftWaybillId: $waybillId);

        $this->assertRejected($tripId, 'выходит за отображаемые границы периода');
    }

    public function test_trip_inside_displayed_absence_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $tripId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-11T23:59:59.000000+00:00|UTC', true, 1, [[
            'from' => '2026-01-11T00:00:00.000000+03:00|+03:00',
            'to' => '2026-01-11T01:00:00.000000+03:00|+03:00',
        ]]);
        $this->insertTrip($tripId, '2026-01-11T00:30:00.000000+00:00|UTC');

        $this->assertRejected($tripId, 'попадает в период без поездок');
    }

    public function test_absence_outside_displayed_period_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-10T00:00:00.000000+00:00|UTC', '2026-01-10T23:00:00.000000+00:00|UTC', true, 0, [[
            'from' => '2026-01-11T00:30:00.000000+03:00|+03:00',
            'to' => '2026-01-11T01:00:00.000000+03:00|+03:00',
        ]]);

        $this->assertRejected($waybillId, 'недопустимый по отображаемым датам');
    }

    public function test_reversed_displayed_period_is_rejected(): void
    {
        $waybillId = (string) Uuid::v7();
        $this->insertWaybill($waybillId, '2026-01-11T00:30:00.000000+03:00|+03:00', '2026-01-10T23:00:00.000000+00:00|UTC');

        $this->assertRejected($waybillId, 'противоречивые отображаемые границы периода');
    }

    private function assertRejected(string $id, string $message): void
    {
        $waybillsBefore = $this->connection->fetchAllAssociative('SELECT * FROM waybills_waybill ORDER BY id');
        $tripsBefore = $this->tripRows();
        try {
            $this->apply(Version20261208000000::class);
            self::fail('Несовместимая история должна остановить миграцию.');
        } catch (DriverException $exception) {
            self::assertSame('P0001', $exception->getSQLState());
            self::assertStringContainsString($id, $exception->getMessage());
            self::assertStringContainsString($message, $exception->getMessage());
        }

        self::assertSame($waybillsBefore, $this->connection->fetchAllAssociative('SELECT * FROM waybills_waybill ORDER BY id'));
        self::assertSame($tripsBefore, $this->tripRows());
        self::assertSame('text', $this->connection->fetchOne("SELECT data_type FROM information_schema.columns WHERE table_schema LIKE 'pg_temp%' AND table_name = 'waybills_route_log' AND column_name = 'occurred_at'"));
        self::assertTrue((bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'waybills_route_log'::regclass AND conname = 'chk_waybills_route_log_exact_date')"));
    }

    /** @param list<array{from: string, to: string}> $absences */
    private function insertWaybill(string $id, string $from, string $to, bool $locked = true, int $odometerEnd = 0, array $absences = []): void
    {
        $this->connection->insert('waybills_waybill', [
            'id' => $id,
            'vehicle_id' => $this->vehicleId,
            'number' => 1,
            'period_from' => $from,
            'period_to' => $to,
            'locked' => $locked,
            'route_present' => true,
            'odometer_start' => 0,
            'odometer_end' => $odometerEnd,
            'fuel_start' => 0,
            'fuel' => '{"initial":0,"remaining":0,"type":"АИ-95","refuelings":null}',
            'absences' => json_encode($absences, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'approved_driver' => $locked ? '{}' : null,
            'approved_base' => $locked ? '{}' : null,
            'approved_vehicle_model' => $locked ? 'Модель' : null,
            'approved_registration_number' => $locked ? 'a123bc77' : null,
        ], ['locked' => Types::BOOLEAN, 'route_present' => Types::BOOLEAN]);
    }

    private function insertTrip(string $id, string $occurredAt, ?string $previousId = null, ?string $draftWaybillId = null): void
    {
        $this->connection->insert('waybills_route_log', [
            'id' => $id,
            'vehicle_id' => $this->vehicleId,
            'previous_id' => $previousId,
            'occurred_at' => $occurredAt,
            'location' => '{}',
            'distance' => 1,
            'origin' => 'manual',
            'draft_waybill_id' => $draftWaybillId,
        ]);
    }

    /** @return list<string> */
    private function chainIds(): array
    {
        return $this->connection->fetchFirstColumn(<<<'SQL'
            WITH RECURSIVE chain AS (
                SELECT id, previous_id, 1 AS position
                FROM waybills_route_log
                WHERE previous_id IS NULL
                UNION ALL
                SELECT trip.id, trip.previous_id, chain.position + 1
                FROM waybills_route_log trip
                JOIN chain ON trip.previous_id = chain.id
            )
            SELECT id FROM chain ORDER BY position
            SQL);
    }

    /** @return list<array<string, mixed>> */
    private function tripRows(): array
    {
        return $this->connection->fetchAllAssociative('SELECT id, vehicle_id, previous_id, occurred_at, location, enterprise, distance, origin, draft_waybill_id FROM waybills_route_log ORDER BY id');
    }

    /** @param class-string<AbstractMigration> $migrationClass */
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
}
