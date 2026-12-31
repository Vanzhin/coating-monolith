<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Application\UseCase;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use App\Shared\Domain\Aggregate\ValueObject\Email;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Domain\Security\AuthUserInterface;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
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
use App\Shared\Infrastructure\Database\Migrations\Version20261130000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261208000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261210000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261212000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261224000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261230000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261231000000;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\PagedWaybillsDTO;
use App\Waybills\Application\DTO\VehicleListItem;
use App\Waybills\Application\DTO\WaybillListItem;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\DeleteDriverDestination\DeleteDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\EnterVehicle\EnterVehicleCommand;
use App\Waybills\Application\UseCase\Command\LeaveVehicle\LeaveVehicleCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverDestination\UpdateDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetPagedLocations\GetPagedLocationsQuery;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQueryHandler;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesResult;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQueryHandler;
use App\Waybills\Application\UseCase\Query\GetWaybillForEdit\GetWaybillForEditQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillFormLocations\GetWaybillFormLocationsQuery;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\DestinationSelectionOutdatedException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillInputMapper;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

final class WaybillDriverAccessTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CommandBusInterface $commands;
    private QueryBusInterface $queries;
    private LocationSnapshotSigner $locationSigner;
    private string $vehicleId;
    private string $actor = 'first';

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $container->set(CachedAuditPolicy::class, new CachedAuditPolicy($container->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->commands = static::getContainer()->get(CommandBusInterface::class);
        $this->queries = static::getContainer()->get(QueryBusInterface::class);
        $this->locationSigner = static::getContainer()->get(LocationSnapshotSigner::class);
        $connection = $this->em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET search_path TO pg_temp');

        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261121000005::class, Version20261121000006::class, Version20261121000007::class, Version20261121000008::class, Version20261121000009::class, Version20261122000000::class, Version20261130000000::class, Version20261208000000::class, Version20261210000000::class, Version20261212000000::class, Version20261224000000::class, Version20261230000000::class, Version20261231000000::class] as $migrationClass) {
            $migration = new $migrationClass($connection, new NullLogger());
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

        $first = $this->driver('first');
        $this->em->persist($first);
        $this->em->persist($this->driver('second'));
        $this->em->flush();
        $base = new CatalogLocation(Uuid::v7(), $first, self::address('База'), new \DateTimeImmutable());
        $this->em->persist($base);
        $this->em->flush();
        $first->changeBase($base);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('a123bc77'), new \DateTimeImmutable('2026-01-01'), $base, 100, BigDecimal::of('30'));
        $vehicle->enter($first);
        $this->vehicleId = $vehicle->getId();
        $approved = Waybill::create(Uuid::v7(), 1, $vehicle, WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')), 100, new Fuel(30, 30, new Refuelings(), 'АИ-95'), new Route($vehicle));
        $approved->lock();
        $draft = Waybill::createDraft(Uuid::v7(), 2, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-02-28')));
        $vehicle->leave($first);
        $this->em->persist($vehicle);
        $this->em->persist($approved);
        $this->em->persist($draft);
        $this->em->flush();
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
        parent::tearDown();
    }

    public function test_access_and_list_counts_follow_the_current_driver(): void
    {
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        self::assertTrue($this->access()->canEdit($this->vehicle()));
        self::assertSame(2, $this->countVisibleWaybills());

        $this->authenticateAs('second');
        self::assertFalse($this->access()->canEdit($this->vehicle()));
        self::assertSame(0, $this->countVisibleWaybills());

        $this->authenticateAs('first');
        $this->commands->execute(new LeaveVehicleCommand($this->vehicleId));
        $this->em->clear();
        self::assertFalse($this->access()->canEdit($this->vehicle()));
        self::assertSame(0, $this->countVisibleWaybills());

        $this->authenticateAs('second');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        self::assertTrue($this->access()->canEdit($this->vehicle()));
        self::assertSame(2, $this->countVisibleWaybills());
        $this->authenticateAs('first');
        self::assertFalse($this->access()->canEdit($this->vehicle()));
        self::assertSame(0, $this->countVisibleWaybills());
    }

    public function test_manager_list_is_scoped_to_own_profile_and_anonymous_user_is_rejected(): void
    {
        $this->authenticateAs('admin', ['ROLE_ADMIN']);
        self::assertTrue($this->access()->canEdit($this->vehicle()));
        self::assertSame(0, $this->countVisibleWaybills());

        $this->authenticateAs('first', ['ROLE_ADMIN']);
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        self::assertSame(2, $this->countVisibleWaybills());

        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        self::assertFalse($this->access()->canEdit($this->vehicle()));
        $query = new GetPagedWaybillsQuery(vehicleId: $this->vehicleId);
        foreach ([
            fn () => $this->queries->execute($query),
            fn () => (static::getContainer()->get(GetPagedWaybillsQueryHandler::class))($query),
        ] as $execute) {
            try {
                $execute();
                self::fail('Анонимный пользователь не может получить список путевых листов.');
            } catch (ForbiddenException $exception) {
                self::assertSame(403, $exception->getCode());
                self::assertSame('Недостаточно прав для этого действия.', $exception->getMessage());
            }
        }
    }

    public function test_waybill_query_returns_scalar_dtos_and_preserves_filters_and_pagination(): void
    {
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();

        $query = new GetPagedWaybillsQuery(vehicleId: $this->vehicleId, page: 1, limit: 1, locked: false, from: '2026-02-28', to: '2026-02-28');
        self::assertSame(['vehicleId', 'page', 'limit', 'locked', 'from', 'to'], array_keys(get_object_vars($query)));
        foreach (get_object_vars($query) as $value) {
            self::assertTrue(null === $value || is_scalar($value));
        }
        $result = $this->queries->execute($query);
        self::assertInstanceOf(PagedWaybillsDTO::class, $result);
        self::assertEquals($result, (static::getContainer()->get(GetPagedWaybillsQueryHandler::class))($query));
        self::assertSame(1, $result->total);
        self::assertCount(1, $result->items);
        $item = $result->items[0];
        self::assertInstanceOf(WaybillListItem::class, $item);
        self::assertTrue(Uuid::isValid($item->id));
        self::assertSame(2, $item->number);
        self::assertSame('01.02.2026', $item->periodFrom);
        self::assertSame('28.02.2026', $item->periodTo);
        self::assertSame(0, $item->tripCount);
        self::assertSame(0, $item->distance);
        self::assertSame('Модель', $item->vehicleModel);
        self::assertSame('a123bc77', $item->vehicleRegistrationNumber);
        self::assertFalse($item->locked);
        foreach (get_object_vars($item) as $value) {
            self::assertTrue(is_scalar($value));
        }

        $first = $this->queries->execute(new GetPagedWaybillsQuery(page: 1, limit: 1));
        $second = $this->queries->execute(new GetPagedWaybillsQuery(page: 2, limit: 1));
        self::assertSame(2, $first->total);
        self::assertSame(2, $second->total);
        self::assertCount(1, $first->items);
        self::assertCount(1, $second->items);
        self::assertSame($item->id, $first->items[0]->id);
        self::assertSame(1, $second->items[0]->number);
        self::assertTrue($second->items[0]->locked);

        foreach ([
            new GetPagedWaybillsQuery(locked: true, from: '2026-02-01'),
            new GetPagedWaybillsQuery(to: '2025-12-31'),
            new GetPagedWaybillsQuery(from: '2026-02-30'),
            new GetPagedWaybillsQuery(vehicleId: (string) Uuid::v7()),
            new GetPagedWaybillsQuery(vehicleId: 'invalid'),
        ] as $emptyQuery) {
            $empty = $this->queries->execute($emptyQuery);
            self::assertSame(0, $empty->total);
            self::assertSame([], $empty->items);
        }
        $locked = $this->queries->execute(new GetPagedWaybillsQuery(locked: true, from: '2026-01-31', to: '2026-01-31'));
        self::assertSame(1, $locked->total);
        self::assertSame($second->items[0]->id, $locked->items[0]->id);
    }

    public function test_saving_a_draft_after_the_driver_leaves_is_rejected_before_writing(): void
    {
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        $vehicle = $this->vehicle();
        $driver = $vehicle->driver();
        self::assertInstanceOf(DriverProfile::class, $driver);
        $id = Uuid::v7();
        $draft = Waybill::createDraft($id, 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-02-28')));

        $this->commands->execute(new LeaveVehicleCommand($this->vehicleId));
        $this->em->clear();
        try {
            $repository = static::getContainer()->get(WaybillRepositoryInterface::class);
            $this->em->getConnection()->transactional(function () use ($repository, $draft): bool {
                $repository->add($draft);

                return true;
            });
            self::fail('Черновик без водителя не должен сохраняться.');
        } catch (AppException $exception) {
            self::assertStringContainsString('без водителя автомобиля', $exception->getMessage());
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [(string) $id]));
    }

    public function test_current_driver_vehicle_filter_uses_authenticated_owner_not_supplied_owner(): void
    {
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        $result = $this->queries->execute(new GetPagedVehiclesQuery(driverOwnerId: 'second', currentDriverOnly: true));
        self::assertInstanceOf(GetPagedVehiclesResult::class, $result);
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getBody()->total);
        self::assertSame($this->vehicleId, $result->getBody()->items[0]->id);

        $notMatching = $this->queries->execute(new GetPagedVehiclesQuery(search: 'Неизвестная модель', driverOwnerId: 'first', currentDriverOnly: true));
        self::assertTrue($notMatching->isSuccess());
        self::assertSame(0, $notMatching->getBody()->total);
        $this->authenticateAs('second', ['ROLE_ADMIN']);
        $other = $this->queries->execute(new GetPagedVehiclesQuery(driverOwnerId: 'first', currentDriverOnly: true));
        self::assertTrue($other->isSuccess());
        self::assertSame(0, $other->getBody()->total);
    }

    public function test_vehicle_query_returns_only_the_current_drivers_vehicle_for_waybill_creation(): void
    {
        $query = new GetPagedVehiclesQuery(currentDriverOnly: true);
        foreach (get_object_vars($query) as $value) {
            self::assertFalse(is_object($value), 'Параметры запроса не должны содержать доменные объекты.');
        }
        $this->authenticateAs('first');
        $withoutVehicle = $this->queries->execute($query);
        self::assertInstanceOf(GetPagedVehiclesResult::class, $withoutVehicle);
        self::assertInstanceOf(ServiceResultInterface::class, $withoutVehicle);
        self::assertTrue($withoutVehicle->isSuccess());
        self::assertSame(0, $withoutVehicle->getBody()->total);
        self::assertSame([], $withoutVehicle->getBody()->items);
        self::assertNull($withoutVehicle->getError());

        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        $withVehicle = $this->queries->execute($query);
        self::assertTrue($withVehicle->isSuccess());
        self::assertSame(1, $withVehicle->getBody()->total);
        self::assertCount(1, $withVehicle->getBody()->items);
        $item = $withVehicle->getBody()->items[0];
        self::assertInstanceOf(VehicleListItem::class, $item);
        self::assertSame($this->vehicleId, $item->id);
        $fields = get_object_vars($item);
        array_walk_recursive($fields, static function (mixed $value): void {
            self::assertFalse(is_object($value), 'DTO автомобиля не должен содержать доменные объекты.');
        });
        self::assertNull($withVehicle->getError());

        $this->authenticateAs('second', ['ROLE_ADMIN']);
        $otherDriver = $this->queries->execute($query);
        self::assertTrue($otherDriver->isSuccess());
        self::assertSame(0, $otherDriver->getBody()->total);
        self::assertSame([], $otherDriver->getBody()->items);

        $this->authenticateAs('first');
        $this->commands->execute(new LeaveVehicleCommand($this->vehicleId));
        $this->authenticateAs('second');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();
        $newDriver = $this->queries->execute($query);
        self::assertTrue($newDriver->isSuccess());
        self::assertSame(1, $newDriver->getBody()->total);
        self::assertSame($this->vehicleId, $newDriver->getBody()->items[0]->id);
        $this->authenticateAs('first');
        $previousDriver = $this->queries->execute($query);
        self::assertTrue($previousDriver->isSuccess());
        self::assertSame(0, $previousDriver->getBody()->total);
        self::assertSame([], $previousDriver->getBody()->items);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
    }

    public function test_vehicle_query_preserves_search_pagination_and_available_driver_filter(): void
    {
        $base = $this->em->find(CatalogLocation::class, (string) $this->profile('first')->getBase()->id);
        self::assertInstanceOf(CatalogLocation::class, $base);
        $free = new Vehicle(Uuid::v7(), 'Модель 2', new RegistrationNumber('b124cc77'), new \DateTimeImmutable('2026-01-01'), $base, 100, BigDecimal::of('30'));
        $this->em->persist($free);
        $this->em->flush();
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();

        $firstPage = $this->queries->execute(new GetPagedVehiclesQuery(search: 'модель', page: 1, limit: 1));
        $secondPage = $this->queries->execute(new GetPagedVehiclesQuery(search: 'модель', page: 2, limit: 1));
        self::assertTrue($firstPage->isSuccess());
        self::assertTrue($secondPage->isSuccess());
        self::assertSame(2, $firstPage->getBody()->total);
        self::assertSame(2, $secondPage->getBody()->total);
        self::assertSame($this->vehicleId, $firstPage->getBody()->items[0]->id);
        self::assertSame($free->getId(), $secondPage->getBody()->items[0]->id);

        $this->authenticateAs('second');
        $available = $this->queries->execute(new GetPagedVehiclesQuery(availableToOwnerId: 'first', availableToCurrentDriver: true));
        self::assertTrue($available->isSuccess());
        self::assertSame(1, $available->getBody()->total);
        self::assertSame($free->getId(), $available->getBody()->items[0]->id);
    }

    public function test_vehicle_query_returns_access_error_for_anonymous_driver(): void
    {
        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $query = new GetPagedVehiclesQuery(currentDriverOnly: true);
        $result = $this->queries->execute($query);
        self::assertInstanceOf(GetPagedVehiclesResult::class, $result);
        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertInstanceOf(ServiceError::class, $result->getError());
        self::assertSame(403, $result->getError()->code);
        self::assertSame('Недостаточно прав для этого действия.', $result->getError()->message);
        $direct = (static::getContainer()->get(GetPagedVehiclesQueryHandler::class))($query);
        self::assertFalse($direct->isSuccess());
        self::assertNull($direct->getBody());
        self::assertSame($result->getError()->message, $direct->getError()->message);
        self::assertSame($result->getError()->code, $direct->getError()->code);
    }

    public function test_vehicle_query_propagates_invalid_persisted_vehicle_data(): void
    {
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->getConnection()->executeStatement('ALTER TABLE pg_temp.waybills_vehicle DROP CONSTRAINT waybills_vehicle_registration_number_check');
        $this->em->getConnection()->executeStatement('UPDATE waybills_vehicle SET registration_number = ? WHERE id = ?', ['invalid', $this->vehicleId]);
        $this->em->clear();

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Укажите госномер');
        $this->queries->execute(new GetPagedVehiclesQuery(currentDriverOnly: true));
    }

    public function test_driver_cannot_add_an_unrelated_foreign_location_to_routes(): void
    {
        $profile = $this->profile('first');
        $foreign = new CatalogLocation(Uuid::v7(), $this->profile('second'), self::address('Чужая точка'), new \DateTimeImmutable());
        $own = new CatalogLocation(Uuid::v7(), $profile, self::address('Своя точка'), new \DateTimeImmutable());
        $profile->addDestination($own, new PositiveNumber(12));
        $this->em->persist($foreign);
        $this->em->persist($own);
        $this->em->flush();
        $count = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location');
        $this->authenticateAs('first');

        try {
            $this->commands->execute(new AddDriverDestinationCommand(new Destination($foreign->snapshot(), 10)));
            self::fail('Чужую точку нельзя добавить по идентификатору и совпадающему адресу.');
        } catch (ForbiddenException) {
            $this->em->clear();
            $profile = $this->em->getRepository(DriverProfile::class)->findOneBy(['ownerId' => 'first']);
            self::assertInstanceOf(DriverProfile::class, $profile);
            self::assertCount(1, $profile->getDestinations());
            self::assertSame($own->getId(), (string) $profile->getDestinations()[0]->location->id);
            self::assertSame($count, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location'));
        }
    }

    public function test_driver_can_add_own_location_without_changing_other_profiles_destinations(): void
    {
        $other = $this->profile('second');
        $foreign = new CatalogLocation(Uuid::v7(), $other, self::address('Чужая точка'), new \DateTimeImmutable());
        $other->addDestination($foreign, new PositiveNumber(10));
        $this->em->persist($foreign);
        $this->em->flush();
        $this->em->clear();
        $this->authenticateAs('first');

        $this->commands->execute(new AddDriverDestinationCommand(new Destination(self::address('Новая точка'), 20)));

        $this->em->clear();
        $profile = $this->em->getRepository(DriverProfile::class)->findOneBy(['ownerId' => 'first']);
        self::assertInstanceOf(DriverProfile::class, $profile);
        self::assertCount(1, $profile->getDestinations());
        self::assertSame('Новая точка', $profile->getDestinations()[0]->location->city?->name);
        $other = $this->profile('second');
        self::assertCount(1, $other->getDestinations());
        self::assertSame($foreign->getId(), (string) $other->getDestinations()[0]->location->id);
    }

    public function test_driver_cannot_replace_a_route_with_an_unrelated_foreign_location(): void
    {
        $profile = $this->profile('first');
        $foreign = new CatalogLocation(Uuid::v7(), $this->profile('second'), self::address('Чужая точка'), new \DateTimeImmutable());
        $own = new CatalogLocation(Uuid::v7(), $profile, self::address('Своя точка'), new \DateTimeImmutable());
        $profile->addDestination($own, new PositiveNumber(10));
        $this->em->persist($foreign);
        $this->em->persist($own);
        $this->em->flush();
        $this->em->clear();
        $this->authenticateAs('first');

        try {
            $this->commands->execute(new UpdateDriverDestinationCommand(0, new Destination($foreign->snapshot(), 10), originalLocationId: Uuid::fromString($own->getId())));
            self::fail('Чужую точку нельзя подставить вместо сохранённого направления.');
        } catch (ForbiddenException) {
            $this->em->clear();
            $profile = $this->em->getRepository(DriverProfile::class)->findOneBy(['ownerId' => 'first']);
            self::assertInstanceOf(DriverProfile::class, $profile);
            self::assertSame('Своя точка', $profile->getDestinations()[0]->location->city?->name);
        }
    }

    public function test_stale_destination_index_does_not_delete_another_point(): void
    {
        $profile = $this->profile('first');
        $first = new CatalogLocation(Uuid::v7(), $profile, self::address('Первая'), new \DateTimeImmutable());
        $second = new CatalogLocation(Uuid::v7(), $profile, self::address('Вторая'), new \DateTimeImmutable());
        $profile->addDestination($first, new PositiveNumber(10));
        $profile->addDestination($second, new PositiveNumber(20));
        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();
        $this->em->clear();
        $this->authenticateAs('first');

        $destinations = $this->profile('first')->getDestinations();
        $remainingId = (string) $destinations[0]->location->id;
        $removedId = $destinations[1]->location->id;
        $this->commands->execute(new DeleteDriverDestinationCommand(0, locationId: $removedId));
        $this->em->clear();
        $reloaded = $this->em->getRepository(DriverProfile::class)->findOneBy(['ownerId' => 'first']);
        self::assertCount(1, $reloaded->getDestinations());
        self::assertSame($remainingId, (string) $reloaded->getDestinations()[0]->location->id);
    }

    public function test_driver_cannot_remove_another_profiles_destination(): void
    {
        $profile = $this->profile('first');
        $other = $this->profile('second');
        $foreign = new CatalogLocation(Uuid::v7(), $other, self::address('Чужая точка'), new \DateTimeImmutable());
        $own = new CatalogLocation(Uuid::v7(), $profile, self::address('Своя точка'), new \DateTimeImmutable());
        $other->addDestination($foreign, new PositiveNumber(10));
        $profile->addDestination($own, new PositiveNumber(20));
        $this->em->persist($foreign);
        $this->em->persist($own);
        $this->em->flush();
        $this->em->clear();
        $this->authenticateAs('first');

        try {
            $this->commands->execute(new DeleteDriverDestinationCommand(0, locationId: Uuid::fromString($foreign->getId())));
            self::fail('Нельзя удалить направление другого профиля.');
        } catch (DestinationSelectionOutdatedException) {
            $this->em->clear();
            self::assertSame($own->getId(), (string) $this->profile('first')->getDestinations()[0]->location->id);
            self::assertSame($foreign->getId(), (string) $this->profile('second')->getDestinations()[0]->location->id);
        }
    }

    public function test_driver_cannot_edit_another_profiles_location(): void
    {
        $foreign = new CatalogLocation(Uuid::v7(), $this->profile('second'), self::address('Чужая точка'), new \DateTimeImmutable());
        $this->em->persist($foreign);
        $this->em->flush();
        $this->authenticateAs('first');
        $id = Uuid::fromString($foreign->getId());
        $proof = $this->locationProof($id);

        try {
            $this->commands->execute(new UpdateLocationCommand($id, self::address('Подмена'), $proof));
            self::fail('Чужую точку справочника нельзя изменить.');
        } catch (ForbiddenException $exception) {
            self::assertSame(403, $exception->getCode());
        }
        $this->em->clear();
        $stored = $this->em->find(CatalogLocation::class, $id);
        self::assertInstanceOf(CatalogLocation::class, $stored);
        self::assertSame('Чужая точка', $stored->snapshot()->city?->name);
    }

    public function test_changing_base_location_preserves_approved_waybill_history(): void
    {
        $this->authenticateAs('first');
        $profile = $this->profile('first');
        $baseId = $profile->getBase()->id;
        $this->commands->execute(new UpdateLocationCommand($baseId, self::address('Изменённая база'), $this->locationProof($baseId)));
        $this->em->clear();

        self::assertSame('Изменённая база', $this->profile('first')->getBase()->city?->name);
        $approved = $this->em->getRepository(Waybill::class)->findOneBy(['number' => 1]);
        self::assertInstanceOf(Waybill::class, $approved);
        self::assertTrue($approved->isLocked());
        self::assertSame('База', $approved->base()->city?->name);
    }

    public function test_location_search_is_scoped_to_the_current_driver(): void
    {
        $own = new CatalogLocation(Uuid::v7(), $this->profile('first'), self::address('Наш дом'), new \DateTimeImmutable());
        $foreign = new CatalogLocation(Uuid::v7(), $this->profile('second'), self::address('Наш дом'), new \DateTimeImmutable());
        $this->em->persist($own);
        $this->em->persist($foreign);
        $this->em->flush();
        $this->authenticateAs('first');

        $result = $this->queries->execute(new GetPagedLocationsQuery(new LocationFilter('second', 'Наш дом', Pager::fromPage(1, 10))));

        self::assertCount(1, $result->items);
        self::assertSame($own->getId(), $result->items[0]->getId());
    }

    public function test_driver_can_use_and_read_foreign_location_in_waybill_without_editing_catalog(): void
    {
        $foreign = new CatalogLocation(Uuid::v7(), $this->profile('second'), self::address('Чужая точка'), new \DateTimeImmutable());
        $this->em->persist($foreign);
        $this->em->flush();
        $this->authenticateAs('first');
        $this->commands->execute(new EnterVehicleCommand($this->vehicleId));
        $this->em->clear();

        self::assertTrue($this->access()->canEdit($this->vehicle()));
        $draft = $this->em->getRepository(Waybill::class)->findOneBy(['number' => 2]);
        self::assertInstanceOf(Waybill::class, $draft);
        self::assertFalse($draft->isLocked());
        self::assertSame([], $draft->trips());
        $draftId = $draft->getId();
        $foreignId = $foreign->getId();
        $this->em->clear();
        $edit = $this->queries->execute(new GetWaybillForEditQuery($draftId, locationIds: [$foreignId], refreshVehicle: true));
        self::assertTrue($edit->isSuccess());
        self::assertSame('Чужая точка', $edit->getBody()->locations[$foreignId]->city);
        $this->em->clear();
        $form = $this->queries->execute(new GetWaybillFormLocationsQuery($draftId, false, [$foreignId]));
        self::assertSame('Чужая точка', $form->locations[$foreignId]->city);
        self::assertFalse($form->permissions[$foreignId]);
        self::assertNotSame('', $form->proofs[$foreignId]);

        $input = (new WaybillInputMapper())->mapForUpdate([
            'number' => '2', 'from' => '2026-02-01', 'to' => '2026-02-28', 'odometerEnd' => '110',
            'fuelRemaining' => '30', 'fuelType' => 'АИ-95',
            'trips' => [['date' => '2026-02-10', 'distance' => '10', 'linked' => '1', 'locationId' => $foreignId]],
        ]);
        $this->em->clear();
        $this->commands->execute(new UpdateWaybillCommand($draftId, 1, $input));
        $this->em->clear();
        $edit = $this->queries->execute(new GetWaybillForEditQuery($draftId, withPredecessor: true, locationIds: [$foreignId], refreshVehicle: true));
        self::assertTrue($edit->isSuccess());
        self::assertSame('Чужая точка', $edit->getBody()->locations[$foreignId]->city);
        self::assertSame($foreignId, $edit->getBody()->trips[0]->trip->location->id);
        $this->em->clear();
        $form = $this->queries->execute(new GetWaybillFormLocationsQuery($draftId, false, [$foreignId]));
        self::assertSame('Чужая точка', $form->locations[$foreignId]->city);
        self::assertFalse($form->permissions[$foreignId]);
        self::assertNotSame('', $form->proofs[$foreignId]);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM waybills_route_log WHERE draft_waybill_id = ? AND location->>'id' = ?", [$draftId, $foreignId]));
        self::assertSame('Чужая точка', $this->em->getConnection()->fetchOne('SELECT city FROM waybills_location WHERE id = ?', [$foreignId]));
    }

    public function test_updating_the_enterprise_without_an_id_keeps_coordinates(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->profile('first'), self::address('Москва', 'Улица', '1', 'Старое название', 55.75, 37.61), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->flush();
        $this->authenticateAs('first');

        $updatedAddress = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Улица', '1', 'Новое название');
        $this->commands->execute(new UpdateLocationCommand($id, $updatedAddress, $this->locationProof($id)));

        $this->em->clear();
        $updated = $this->em->find(CatalogLocation::class, $id);
        self::assertInstanceOf(CatalogLocation::class, $updated);
        self::assertSame('Новое название', $updated->snapshot()->enterprise);
        self::assertSame(55.75, $updated->snapshot()->latitude);
        self::assertSame(37.61, $updated->snapshot()->longitude);
    }

    public function test_explicitly_clearing_coordinates_when_updating_address(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->profile('first'), self::address('Москва', 'Старая улица', '1', null, 55.75, 37.61), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->flush();
        $this->authenticateAs('first');

        $this->commands->execute(new UpdateLocationCommand($id, self::address('Москва', 'Новая улица'), $this->locationProof($id)));

        $this->em->clear();
        $updated = $this->em->find(CatalogLocation::class, $id);
        self::assertInstanceOf(CatalogLocation::class, $updated);
        self::assertNull($updated->snapshot()->latitude);
        self::assertNull($updated->snapshot()->longitude);
    }

    public function test_updating_the_address_with_omitted_coordinates_keeps_old_coordinates(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->profile('first'), self::address('Москва', 'Старая улица', '1', null, 55.75, 37.61), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->flush();
        $this->authenticateAs('first');

        $updatedAddress = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Новая улица', '1');
        $this->commands->execute(new UpdateLocationCommand($id, $updatedAddress, $this->locationProof($id)));

        $this->em->clear();
        $updated = $this->em->find(CatalogLocation::class, $id);
        self::assertInstanceOf(CatalogLocation::class, $updated);
        self::assertSame('Новая улица', $updated->snapshot()->street);
        self::assertSame(55.75, $updated->snapshot()->latitude);
        self::assertSame(37.61, $updated->snapshot()->longitude);
    }

    private function countVisibleWaybills(): int
    {
        $result = $this->queries->execute(new GetPagedWaybillsQuery(vehicleId: $this->vehicleId));
        self::assertInstanceOf(PagedWaybillsDTO::class, $result);

        return $result->total;
    }

    private function access(): WaybillAccessControl
    {
        return static::getContainer()->get(WaybillAccessControl::class);
    }

    private function locationProof(Uuid|string $id): string
    {
        $location = $this->em->find(CatalogLocation::class, (string) $id);
        self::assertInstanceOf(CatalogLocation::class, $location);

        return $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->actor, $location->snapshot());
    }

    private function vehicle(): Vehicle
    {
        return $this->em->find(Vehicle::class, $this->vehicleId) ?? throw new \LogicException('Автомобиль не найден.');
    }

    private function profile(string $owner): DriverProfile
    {
        return $this->em->getRepository(DriverProfile::class)->findOneBy(['ownerId' => $owner]) ?? throw new \LogicException('Профиль водителя не найден.');
    }

    private static function address(string $city, string $street = 'Транспортная', string $house = '1', ?string $enterprise = null, ?float $latitude = null, ?float $longitude = null): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), $street, $house, $enterprise, $latitude, $longitude);
    }

    private function driver(string $owner): DriverProfile
    {
        return new DriverProfile(Uuid::v7(), $owner, new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
    }

    /** @param list<string> $roles */
    private function authenticateAs(string $id, array $roles = ['ROLE_USER']): void
    {
        $this->actor = $id;
        $user = new class($id, $roles) implements AuthUserInterface {
            /** @param list<string> $roles */
            public function __construct(private string $id, private array $roles)
            {
            }

            public function getUlid(): string
            {
                return $this->id;
            }

            public function getEmail(): Email
            {
                return new Email('test@example.com');
            }

            public function getRoles(): array
            {
                return $this->roles;
            }

            public function getPassword(): ?string
            {
                return null;
            }

            public function getUserIdentifier(): string
            {
                return $this->id;
            }

            public function eraseCredentials(): void
            {
            }
        };
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new PreAuthenticatedToken($user, 'test', $user->getRoles()));
    }
}
