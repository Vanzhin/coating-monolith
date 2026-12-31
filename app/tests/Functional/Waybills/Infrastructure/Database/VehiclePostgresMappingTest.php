<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Database;

use App\Shared\Domain\ValueObject\FullName;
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
use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000001;
use App\Shared\Infrastructure\Database\Migrations\Version20261130000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261208000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261210000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261212000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261224000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261230000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261231000000;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Vehicle\VehicleType;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class VehiclePostgresMappingTest extends KernelTestCase
{
    public function test_postgres_preserves_exact_fuel_and_instant(): void
    {
        self::bootKernel();
        $configured = static::getContainer()->get(EntityManagerInterface::class);
        $params = $configured->getConnection()->getParams();
        self::assertSame('test_db', $params['host'] ?? null);
        self::assertSame('app_test', $params['dbname'] ?? null);
        $connection = DriverManager::getConnection($params);
        $em = new EntityManager($connection, $configured->getConfiguration());
        $connection->executeStatement('SET search_path TO pg_temp');

        // Run the real migration SQL against connection-local temporary tables, never the existing tables.
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261121000005::class, Version20261121000006::class, Version20261121000007::class, Version20261121000008::class, Version20261121000009::class, Version20261122000000::class, Version20261122000001::class, Version20261130000000::class, Version20261208000000::class, Version20261210000000::class, Version20261212000000::class, Version20261224000000::class, Version20261230000000::class, Version20261231000000::class] as $migrationClass) {
            $migration = new $migrationClass($connection, new NullLogger());
            $migration->up(new Schema());
            $connection->transactional(static function () use ($connection, $migration): void {
                foreach ($migration->getSql() as $query) {
                    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                    $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $sql);
                    $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                    $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
                }
            });
        }

        $driver = new DriverProfile(
            Uuid::v7(), 'owner', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'),
        );
        $em->persist($driver);
        $em->flush();
        $base = new CatalogLocation(Uuid::v7(), $driver, new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1'), new \DateTimeImmutable());
        $em->persist($base);
        $em->flush();
        $driver->changeBase($base);
        $instant = new \DateTimeImmutable('2026-01-02 03:04:05.123456+03:00');
        $vehicle = new Vehicle(
            Uuid::v7(), 'Модель', new RegistrationNumber('a123bc77'), $instant,
            $base, 100, BigDecimal::of('30.00000000000000000001'),
            null, FuelType::Ai95, FuelType::Ai92, FuelType::Ai95,
        );
        $vehicle->changeType(VehicleType::Passenger);
        $vehicle->changeFuelTypes(FuelType::Diesel, FuelType::Ai92, FuelType::Ai95, FuelType::Diesel);
        $vehicle->enter($driver);
        $em->persist($driver);
        $em->persist($vehicle);
        $em->flush();
        $id = $vehicle->getId();
        $em->clear();

        $loaded = $em->find(Vehicle::class, $id);

        self::assertInstanceOf(Vehicle::class, $loaded);
        self::assertSame(100, $loaded->initialOdometer());
        self::assertSame(100, $loaded->currentOdometer());
        self::assertSame('30.00000000000000000001', (string) $loaded->initialFuelRemaining());
        self::assertSame('30.00000000000000000001', (string) $loaded->fuelRemaining());
        self::assertSame($instant->format('U.u'), $loaded->initialAt()->format('U.u'));
        self::assertSame($base->getId(), (string) $loaded->currentLocation()->id);
        self::assertSame(VehicleType::Passenger, $loaded->getType());
        self::assertSame([FuelType::Ai92, FuelType::Ai95, FuelType::Diesel], $loaded->getFuelTypes());
        self::assertSame(FuelType::Diesel, $loaded->getDefaultFuelType());
        self::assertTrue($loaded->isDrivenBy('owner'));

        foreach (['a000bc77', 'd123bc77', 'a123bc7', 'A123BC77'] as $invalidNumber) {
            $connection->beginTransaction();
            try {
                $connection->executeStatement('UPDATE waybills_vehicle SET registration_number = ? WHERE id = ?', [$invalidNumber, $id]);
                self::fail('База не должна принимать некорректный госномер.');
            } catch (DriverException $exception) {
                self::assertSame('23514', $exception->getSQLState());
            } finally {
                $connection->rollBack();
            }
        }

        $em->close();
        $connection->close();
    }
}
