<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Application\UseCase;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Aggregate\ValueObject\Email;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\Security\AuthUserInterface;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\VehicleListItem;
use App\Waybills\Application\UseCase\Command\CreateVehicle\CreateVehicleCommand;
use App\Waybills\Application\UseCase\Command\UpdateVehicle\UpdateVehicleCommand;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesResult;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\VehicleType;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

final class VehicleOperationsTest extends KernelTestCase
{
    private CommandBusInterface $commands;
    private QueryBusInterface $queries;
    private VehicleRepositoryInterface $vehicles;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $container->set(CachedAuditPolicy::class, new CachedAuditPolicy($container->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $this->commands = $container->get(CommandBusInterface::class);
        $this->queries = $container->get(QueryBusInterface::class);
        $this->vehicles = $container->get(VehicleRepositoryInterface::class);
        $this->em = $container->get(EntityManagerInterface::class);
        $connection = $this->em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET search_path TO pg_temp');
        foreach (['20261121000000', '20261121000001', '20261121000002', '20261121000003', '20261121000004', '20261121000005', '20261121000006', '20261121000007', '20261121000008', '20261121000009', '20261121000010', '20261122000000', '20261122000001', '20261130000000', '20261208000000', '20261210000000', '20261212000000', '20261224000000', '20261230000000', '20261231000000'] as $version) {
            $class = 'App\\Shared\\Infrastructure\\Database\\Migrations\\Version'.$version;
            $migration = new $class($connection, new NullLogger());
            $migration->up(new Schema());
            $connection->transactional(function () use ($migration, $connection): void {
                foreach ($migration->getSql() as $query) {
                    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                    $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $sql);
                    $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                    $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
                }
            });
        }
        $profile = new DriverProfile(Uuid::v7(), '01ARZ3NDEKTSV4RRFFQ69G5FAV', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->em->persist($profile);
        $this->em->flush();
        $this->authenticateAs('01ARZ3NDEKTSV4RRFFQ69G5FAV');
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            $this->em->getConnection()->close();
        }
        parent::tearDown();
    }

    public function test_user_creates_and_updates_vehicle_without_losing_state(): void
    {
        $id = $this->commands->execute($this->createVehicle('Модель', 'A123BC77', new PositiveNumber(8)));
        self::assertIsString($id);
        self::assertTrue(Uuid::isValid($id));
        self::assertSame(VehicleType::Passenger, $this->vehicles->findOneById($id)?->getType());

        $this->commands->execute(new UpdateVehicleCommand($id, 'Новая модель', 'B124CC77', null, FuelType::Ai98, VehicleType::Truck, FuelType::Ai98));
        $this->em->clear();

        $vehicle = $this->vehicles->findOneById($id);
        self::assertSame('Новая модель', $vehicle->getModel());
        self::assertSame(VehicleType::Truck, $vehicle->getType());
        self::assertSame('b124cc77', $vehicle->getRegistrationNumber()->value());
        self::assertSame([FuelType::Ai98], $vehicle->getFuelTypes());
        self::assertSame(FuelType::Ai98, $vehicle->getDefaultFuelType());
        self::assertNull($vehicle->getConsumptionRate());
        self::assertSame(100, $vehicle->currentOdometer());
        self::assertSame('10', (string) $vehicle->fuelRemaining());
    }

    public function test_duplicate_registration_is_reported_on_create(): void
    {
        $this->commands->execute($this->createVehicle('Первая', 'C125CA77'));
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Автомобиль с таким госномером уже существует.');
        $this->commands->execute($this->createVehicle('Вторая', 'c125ca77'));
    }

    public function test_duplicate_registration_is_reported_on_update(): void
    {
        $this->commands->execute($this->createVehicle('Первая', 'E126EC77'));
        $id = $this->commands->execute($this->createVehicle('Вторая', 'K127HH77'));
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Автомобиль с таким госномером уже существует.');
        $this->commands->execute(new UpdateVehicleCommand($id, 'Вторая', 'e126ec77', null, FuelType::Ai95, null, FuelType::Ai95));
    }

    public function test_query_bus_paginates_search(): void
    {
        $this->commands->execute($this->createVehicle('Тест Альфа', 'M128KK77'));
        $this->commands->execute($this->createVehicle('Тест Бета', 'H129MM77'));
        $result = $this->queries->execute(new GetPagedVehiclesQuery(search: 'тест', page: 2, limit: 1));
        self::assertInstanceOf(GetPagedVehiclesResult::class, $result);
        self::assertTrue($result->isSuccess());
        self::assertNull($result->getError());
        self::assertSame(2, $result->getBody()->total);
        self::assertCount(1, $result->getBody()->items);
        self::assertInstanceOf(VehicleListItem::class, $result->getBody()->items[0]);
    }

    #[DataProvider('operations')]
    public function test_anonymous_user_cannot_access_any_operation(string $operation): void
    {
        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $id = (string) Uuid::v7();
        if ('query' === $operation) {
            $result = $this->queries->execute(new GetPagedVehiclesQuery());
            self::assertInstanceOf(GetPagedVehiclesResult::class, $result);
            self::assertFalse($result->isSuccess());
            self::assertNull($result->getBody());
            self::assertSame(403, $result->getError()->code);

            return;
        }
        $this->expectException(ForbiddenException::class);
        match ($operation) {
            'create' => $this->commands->execute($this->createVehicle('Модель', 'O130PP77')),
            'update' => $this->commands->execute(new UpdateVehicleCommand($id, 'Модель', 'O130PP77', null, FuelType::Ai95, null, FuelType::Ai95)),
            default => throw new \LogicException('Неизвестная операция.'),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function operations(): iterable
    {
        foreach (['create', 'update', 'query'] as $operation) {
            yield $operation => [$operation];
        }
    }

    private function createVehicle(string $model, string $number, ?PositiveNumber $rate = null): CreateVehicleCommand
    {
        return new CreateVehicleCommand(
            $model, $number, new \DateTimeImmutable('2026-01-01'),
            new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1'), 100, BigDecimal::of(10), $rate, FuelType::Ai95, VehicleType::Passenger, FuelType::Ai95,
        );
    }

    private function authenticateAs(string $id): void
    {
        $user = new class($id) implements AuthUserInterface {
            public function __construct(private string $id)
            {
            }

            public function getUlid(): string
            {
                return $this->id;
            }

            public function getEmail(): Email
            {
                return new Email('user@example.com');
            }

            public function getRoles(): array
            {
                return ['ROLE_USER'];
            }

            public function getPassword(): ?string
            {
                return null;
            }

            public function getUserIdentifier(): string
            {
                return $this->getUlid();
            }

            public function eraseCredentials(): void
            {
            }
        };
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new PreAuthenticatedToken($user, 'test', $user->getRoles()));
    }
}
