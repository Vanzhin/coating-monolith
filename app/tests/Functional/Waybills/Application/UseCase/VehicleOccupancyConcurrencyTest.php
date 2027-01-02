<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Application\UseCase;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class VehicleOccupancyConcurrencyTest extends KernelTestCase
{
    public function test_locks_and_unique_constraint_prevent_conflicting_occupancy(): void
    {
        self::bootKernel();
        $params = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->getParams();
        self::assertSame('test_db', $params['host'] ?? null);
        self::assertSame('app_test', $params['dbname'] ?? null);
        // Independent connections: the test bundle wraps the container connection in a rollback-only transaction.
        $first = DriverManager::getConnection($params);
        $second = DriverManager::getConnection($params);
        $schema = 'waybill_test_'.bin2hex(random_bytes(8));
        $first->executeStatement('CREATE SCHEMA '.$schema);

        try {
            $first->executeStatement('SET search_path TO '.$schema);
            $second->executeStatement('SET search_path TO '.$schema);
            foreach (['20261121000000', '20261121000001', '20261121000002', '20261121000003', '20261121000004', '20261121000005', '20261121000006', '20261121000007', '20261121000008', '20261121000009', '20261121000010', '20261122000000', '20261122000001', '20261130000000', '20261208000000', '20261210000000', '20261212000000', '20261224000000', '20261230000000', '20261231000000'] as $version) {
                $migrationClass = 'App\\Shared\\Infrastructure\\Database\\Migrations\\Version'.$version;
                $migration = new $migrationClass($first, new NullLogger());
                $migration->up(new Schema());
                $first->transactional(static function () use ($first, $migration): void {
                    foreach ($migration->getSql() as $query) {
                        $first->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
                    }
                });
            }
            self::assertSame($schema, $first->fetchOne('SELECT current_schema()'));
            self::assertSame($schema, $second->fetchOne('SELECT current_schema()'));
            self::assertNotNull($second->fetchOne('SELECT to_regclass(?)', [$schema.'.waybills_vehicle']));

            $driver = (string) Uuid::v7();
            $base = (string) Uuid::v7();
            $carA = (string) Uuid::v7();
            $carB = (string) Uuid::v7();
            $first->executeStatement("INSERT INTO waybills_driver_profile (id, owner_id, driver_details) VALUES (?, 'owner', '{}')", [$driver]);
            $first->executeStatement("INSERT INTO waybills_location (id, profile_id, country, city, city_type, street, house, created_at, updated_at) VALUES (?, ?, 'Россия', 'База', 'city', 'Транспортная', '1', now(), now())", [$base, $driver]);
            foreach ([$carA => 'a123bc77', $carB => 'a124bc77'] as $car => $number) {
                $first->executeStatement("INSERT INTO waybills_vehicle (id, model, registration_number, fuel_types, default_fuel_type, initial_at, current_location_id, initial_odometer, initial_fuel_remaining, current_odometer, fuel_remaining) VALUES (?, 'Модель', ?, '[\"АИ-95\"]', 'АИ-95', '2026-01-01T00:00:00Z', ?, 100, 30, 100, 30)", [$car, $number, $base]);
            }

            $first->beginTransaction();
            $first->fetchOne('SELECT id FROM waybills_vehicle WHERE id = ? FOR UPDATE', [$carA]);
            $second->beginTransaction();
            $second->executeStatement("SET LOCAL lock_timeout = '200ms'");
            try {
                $second->fetchOne('SELECT id FROM waybills_vehicle WHERE id = ? FOR UPDATE', [$carA]);
                self::fail('Одновременно заблокировать один автомобиль нельзя.');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }
            $second->rollBack();
            $first->executeStatement('UPDATE waybills_vehicle SET driver_id = ? WHERE id = ?', [$driver, $carA]);

            $second->beginTransaction();
            $second->executeStatement("SET LOCAL lock_timeout = '200ms'");
            try {
                $second->executeStatement('UPDATE waybills_vehicle SET driver_id = ? WHERE id = ?', [$driver, $carB]);
                self::fail('Конкурирующая посадка того же водителя должна ждать завершения первой.');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }
            $second->rollBack();
            $first->commit();

            try {
                $second->executeStatement('UPDATE waybills_vehicle SET driver_id = ? WHERE id = ?', [$driver, $carB]);
                self::fail('Водитель не может находиться в двух автомобилях.');
            } catch (UniqueConstraintViolationException $exception) {
                self::assertStringContainsString('uniq_waybills_vehicle_driver', $exception->getMessage());
            }
            self::assertSame($driver, $first->fetchOne('SELECT driver_id FROM waybills_vehicle WHERE id = ?', [$carA]));
            self::assertNull($first->fetchOne('SELECT driver_id FROM waybills_vehicle WHERE id = ?', [$carB]));
        } finally {
            if ($second->isTransactionActive()) {
                $second->rollBack();
            }
            if ($first->isTransactionActive()) {
                $first->rollBack();
            }
            $second->close();
            $first->executeStatement('SET search_path TO public');
            $first->executeStatement('DROP SCHEMA '.$schema.' CASCADE');
            $first->close();
        }
    }
}
