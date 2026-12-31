<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Application\UseCase;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Aggregate\ValueObject\Email;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Domain\Security\AuthUserInterface;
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
use App\Shared\Infrastructure\Database\Migrations\Version20261121000010;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000001;
use App\Shared\Infrastructure\Database\Migrations\Version20261130000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261208000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261210000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261212000000;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Tests\Support\CreateWaybillFixtureTrait;
use App\Waybills\Application\DTO\RefuelingInput;
use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommandHandler;
use App\Waybills\Application\UseCase\Command\CreateLocation\CreateLocationCommand;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommandHandler;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQuery;
use App\Waybills\Application\UseCase\Query\GetPagedLocations\GetPagedLocationsQuery;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillFormLocations\GetWaybillFormLocationsQuery;
use App\Waybills\Application\UseCase\Query\PreviewWaybillRoute\PreviewWaybillRouteQuery;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refueling;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\ProfileFilter;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillInputMapper;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

final class WaybillUseCasesTest extends KernelTestCase
{
    use CreateWaybillFixtureTrait;

    private CommandBusInterface $commands;
    private QueryBusInterface $queries;
    private EntityManagerInterface $em;
    private VehicleRepositoryInterface $vehicles;
    private DriverProfileRepositoryInterface $profiles;
    private WaybillRepositoryInterface $waybills;
    private LocationCatalog $locations;
    private LocationSnapshotSigner $locationSigner;
    private Vehicle $vehicle;
    private string $owner;
    private string $other;
    private string $actor = '';
    /** @var list<string> */
    private array $fixtureLocationIds;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $container->set(CachedAuditPolicy::class, new CachedAuditPolicy($container->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $this->em = $container->get(EntityManagerInterface::class);
        $connection = $this->em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET search_path TO pg_temp');
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261121000005::class, Version20261121000006::class, Version20261121000007::class, Version20261121000008::class, Version20261121000009::class, Version20261121000010::class, Version20261122000000::class, Version20261122000001::class, Version20261130000000::class, Version20261208000000::class, Version20261210000000::class, Version20261212000000::class] as $migrationClass) {
            $this->applyTemporaryMigration($migrationClass);
        }
        $this->applyTemporaryMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261224000000::class);
        $this->applyTemporaryMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261230000000::class);
        $this->applyTemporaryMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261231000000::class);
        $connection->executeStatement('SET search_path TO pg_temp, public');
        $this->commands = $container->get(CommandBusInterface::class);
        $this->queries = $container->get(QueryBusInterface::class);
        $this->vehicles = $container->get(VehicleRepositoryInterface::class);
        $this->profiles = $container->get(DriverProfileRepositoryInterface::class);
        $this->waybills = $container->get(WaybillRepositoryInterface::class);
        $this->locations = $container->get(LocationCatalog::class);
        $this->locationSigner = $container->get(LocationSnapshotSigner::class);
        $this->owner = (string) Uuid::v7();
        $this->other = (string) Uuid::v7();
        $profile = $this->profile($this->owner, 'Направление водителя');
        $this->profile($this->other, 'Другой клиент');
        $this->fixtureLocationIds = $connection->fetchFirstColumn('SELECT id FROM waybills_location ORDER BY id');
        $this->vehicle = new Vehicle(Uuid::v7(), 'Автомобиль', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $this->baseLocation($profile), 100, BigDecimal::of(10));
        $this->vehicle->enter($profile);
        $this->vehicles->add($this->vehicle);
        $this->authenticateAs($this->owner);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
        parent::tearDown();
    }

    private function deleteFailure(DeleteWaybillCommand $command): AppException
    {
        try {
            $this->commands->execute($command);
        } catch (AppException $exception) {
            return $exception;
        }

        self::fail('Удаление должно завершиться ошибкой.');
    }

    private function createFailure(CreateWaybillCommand $command): AppException
    {
        try {
            $this->commands->execute($command);
        } catch (AppException $exception) {
            return $exception;
        }

        self::fail('Создание должно завершиться ошибкой.');
    }

    private function waybillWriteFailure(UpdateWaybillCommand|ApproveWaybillCommand $command): AppException
    {
        try {
            $this->commands->execute($command);
        } catch (AppException $exception) {
            return $exception;
        }

        self::fail('Операция должна завершиться ошибкой.');
    }

    /** @param list<WaybillPeriod> $absences */
    private function createWaybill(string $vehicleId, WaybillPeriod $period, ?int $odometerEnd = null, ?Fuel $fuel = null, bool $routePresent = false, ?int $expectedOdometerStart = null, ?string $expectedFuelStart = null, ?RefuelingInputs $refuelings = null, array $absences = [], ?int $number = null, TripInput ...$trips): string
    {
        $input = $this->createWaybillInput($period, $odometerEnd, $fuel, $routePresent, $expectedOdometerStart, $expectedFuelStart, $refuelings, $absences, $number, ...$trips);
        $result = $this->commands->execute(new CreateWaybillCommand($vehicleId, $input));
        self::assertNotSame('', $result->id);

        return $result->id;
    }

    public function test_shared_vehicle_scope_and_admin_owner_profile(): void
    {
        $firstPeriod = $this->period('2026-10-01', '2026-10-10');
        $first = $this->createWaybill($this->vehicle->getId(), $firstPeriod, fuel: $this->fuel());
        $this->authenticateAs($this->other);
        $overlappingPeriod = $this->period('2026-10-10', '2026-10-20');
        $command = new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($overlappingPeriod));
        self::assertSame(403, $this->createFailure($command)->getCode());
        try {
            $this->em->getConnection()->transactional(fn () => (static::getContainer()->get(CreateWaybillCommandHandler::class))($command));
            self::fail('Посторонний водитель не может создать лист занятого автомобиля.');
        } catch (ForbiddenException) {
        }
        try {
            $this->queries->execute(new GetWaybillQuery($first));
            self::fail('Чужой лист недоступен.');
        } catch (ForbiddenException) {
        }
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($first, 1, $firstPeriod, null, $this->fuel(), false));
        self::assertSame(403, $error->getCode());
        self::assertSame('Недостаточно прав для этого действия.', $error->getMessage());
        self::assertSame(403, $this->deleteFailure(new DeleteWaybillCommand($first, 1))->getCode());
        self::assertNotNull($this->waybills->findOneById($first));
        $this->authenticateAs('admin-'.Uuid::v7(), ['ROLE_ADMIN']);
        $result = $this->commands->execute(self::updateWaybillCommand($first, 1, $firstPeriod, null, $this->fuel(), false));
        self::assertSame($first, $result->id);
        $others = $this->queries->execute(new GetPagedWaybillsQuery(vehicleId: $this->vehicle->getId()));
        self::assertSame(0, $others->total);
        self::assertSame([], $others->items);
        $this->authenticateAs($this->owner, ['ROLE_ADMIN']);
        $own = $this->queries->execute(new GetPagedWaybillsQuery(vehicleId: $this->vehicle->getId()));
        self::assertSame(1, $own->total);
        self::assertSame($first, $own->items[0]->id);
    }

    public function test_owner_can_delete_draft_without_reusing_its_number(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());

        $result = $this->commands->execute(new DeleteWaybillCommand($id, 1));
        self::assertSame($id, $result->id);

        $this->em->clear();
        self::assertNull($this->waybills->findOneById($id));
        $next = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        self::assertSame(2, $this->sheet($next)->getNumber());
    }

    public function test_manager_can_delete_draft_of_vehicle_without_driver_but_former_driver_cannot(): void
    {
        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), fuel: $this->fuel());
        $driver = $this->vehicle->driver();
        self::assertNotNull($driver);
        $this->vehicle->leave($driver);
        $this->vehicles->add($this->vehicle);
        $connection = $this->em->getConnection();
        $before = $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]);
        self::assertIsArray($before);

        self::assertSame(403, $this->deleteFailure(new DeleteWaybillCommand($id, 1))->getCode());
        self::assertSame($before, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));

        $this->authenticateAs('admin-'.Uuid::v7(), ['ROLE_ADMIN']);
        $result = $this->commands->execute(new DeleteWaybillCommand($id, 1));
        self::assertSame($id, $result->id);
        self::assertFalse($connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_delete_access_follows_the_current_driver_after_driver_change(): void
    {
        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), fuel: $this->fuel());
        $profiles = $this->profiles->findByFilter(new ProfileFilter($this->other, Pager::fromPage(1, 1)));
        $driver = $this->vehicle->driver();
        self::assertNotNull($driver);
        $this->vehicle->leave($driver);
        $this->vehicle->enter($profiles->items[0]);
        $this->vehicles->add($this->vehicle);
        $connection = $this->em->getConnection();
        $before = $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]);
        self::assertIsArray($before);

        self::assertSame(403, $this->deleteFailure(new DeleteWaybillCommand($id, 1))->getCode());
        self::assertSame($before, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));

        $this->authenticateAs($this->other);
        $result = $this->commands->execute(new DeleteWaybillCommand($id, 1));
        self::assertSame($id, $result->id);
        self::assertFalse($connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_approved_waybill_cannot_be_deleted_by_driver_or_manager(): void
    {
        $id = $this->createWaybill(
            $this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка'), 10)),
        );
        $this->commands->execute(new ApproveWaybillCommand($id, 1));
        $sheet = $this->sheet($id);
        self::assertTrue($sheet->isLocked());
        $version = $this->waybills->versionOf($sheet);
        $connection = $this->em->getConnection();
        $before = $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]);
        $routesBefore = $connection->fetchAllAssociative('SELECT * FROM waybills_route_log ORDER BY id');
        self::assertIsArray($before);
        self::assertNotEmpty($routesBefore);

        foreach ([[$this->owner, ['ROLE_USER']], ['admin-'.Uuid::v7(), ['ROLE_ADMIN']]] as [$actor, $roles]) {
            $this->authenticateAs($actor, $roles);
            self::assertSame(422, $this->deleteFailure(new DeleteWaybillCommand($id, $version))->getCode());
            self::assertSame($before, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
            self::assertSame($routesBefore, $connection->fetchAllAssociative('SELECT * FROM waybills_route_log ORDER BY id'));
        }
    }

    public function test_manual_number_becomes_the_basis_of_the_next_automatic_number(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 20);
        self::assertSame(20, $this->sheet($id)->getNumber());
        self::assertSame(21, $this->waybills->suggestedNumber($this->owner));

        $this->commands->execute(self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: 7));
        self::assertSame(7, $this->sheet($id)->getNumber());
        self::assertSame(8, $this->waybills->suggestedNumber($this->owner));

        $this->commands->execute(self::updateWaybillCommand($id, 2, $period, null, $this->fuel(), false));
        self::assertSame(8, (int) $this->em->getConnection()->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]));
        self::assertSame($id, $this->commands->execute(new DeleteWaybillCommand($id, 3))->id);
        $next = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());

        self::assertSame(8, $this->sheet($next)->getNumber());
        self::assertSame(9, $this->waybills->suggestedNumber($this->owner));
    }

    public function test_new_and_existing_locations_keep_manual_and_automatic_numbers_in_sequence(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $date = new \DateTimeImmutable('2026-10-03');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], 41,
            new TripInput(null, $date, new Destination(self::address('Первая точка'), 10)),
        );
        $sheet = $this->sheet($id);
        $locationId = $this->em->getConnection()->fetchOne('SELECT id FROM waybills_location WHERE city = ?', ['Первая точка']);
        self::assertIsString($locationId);
        self::assertSame(41, $sheet->getNumber());
        self::assertSame($locationId, (string) $sheet->trips()[0]->destination->location->id);
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));

        $this->commands->execute(self::updateWaybillCommand($id, 1, $period, 110, $this->fuel(), true, [], null, 7,
            new TripInput(null, $date, new Destination(self::address('Новая точка'), 10)),
        ));
        $sheet = $this->sheet($id);
        $newLocationId = $this->em->getConnection()->fetchOne('SELECT id FROM waybills_location WHERE city = ?', ['Новая точка']);
        self::assertIsString($newLocationId);
        self::assertSame(7, $sheet->getNumber());
        self::assertSame($newLocationId, (string) $sheet->trips()[0]->destination->location->id);
        self::assertSame(8, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(2, $this->addedLocationCount());

        self::assertSame($id, $this->commands->execute(new DeleteWaybillCommand($id, 2))->id);
        $next = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, $date, new Destination(self::address('Первая точка', id: Uuid::fromString($locationId)), 10)),
        );
        $sheet = $this->sheet($next);
        self::assertSame(8, $sheet->getNumber());
        self::assertSame($locationId, (string) $sheet->trips()[0]->destination->location->id);
        self::assertSame(9, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(2, $this->addedLocationCount());
    }

    public function test_existing_location_and_unchanged_number_do_not_reset_an_advanced_counter(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $address = new CatalogLocation(Uuid::v7(), $this->profileFor($this->owner), self::address('Известная точка'), new \DateTimeImmutable());
        $this->em->persist($address);
        $this->em->flush();
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $date = new \DateTimeImmutable('2026-10-03');
        $this->commands->execute(self::updateWaybillCommand($id, 1, $period, 110, $this->fuel(), true, [], null, 7,
            new TripInput(null, $date, new Destination($address->snapshot(), 10)),
        ));
        $sheet = $this->sheet($id);
        self::assertSame(7, $sheet->getNumber());
        self::assertSame($address->getId(), (string) $sheet->trips()[0]->destination->location->id);
        self::assertSame(8, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(1, $this->addedLocationCount());

        $this->em->getConnection()->executeStatement('UPDATE waybills_driver_profile SET next_waybill_number = 19 WHERE owner_id = ?', [$this->owner]);
        $trip = $sheet->trips()[0];
        $this->commands->execute(self::updateWaybillCommand($id, 2, $period, 110, $this->fuel(), true, [], null, 7,
            new TripInput($trip->id, $trip->date, $trip->destination),
        ));
        self::assertSame(7, $this->sheet($id)->getNumber());
        self::assertSame(19, $this->waybills->suggestedNumber($this->owner));
    }

    public function test_unchanged_number_with_a_new_location_does_not_update_an_advanced_counter(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE waybills_driver_profile SET next_waybill_number = 100 WHERE owner_id = ?', [$this->owner]);
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.reject_counter_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Неизменённый номер не должен обновлять счётчик';
            END;
            $$
            SQL);
        $connection->executeStatement('CREATE TRIGGER reject_counter_update BEFORE UPDATE OF next_waybill_number ON pg_temp.waybills_driver_profile FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_counter_update()');

        $this->commands->execute(self::updateWaybillCommand($id, 1, $period, 110, $this->fuel(), true, [], null, 41,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Новая точка'), 10)),
        ));

        $sheet = $this->sheet($id);
        $locationId = $connection->fetchOne('SELECT id FROM waybills_location WHERE city = ?', ['Новая точка']);
        self::assertIsString($locationId);
        self::assertSame($locationId, (string) $sheet->trips()[0]->destination->location->id);
        self::assertSame(41, $sheet->getNumber());
        self::assertSame(2, $this->waybills->versionOf($sheet));
        self::assertSame(100, $this->waybills->suggestedNumber($this->owner));
    }

    public function test_admin_edit_changes_only_the_vehicle_drivers_counter(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $this->authenticateAs($this->other);
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: 7));
        self::assertSame(403, $error->getCode());
        self::assertSame('Недостаточно прав для этого действия.', $error->getMessage());
        self::assertTrue($this->em->isOpen());
        $this->em->flush();
        self::assertSame(41, (int) $this->em->getConnection()->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(1, $this->waybills->suggestedNumber($this->other));
        $this->authenticateAs($this->other, ['ROLE_ADMIN']);

        $this->commands->execute(self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: 7));

        self::assertSame(8, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(1, $this->waybills->suggestedNumber($this->other));
        self::assertSame(7, $this->sheet($id)->getNumber());
    }

    public function test_two_open_forms_do_not_reserve_their_suggested_number(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $firstSuggestion = $this->waybills->suggestedNumber($this->owner);
        $secondSuggestion = $this->waybills->suggestedNumber($this->owner);
        self::assertSame(1, $firstSuggestion);
        self::assertSame($firstSuggestion, $secondSuggestion);

        $manual = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        self::assertSame($manual, $this->commands->execute(new DeleteWaybillCommand($manual, 1))->id);
        $automatic = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        self::assertSame(42, $this->sheet($automatic)->getNumber());
        self::assertSame($automatic, $this->commands->execute(new DeleteWaybillCommand($automatic, 1))->id);

        $chosen = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: $secondSuggestion);
        self::assertSame(1, $this->sheet($chosen)->getNumber());
        self::assertSame(2, $this->waybills->suggestedNumber($this->owner));
    }

    public function test_failed_update_rolls_back_a_new_location_and_detaches_the_sheet(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $sheet = $this->sheet($id);
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($id, 1, $period, 109, $this->fuel(), true, [], null, 7,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Отклонённая точка'), 10)),
        ));
        self::assertStringContainsString('не может превышать', $error->getMessage());
        self::assertSame(422, $error->getCode());

        self::assertTrue($this->em->isOpen());
        self::assertFalse($this->em->contains($sheet));
        $this->em->flush();
        self::assertSame(0, $this->addedLocationCount());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        $restored = $this->waybills->findOneById($id);
        self::assertInstanceOf(Waybill::class, $restored);
        self::assertSame(41, $restored->getNumber());
        self::assertSame(1, $this->waybills->versionOf($restored));
        $retry = $this->commands->execute(self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: 7));
        self::assertSame($id, $retry->id);
        self::assertSame(7, $this->sheet($id)->getNumber());
    }

    public function test_conflicting_update_through_the_bus_cannot_be_written_by_a_later_flush(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $sheet = $this->sheet($id);
        $this->em->getConnection()->executeStatement('UPDATE waybills_waybill SET version = 2 WHERE id = ?', [$id]);
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($id, 1, $period, 110, $this->fuel(), true, [], null, 7,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка конфликта'), 10)),
        ));
        self::assertStringContainsString('изменился', $error->getMessage());
        self::assertSame(422, $error->getCode());

        self::assertFalse($this->em->contains($sheet));
        $this->em->flush();
        self::assertSame(41, (int) $this->em->getConnection()->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(0, $this->addedLocationCount());
    }

    public function test_bus_rolls_back_and_clears_the_manager_if_its_final_flush_fails(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $sheet = $this->sheet($id);
        $listener = new class {
            public int $flushes = 0;

            public function postFlush(PostFlushEventArgs $event): void
            {
                if (3 === ++$this->flushes) {
                    throw new \RuntimeException('Ошибка завершающего flush шины.');
                }
            }
        };
        $events = $this->em->getEventManager();
        $events->addEventListener(Events::postFlush, $listener);
        try {
            $this->commands->execute(self::updateWaybillCommand($id, 1, $period, 110, $this->fuel(), true, [], null, 7,
                new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка перед ошибкой шины'), 10)),
            ));
            self::fail('Исключение завершающего flush должно отклонить команду.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Ошибка завершающего flush шины.', $exception->getMessage());
        } finally {
            $events->removeEventListener(Events::postFlush, $listener);
        }

        self::assertSame(3, $listener->flushes);
        self::assertTrue($this->em->isOpen());
        self::assertFalse($this->em->contains($sheet));
        $this->em->flush();
        self::assertSame(0, $this->addedLocationCount());
        self::assertSame(41, (int) $this->em->getConnection()->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
    }

    public function test_delete_failure_throws_error_and_clears_managed_state(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $sheet = $this->sheet($id);
        $sheet->changeNumber(7);
        $error = $this->deleteFailure(new DeleteWaybillCommand($id, 0));
        self::assertStringContainsString('изменился', $error->getMessage());
        self::assertSame(422, $error->getCode());
        self::assertFalse($this->em->contains($sheet));
        self::assertSame(41, (int) $this->em->getConnection()->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        $this->em->clear();
    }

    public function test_delete_rolls_back_after_sql_changes_and_can_be_retried(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill(
            $this->vehicle->getId(), $period, 110, $this->fuel(), true, null, null,
            new RefuelingInputs(new RefuelingInput(null, new \DateTimeImmutable('2026-10-03'), FuelType::Ai95, BigDecimal::of(5))), [], 41,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка удаления'), 10)),
        );
        $sheet = $this->sheet($id);
        $listener = new class {
            public function postFlush(PostFlushEventArgs $event): void
            {
                throw new AppException('Проверка отката удаления.');
            }
        };
        $events = $this->em->getEventManager();
        $events->addEventListener(Events::postFlush, $listener);
        try {
            $this->commands->execute(new DeleteWaybillCommand($id, 1));
            self::fail('Ошибка завершающего flush должна распространяться.');
        } catch (AppException $exception) {
            self::assertSame('Проверка отката удаления.', $exception->getMessage());
        } finally {
            $events->removeEventListener(Events::postFlush, $listener);
        }

        self::assertFalse($this->em->contains($sheet));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_route_log WHERE draft_waybill_id = ?', [$id]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_fuel_operation WHERE draft_waybill_id = ?', [$id]));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        self::assertNotNull($this->waybills->findOneById($id));
        self::assertSame($id, $this->commands->execute(new DeleteWaybillCommand($id, 1))->id);
        self::assertNull($this->waybills->findOneById($id));
    }

    public function test_delete_propagates_unexpected_failure_after_rollback(): void
    {
        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), fuel: $this->fuel());
        $listener = new class {
            public function postFlush(PostFlushEventArgs $event): void
            {
                throw new \RuntimeException('Ошибка после удаления.');
            }
        };
        $events = $this->em->getEventManager();
        $events->addEventListener(Events::postFlush, $listener);
        try {
            $this->commands->execute(new DeleteWaybillCommand($id, 1));
            self::fail('Неожиданное исключение не должно превращаться в результат.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Ошибка после удаления.', $exception->getMessage());
        } finally {
            $events->removeEventListener(Events::postFlush, $listener);
        }

        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertNotNull($this->waybills->findOneById($id));
    }

    public function test_delete_missing_waybill_throws_not_found(): void
    {
        $error = $this->deleteFailure(new DeleteWaybillCommand((string) Uuid::v7(), 1));
        self::assertSame(404, $error->getCode());
        self::assertSame('Путевой лист не найден.', $error->getMessage());
    }

    public function test_delete_commit_failure_rolls_back_and_allows_retry(): void
    {
        if (\DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver::isKeepStaticConnections()) {
            self::markTestSkipped('Для проверки реального commit запустите этот тест с --no-extensions.');
        }

        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), fuel: $this->fuel());
        $sheet = $this->sheet($id);
        $connection = $this->em->getConnection();
        self::assertFalse($connection->isTransactionActive());
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.reject_waybill_delete_at_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'TEST_DELETE_COMMIT_FAILURE';
            END;
            $$
            SQL);
        $connection->executeStatement('CREATE CONSTRAINT TRIGGER reject_waybill_delete_at_commit AFTER DELETE ON pg_temp.waybills_waybill DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_waybill_delete_at_commit()');

        try {
            $this->commands->execute(new DeleteWaybillCommand($id, 1));
            self::fail('Ошибка при commit должна отклонить удаление.');
        } catch (\Doctrine\DBAL\Exception $exception) {
            self::assertStringContainsString('TEST_DELETE_COMMIT_FAILURE', $exception->getMessage());
        }

        self::assertFalse($connection->isTransactionActive());
        self::assertFalse($this->em->contains($sheet));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertNotNull($this->waybills->findOneById($id));
        $connection->executeStatement('DROP TRIGGER reject_waybill_delete_at_commit ON pg_temp.waybills_waybill');
        self::assertSame($id, $this->commands->execute(new DeleteWaybillCommand($id, 1))->id);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_update_commit_failure_discards_tracked_version_and_allows_retry(): void
    {
        if (\DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver::isKeepStaticConnections()) {
            self::markTestSkipped('Для проверки реального commit запустите этот тест с --no-extensions.');
        }
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $sheet = $this->sheet($id);
        $connection = $this->em->getConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.reject_waybill_update_at_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'TEST_UPDATE_COMMIT_FAILURE';
            END;
            $$
            SQL);
        $connection->executeStatement('CREATE CONSTRAINT TRIGGER reject_waybill_update_at_commit AFTER UPDATE ON pg_temp.waybills_waybill DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_waybill_update_at_commit()');
        try {
            $this->commands->execute(self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: 50));
            self::fail('Ошибка commit должна отклонить обновление.');
        } catch (\Doctrine\DBAL\Exception $exception) {
            self::assertStringContainsString('TEST_UPDATE_COMMIT_FAILURE', $exception->getMessage());
        }

        self::assertFalse($connection->isTransactionActive());
        self::assertFalse($this->em->contains($sheet));
        self::assertSame(41, (int) $connection->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        try {
            $this->waybills->versionOf($sheet);
            self::fail('Версия отсоединённого листа должна быть сброшена.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('не загружена', $exception->getMessage());
        }
        $connection->executeStatement('DROP TRIGGER reject_waybill_update_at_commit ON pg_temp.waybills_waybill');
        $result = $this->commands->execute(self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: 50));
        self::assertSame($id, $result->id);
        $restored = $this->sheet($id);
        self::assertSame(50, $restored->getNumber());
        self::assertSame(2, $this->waybills->versionOf($restored));
    }

    #[DataProvider('commitFailureOperations')]
    public function test_creation_and_approval_commit_failure_roll_back_and_allow_retry(bool $approving): void
    {
        if (\DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver::isKeepStaticConnections()) {
            self::markTestSkipped('Для проверки реального commit запустите этот тест с --no-extensions.');
        }
        $period = $this->period('2026-10-01', '2026-10-10');
        $trip = new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10));
        $id = $approving ? $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, number: 41, trips: $trip) : null;
        $sheet = null === $id ? null : $this->sheet($id);
        $command = null === $sheet
            ? new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($period, 110, $this->fuel(), true, null, null, null, [], 41, $trip))
            : new ApproveWaybillCommand($id, changes: $this->changeNumber($sheet, $period, 50));
        $connection = $this->em->getConnection();
        $before = $connection->fetchAllAssociative('SELECT * FROM waybills_waybill ORDER BY id');
        $counter = $this->waybills->suggestedNumber($this->owner);
        $locations = $this->addedLocationCount();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.reject_waybill_write_at_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'TEST_WAYBILL_COMMIT_FAILURE';
            END;
            $$
            SQL);
        $event = $approving ? 'UPDATE' : 'INSERT';
        $connection->executeStatement('CREATE CONSTRAINT TRIGGER reject_waybill_write_at_commit AFTER '.$event.' ON pg_temp.waybills_waybill DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_waybill_write_at_commit()');
        try {
            $this->commands->execute($command);
            self::fail('Ошибка commit должна отклонить операцию.');
        } catch (\Doctrine\DBAL\Exception $exception) {
            self::assertStringContainsString('TEST_WAYBILL_COMMIT_FAILURE', $exception->getMessage());
        }
        self::assertFalse($connection->isTransactionActive());
        self::assertSame($before, $connection->fetchAllAssociative('SELECT * FROM waybills_waybill ORDER BY id'));
        self::assertSame($counter, $this->waybills->suggestedNumber($this->owner));
        self::assertSame($locations, $this->addedLocationCount());
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM waybills_fuel_operation WHERE type = 'reconciliation'"));
        if (null !== $sheet) {
            self::assertFalse($this->em->contains($sheet));
        }
        $connection->executeStatement('DROP TRIGGER reject_waybill_write_at_commit ON pg_temp.waybills_waybill');
        $retry = $this->commands->execute($command);
        if ($approving) {
            self::assertSame($id, $retry->id);
            self::assertTrue($retry->approved);
            self::assertTrue($this->sheet($id)->isLocked());
        } else {
            self::assertNotNull($this->waybills->findOneById($retry->id));
            self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function commitFailureOperations(): iterable
    {
        yield 'создание' => [false];
        yield 'сохранение и утверждение' => [true];
    }

    public function test_delete_flush_failure_rolls_back_and_closed_manager_can_be_replaced(): void
    {
        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), fuel: $this->fuel());
        $profile = $this->profileFor($this->owner);
        $location = new CatalogLocation(Uuid::v7(), $profile, self::address('Точка'), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->flush();
        // Разные UUID проходят identity map, но совпадающий адрес нарушает уникальный индекс при flush.
        $this->em->persist(new CatalogLocation(Uuid::v7(), $profile, self::address('Точка'), new \DateTimeImmutable()));
        $connection = $this->em->getConnection();

        try {
            $this->commands->execute(new DeleteWaybillCommand($id, 1));
            self::fail('Ошибка записи при flush должна отклонить удаление.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
        }

        self::assertFalse($this->em->isOpen());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$id]));
        $manager = static::getContainer()->get(ManagerRegistry::class)->resetManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertTrue($manager->isOpen());
        self::assertNotNull($manager->find(Waybill::class, $id));
    }

    public function test_manual_numbers_do_not_add_global_uniqueness_and_keep_driver_sequences_independent(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $first = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 7);
        $otherProfile = $this->profile('third', 'Третий клиент');
        $otherVehicle = new Vehicle(Uuid::v7(), 'Другой автомобиль', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $this->baseLocation($otherProfile), 100, BigDecimal::of(10));
        $otherVehicle->enter($otherProfile);
        $this->vehicles->add($otherVehicle);
        $this->authenticateAs('third');

        $second = $this->createWaybill($otherVehicle->getId(), $period, fuel: $this->fuel(), number: 7);

        self::assertNotSame($first, $second);
        self::assertSame(7, $this->waybills->findOneById($first)?->getNumber());
        self::assertSame(7, $this->sheet($second)->getNumber());
        self::assertSame(8, $this->waybills->suggestedNumber($this->owner));
        self::assertSame(8, $this->waybills->suggestedNumber('third'));
    }

    public function test_maximum_manual_number_is_saved_and_next_automatic_allocation_reports_exhaustion(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 2147483647);

        self::assertSame(2147483647, $this->sheet($id)->getNumber());
        self::assertSame(2147483648, (int) $this->em->getConnection()->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]));
        $command = new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($period, fuel: $this->fuel()));
        $error = $this->createFailure($command);
        self::assertSame('Автоматическая нумерация путевых листов исчерпана. Укажите номер вручную.', $error->getMessage());
        try {
            $this->em->getConnection()->transactional(fn () => (static::getContainer()->get(CreateWaybillCommandHandler::class))($command));
            self::fail('Автоматическая нумерация путевых листов исчерпана. Укажите номер вручную.');
        } catch (AppException $exception) {
            self::assertSame('Автоматическая нумерация путевых листов исчерпана. Укажите номер вручную.', $exception->getMessage());
        }
    }

    public function test_automatic_allocation_at_maximum_can_be_restarted_with_a_manual_number(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $this->em->getConnection()->executeStatement('UPDATE waybills_driver_profile SET next_waybill_number = ? WHERE owner_id = ?', [Waybill::MAX_NUMBER, $this->owner]);
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        self::assertSame(Waybill::MAX_NUMBER, $this->sheet($id)->getNumber());
        self::assertSame(Waybill::MAX_NUMBER + 1, $this->waybills->suggestedNumber($this->owner));
        self::assertSame($id, $this->commands->execute(new DeleteWaybillCommand($id, 1))->id);
        $error = $this->createFailure(new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($period, fuel: $this->fuel())));
        self::assertStringContainsString('исчерпана', $error->getMessage());
        self::assertSame(Waybill::MAX_NUMBER + 1, $this->waybills->suggestedNumber($this->owner));
        $manual = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 7);
        self::assertSame(7, $this->sheet($manual)->getNumber());
        self::assertSame(8, $this->waybills->suggestedNumber($this->owner));
    }

    public function test_number_range_is_checked_for_saves_and_previews_without_mutating_the_sheet(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel(), number: 41);
        $sheet = $this->sheet($id);
        $result = $this->queries->execute(new PreviewWaybillRouteQuery($this->vehicle->getId(), self::updateWaybillCommand($id, 1, $period, 160, $this->fuel(), true, number: Waybill::MAX_NUMBER), null, []));
        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        self::assertSame(41, $sheet->getNumber());
        self::assertTrue($this->em->contains($sheet));
        self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
        $this->em->flush();
        self::assertSame(41, (int) $this->em->getConnection()->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));

        foreach ([0, Waybill::MAX_NUMBER + 1] as $number) {
            foreach ([
                new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($period, fuel: $this->fuel(), number: $number)),
                self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false, number: $number),
                new PreviewWaybillRouteQuery($this->vehicle->getId(), $this->createWaybillInput($period, odometerEnd: 160, routePresent: true, number: $number), null, []),
                new PreviewWaybillRouteQuery($this->vehicle->getId(), self::updateWaybillCommand($id, 1, $period, 160, $this->fuel(), true, number: $number), null, []),
            ] as $command) {
                if ($command instanceof CreateWaybillCommand) {
                    $message = $this->createFailure($command)->getMessage();
                } elseif ($command instanceof UpdateWaybillCommand) {
                    $error = $this->waybillWriteFailure($command);
                    self::assertSame(422, $error->getCode());
                    $message = $error->getMessage();
                } else {
                    $result = $this->queries->execute($command);
                    self::assertFalse($result->isSuccess(), 'Недопустимый номер должен быть отклонён доменом.');
                    self::assertNull($result->getBody());
                    $message = $result->getError()->message;
                }
                self::assertStringContainsString('Номер путевого листа', $message);
                $this->em->flush();
                self::assertSame(41, (int) $this->em->getConnection()->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
                self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
                self::assertSame(42, $this->waybills->suggestedNumber($this->owner));
            }
        }
    }

    public function test_unlisted_fuel_type_is_rejected(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($id, 1, $period, null, new Fuel(10, 5, new Refuelings(), 'АИ-92'), false));
        self::assertSame(422, $error->getCode());
        self::assertSame('Марка топлива «АИ-92» не указана в карточке автомобиля. Добавьте её обратно в карточку автомобиля.', $error->getMessage());
    }

    public function test_manual_routes_survive_creation_and_failed_update(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $date = new \DateTimeImmutable('2026-10-03');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        $this->commands->execute(self::updateWaybillCommand($id, 1, $period, 120, $this->fuel(), true, [], null, null,
            new TripInput(null, $date, new Destination(self::address('Ручная точка'), 10)),
            new TripInput(null, $date, new Destination(self::address('База'), 10)),
        ));
        $sheet = $this->sheet($id);
        $manual = $sheet->trips();
        self::assertCount(2, $manual);
        self::assertSame([RouteLogOrigin::Manual, RouteLogOrigin::Manual], array_map(static fn (RouteLog $log): RouteLogOrigin => $log->origin, $manual));
        $inputs = array_map(static fn (RouteLog $log): TripInput => new TripInput($log->id, $log->date, $log->destination), $manual);
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($id, $this->waybills->versionOf($sheet), $period, 119, $this->fuel(), true, [], null, null, ...$inputs));
        self::assertStringContainsString('не может превышать', $error->getMessage());
        self::assertSame(422, $error->getCode());
        $unchanged = $this->sheet($id);
        self::assertSame(120, $unchanged->odometerEnd());
        self::assertSame(array_map(static fn (RouteLog $log): string => (string) $log->id, $manual), array_map(static fn (RouteLog $log): string => (string) $log->id, $unchanged->trips()));
        $error = $this->waybillWriteFailure(self::updateWaybillCommand($id, $this->waybills->versionOf($unchanged), $period, 121, $this->fuel(), true, [], null, null, ...$inputs));
        self::assertStringContainsString('должен совпадать', $error->getMessage());
        self::assertSame(422, $error->getCode());
        $unchanged = $this->sheet($id);
        self::assertSame(120, $unchanged->odometerEnd());
        self::assertSame(array_map(static fn (RouteLog $log): string => (string) $log->id, $manual), array_map(static fn (RouteLog $log): string => (string) $log->id, $unchanged->trips()));
    }

    public function test_creates_draft_with_trips_and_final_fuel_in_one_command(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $fuel = new Fuel(10, 20, new Refuelings(new PositiveNumber(12.5)), 'АИ-95');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 315, $fuel, true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Первая точка'), 15)),
            new TripInput(null, new \DateTimeImmutable('2026-10-04'), new Destination(self::address('Вторая точка'), 200)),
        );

        $sheet = $this->sheet($id);
        self::assertSame(1, $sheet->getNumber());
        self::assertSame(315, $sheet->odometerEnd());
        self::assertSame(215, $sheet->route()->distance());
        self::assertCount(2, $sheet->trips());
        self::assertSame(12.5, $sheet->fuel()->refuelings()->total());
        self::assertSame(20, $sheet->fuel()->remaining());
        self::assertSame(1, $this->waybills->versionOf($sheet));
    }

    public function test_failed_full_creation_preserves_number_and_writes_nothing(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        foreach ([114, 116] as $invalidOdometer) {
            $command = new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($period, $invalidOdometer, null, true, 100, '10', null, [], 41,
                new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка'), 15)),
            ));
            self::assertNotSame('', $this->createFailure($command)->getMessage());
            self::assertTrue($this->em->isOpen());
            $this->em->flush();
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
            self::assertSame(0, $this->addedLocationCount());
            self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]));
            try {
                $this->em->getConnection()->transactional(fn () => (static::getContainer()->get(CreateWaybillCommandHandler::class))($command));
                self::fail('Показание не совпадает с поездками.');
            } catch (AppException) {
                self::assertTrue($this->em->isOpen());
                $this->em->flush();
                self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
                self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
                self::assertSame(0, $this->addedLocationCount());
                self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]));
            }
        }
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        self::assertSame(1, $this->sheet($id)->getNumber());
    }

    public function test_creation_uses_server_initial_readings_instead_of_submitted_values(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $fuel = new Fuel(999, 9, new Refuelings(), 'АИ-95');
        $input = $this->createWaybillInput($period, fuel: $fuel, expectedOdometerStart: 999, expectedFuelStart: '999');
        $result = $this->commands->execute(new CreateWaybillCommand($this->vehicle->getId(), $input));

        $sheet = $this->sheet($result->id);
        self::assertSame(100, $sheet->odometerStart());
        self::assertSame('10', (string) $sheet->fuelStart());
        self::assertSame('10', (string) $sheet->fuel()->initial());
    }

    public function test_fill_route_returns_trips_without_saving_waybill(): void
    {
        $input = $this->createWaybillInput(
            $this->period('2026-10-01', '2026-10-10'),
            odometerEnd: 160,
            routePresent: true,
            expectedOdometerStart: 100,
            expectedFuelStart: '10',
        );

        $result = $this->queries->execute(new PreviewWaybillRouteQuery($this->vehicle->getId(), $input, null, []));

        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        $preview = $result->getBody();
        self::assertNotNull($preview);
        self::assertSame(60, array_sum(array_map(static fn ($trip): int => $trip->distance, $preview->trips)));
        foreach ($preview->trips as $trip) {
            self::assertSame(RouteLogOrigin::Automatic->value, $trip->origin);
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
    }

    public function test_creation_route_preview_returns_application_dto_without_writing(): void
    {
        $input = $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true);
        $query = new PreviewWaybillRouteQuery($this->vehicle->getId(), $input, null, []);

        $result = $this->queries->execute($query);

        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        self::assertNotNull($result->getBody());
        self::assertNotEmpty($result->getBody()->trips);
        foreach ($result->getBody()->trips as $trip) {
            self::assertNotSame('', $trip->id);
            foreach (get_object_vars($trip->location) as $value) {
                self::assertTrue(null === $value || is_scalar($value));
            }
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame(0, $this->addedLocationCount());

        $this->authenticateAs($this->other);
        $denied = $this->queries->execute($query);
        self::assertFalse($denied->isSuccess());
        self::assertNull($denied->getBody());
        self::assertSame(403, $denied->getError()->code);
    }

    public function test_route_preview_does_not_flush_unrelated_pending_location(): void
    {
        $pending = new CatalogLocation(Uuid::v7(), $this->profileFor($this->owner), self::address('Несохранённая'), new \DateTimeImmutable());
        $this->em->persist($pending);
        $input = $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true);

        $result = $this->queries->execute(new PreviewWaybillRouteQuery($this->vehicle->getId(), $input, null, []));

        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        self::assertTrue($this->em->getUnitOfWork()->isScheduledForInsert($pending));
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT id FROM waybills_location WHERE id = ?', [$pending->getId()]));

        $result = $this->queries->execute(new PreviewWaybillRouteQuery($this->vehicle->getId(), $input, 'include', [(string) Uuid::v7()]));
        self::assertFalse($result->isSuccess());
        self::assertTrue($result->selectionOutdated);
        self::assertTrue($this->em->getUnitOfWork()->isScheduledForInsert($pending));
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT id FROM waybills_location WHERE id = ?', [$pending->getId()]));
    }

    public function test_fill_route_accepts_foreign_full_address_through_query_bus(): void
    {
        $foreign = new CatalogLocation(Uuid::v7(), $this->profileFor($this->other), new Location('Россия', new Settlement('Чужая', SettlementType::City), 'Транспортная', '1', latitude: 55.7, longitude: 37.6), new \DateTimeImmutable());
        $this->em->persist($foreign);
        $this->em->flush();
        $address = $foreign->snapshot();
        $connection = $this->em->getConnection();
        $input = (new WaybillInputMapper())->map([
            'from' => '2026-10-01', 'to' => '2026-10-10', 'initialOdometer' => '100', 'initialFuel' => '10',
            'odometerEnd' => '160', 'fuelRemaining' => '', 'trips' => [[
                'date' => '2026-10-05', 'distance' => '10', 'locationId' => $foreign->getId(),
                'country' => $address->country, 'city' => $address->city->name, 'cityType' => $address->city->type->value,
                'street' => $address->street, 'house' => $address->house,
            ]],
        ]);

        $result = $this->queries->execute(new PreviewWaybillRouteQuery($this->vehicle->getId(), $input, null, []));

        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame(1, $this->addedLocationCount());
    }

    #[DataProvider('foreignTripAddresses')]
    public function test_creation_accepts_foreign_location_without_changing_catalog(bool $reference): void
    {
        $foreign = new CatalogLocation(Uuid::v7(), $this->profileFor($this->other), new Location('Россия', new Settlement('Чужая', SettlementType::City), 'Транспортная', '1', latitude: 55.7, longitude: 37.6), new \DateTimeImmutable());
        $this->em->persist($foreign);
        $this->em->flush();
        $address = $foreign->snapshot();
        $row = ['date' => '2026-10-05', 'distance' => '10', 'locationId' => $foreign->getId()];
        if ($reference) {
            $row['linked'] = '1';
        } else {
            $row += [
                'country' => $address->country, 'city' => $address->city->name, 'cityType' => $address->city->type->value,
                'street' => $address->street, 'house' => $address->house,
            ];
        }
        $input = (new WaybillInputMapper())->map([
            'from' => '2026-10-01', 'to' => '2026-10-10', 'initialOdometer' => '100', 'initialFuel' => '10',
            'odometerEnd' => '110', 'fuelRemaining' => '9', 'fuelType' => 'АИ-95', 'trips' => [$row],
        ]);

        $result = $this->commands->execute(new CreateWaybillCommand($this->vehicle->getId(), $input));

        self::assertNotSame('', $result->id);
        $connection = $this->em->getConnection();
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM waybills_route_log WHERE location->>'id' = ?", [$foreign->getId()]));
        self::assertSame('Транспортная', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$foreign->getId()]));
    }

    /** @return iterable<string, array{bool}> */
    public static function foreignTripAddresses(): iterable
    {
        yield 'ссылка' => [true];
        yield 'полный адрес' => [false];
    }

    public function test_location_search_returns_only_current_users_catalog(): void
    {
        // Короткие слова проверяют фильтрацию владельца без зависимости от pg_trgm; fuzzy-поиск проверяется отдельно.
        $own = new CatalogLocation(Uuid::v7(), $this->profileFor($this->owner), self::address('Наш дом сад'), new \DateTimeImmutable());
        $foreign = new CatalogLocation(Uuid::v7(), $this->profileFor($this->other), self::address('Наш дом сад', 'Другая'), new \DateTimeImmutable());
        $this->em->persist($own);
        $this->em->persist($foreign);
        $this->em->flush();

        $result = $this->queries->execute(new GetPagedLocationsQuery(new LocationFilter($this->other, 'Наш дом сад', Pager::fromPage(1, 10))));

        self::assertCount(1, $result->items);
        self::assertSame($own->getId(), $result->items[0]->getId());
    }

    public function test_form_locations_query_uses_waybill_access_and_returns_application_data(): void
    {
        $own = new CatalogLocation(Uuid::v7(), $this->profileFor($this->owner), self::address('Своя'), new \DateTimeImmutable());
        $foreign = new CatalogLocation(Uuid::v7(), $this->profileFor($this->other), self::address('Чужая'), new \DateTimeImmutable());
        $this->em->persist($own);
        $this->em->persist($foreign);
        $this->em->flush();
        $query = new GetWaybillFormLocationsQuery($this->vehicle->getId(), true, [$own->getId(), $foreign->getId()]);

        $result = $this->queries->execute($query);

        self::assertSame('Своя', $result->locations[$own->getId()]->city);
        self::assertSame('Чужая', $result->locations[$foreign->getId()]->city);
        self::assertTrue($result->permissions[$own->getId()]);
        self::assertFalse($result->permissions[$foreign->getId()]);
        self::assertNotSame('', $result->proofs[$foreign->getId()]);
        foreach ($result->locations as $location) {
            foreach (get_object_vars($location) as $value) {
                self::assertTrue(null === $value || is_scalar($value));
            }
        }

        $this->authenticateAs($this->other);
        $this->expectException(ForbiddenException::class);
        $this->queries->execute($query);
    }

    public function test_refueling_in_next_sheet_does_not_require_trip_in_current_or_previous_sheet(): void
    {
        $base = self::address('База');
        $target = self::address('Клиент');
        $date = new \DateTimeImmutable('2026-10-05');
        $period = $this->period('2026-10-01', '2026-10-05');
        $first = new RouteLog(Uuid::v7(), $this->vehicle, null, $date, new Destination($target, 10), RouteLogOrigin::Manual);
        $last = new RouteLog(Uuid::v7(), $this->vehicle, $first, $date, new Destination($base, 10), RouteLogOrigin::Manual);
        $approved = Waybill::create(Uuid::v7(), 1, $this->vehicle, $period, 120, $this->fuel(), new Route($this->vehicle, $first, $last));
        $approved->lock();
        $this->em->persist($first);
        $this->em->persist($last);
        $this->em->persist($approved);
        $this->em->flush();
        $fuel = new Fuel(10, 10, new Refuelings(null, new Refueling(new \DateTimeImmutable('2026-10-06'), new PositiveNumber(5))), 'АИ-95');
        $nextPeriod = $this->period('2026-10-06', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $nextPeriod, fuel: $this->fuel());

        $this->commands->execute(self::updateWaybillCommand($id, 1, $nextPeriod, null, $fuel, true));

        $sheet = $this->sheet($id);
        self::assertSame(5, $sheet->fuel()->refuelings()->total());
    }

    public function test_fill_route_selection_modes_and_used_directions(): void
    {
        $id = $this->seedSelectedDestination();
        $query = fn (string $mode, array $ids): PreviewWaybillRouteQuery => new PreviewWaybillRouteQuery(
            $this->vehicle->getId(),
            $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true, expectedOdometerStart: 100, expectedFuelStart: '10'),
            $mode, $ids,
        );

        $all = $this->queries->execute($query('all', []));
        self::assertTrue($all->isSuccess(), $all->getError()->message ?? '');
        self::assertSame([0], array_column($all->getBody()->usedDestinations, 'index'));

        $include = $this->queries->execute($query('include', [$id]));
        self::assertTrue($include->isSuccess(), $include->getError()->message ?? '');
        self::assertSame([0], array_column($include->getBody()->usedDestinations, 'index'));

        $exclude = $this->queries->execute($query('exclude', [$id]));
        self::assertFalse($exclude->isSuccess());
        self::assertStringContainsString('хотя бы одно направление', $exclude->getError()->message);

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
    }

    public function test_fill_route_selection_tracks_id_after_reordering(): void
    {
        $id = $this->seedSelectedDestination();
        $this->commands->execute(new AddDriverDestinationCommand(new Destination(self::address('Дальнее'), 40)));
        // Порядок направлений задаётся UUID записей, а не порядком массива снимков.
        $this->em->getConnection()->executeStatement(
            "UPDATE waybills_driver_destination SET id = CASE WHEN location_id = ? THEN 'ffffffff-ffff-4fff-8fff-ffffffffffff'::uuid ELSE '00000000-0000-4000-8000-000000000001'::uuid END WHERE location_id IN (SELECT id FROM waybills_location WHERE profile_id = ?)",
            [$id, $this->vehicle->driver()->getId()],
        );
        $this->em->clear();
        $locationsBefore = $this->addedLocationCount();

        $result = $this->queries->execute(new PreviewWaybillRouteQuery(
            $this->vehicle->getId(),
            $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true, expectedOdometerStart: 100, expectedFuelStart: '10'),
            'include', [$id],
        ));
        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        self::assertNotEmpty($result->getBody()->usedDestinations);
        foreach ($result->getBody()->usedDestinations as $used) {
            self::assertSame(1, $used['index']);
            self::assertSame($id, (string) $used['location']['id']);
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame($locationsBefore, $this->addedLocationCount());
    }

    public function test_fill_route_include_selection_uses_only_selected_direction(): void
    {
        $id = $this->seedSelectedDestination();
        $this->commands->execute(new AddDriverDestinationCommand(new Destination(self::address('Дальнее'), 40)));
        $this->em->clear();

        $vehicle = $this->vehicles->findOneById($this->vehicle->getId());
        self::assertNotNull($vehicle);
        $driver = $vehicle->driver();
        self::assertNotNull($driver);
        self::assertCount(2, $driver->getRouteSettings()->destinations());
        $result = $this->queries->execute(new PreviewWaybillRouteQuery(
            $this->vehicle->getId(),
            $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 130, routePresent: true, expectedOdometerStart: 100, expectedFuelStart: '10'),
            'include', [$id],
        ));

        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        foreach ($result->getBody()->usedDestinations as $used) {
            self::assertSame(0, $used['index']);
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
    }

    public function test_fill_route_rejects_unknown_selected_id(): void
    {
        $this->seedSelectedDestination();

        $result = $this->queries->execute(new PreviewWaybillRouteQuery(
            $this->vehicle->getId(),
            $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true, expectedOdometerStart: 100, expectedFuelStart: '10'),
            'include', [(string) Uuid::v7()],
        ));
        self::assertFalse($result->isSuccess());
        self::assertTrue($result->selectionOutdated);
        self::assertStringContainsString('Направление отсутствует или неоднозначно', $result->getError()->message);
    }

    public function test_fill_route_rejects_duplicate_selected_id(): void
    {
        $id = $this->seedSelectedDestination();
        $result = $this->queries->execute(new PreviewWaybillRouteQuery(
            $this->vehicle->getId(),
            $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true, expectedOdometerStart: 100, expectedFuelStart: '10'),
            'include', [$id, $id],
        ));
        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('повторный идентификатор', $result->getError()->message);
    }

    public function test_fill_route_rejects_ambiguous_id_in_profile(): void
    {
        $id = $this->seedSelectedDestination();
        // Проверяем защиту от неоднозначности в уже повреждённых данных, обходя инвариант домена.
        $this->em->getConnection()->executeStatement(
            'INSERT INTO waybills_driver_destination (id, location_id, distance) VALUES (?, ?, ?)',
            [(string) Uuid::v7(), $id, 30],
        );
        $this->em->clear();
        $result = $this->queries->execute(new PreviewWaybillRouteQuery(
            $this->vehicle->getId(),
            $this->createWaybillInput($this->period('2026-10-01', '2026-10-10'), odometerEnd: 160, routePresent: true, expectedOdometerStart: 100, expectedFuelStart: '10'),
            'include', [$id],
        ));
        self::assertFalse($result->isSuccess());
        self::assertTrue($result->selectionOutdated);
        self::assertStringContainsString('Направление отсутствует или неоднозначно', $result->getError()->message);
    }

    private function sheet(string $id): Waybill
    {
        $this->em->clear();
        $sheet = $this->queries->execute(new GetWaybillQuery($id));
        self::assertInstanceOf(Waybill::class, $sheet);

        return $sheet;
    }

    public function test_draft_trip_uses_the_actual_catalog_location_after_edit(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Первая', 'Старая улица', '1'), 10)),
        );
        $locationId = $this->sheet($id)->trips()[0]->destination->location->id;
        self::assertNotNull($locationId);

        $this->commands->execute(new UpdateLocationCommand($locationId, self::address('Первая', 'Новая улица', '7'), $this->locationProof($locationId)));

        $trip = $this->sheet($id)->trips()[0];
        self::assertSame('Новая улица', $trip->destination->location->street);
        self::assertSame('7', $trip->destination->location->house);
        self::assertSame(10, $trip->distanceInKilometers());
        self::assertTrue($trip->destination->location->id->equals($locationId));
    }

    public function test_approval_reports_false_from_finalization_without_claiming_it_was_approved(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $sheet = $this->sheet($id);
        $repository = $this->createMock(WaybillRepositoryInterface::class);
        $connection = $this->em->getConnection();
        $repository->method('findOneById')->willReturn($sheet);
        $repository->expects(self::once())->method('finalize')->with($sheet)->willReturn(false);
        $handler = new ApproveWaybillCommandHandler(
            $repository,
            $this->vehicles,
            static::getContainer()->get(\App\Waybills\Application\Service\AccessControl\WaybillAccessControl::class),
            static::getContainer()->get(\App\Waybills\Application\Service\WaybillDraftSaver::class),
            static::getContainer()->get(\App\Waybills\Application\Service\LocationCatalog::class),
        );

        $result = $connection->transactional(fn () => $handler(new ApproveWaybillCommand($id)));

        self::assertSame($id, $result->id);
        self::assertFalse($result->approved);
        self::assertFalse($sheet->isLocked());
    }

    public function test_approval_failure_rolls_back_saved_changes_when_finalization_fails(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], 41,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $sheet = $this->sheet($id);
        $command = new ApproveWaybillCommand($id, changes: $this->changeNumber($sheet, $period, 50));
        $connection = $this->em->getConnection();
        $before = $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]);
        $counter = $this->waybills->suggestedNumber($this->owner);
        $listener = new class($id) {
            public function __construct(private string $id)
            {
            }

            public function postFlush(PostFlushEventArgs $event): void
            {
                $locked = $event->getObjectManager()->getConnection()->fetchOne('SELECT locked FROM waybills_waybill WHERE id = ?', [$this->id]);
                if (true === $locked || 1 === $locked || '1' === $locked) {
                    throw new AppException('Тестовый отказ утверждения.');
                }
            }
        };
        $events = $this->em->getEventManager();
        $events->addEventListener(Events::postFlush, $listener);
        try {
            $error = $this->waybillWriteFailure($command);
        } finally {
            $events->removeEventListener(Events::postFlush, $listener);
        }

        self::assertSame('Тестовый отказ утверждения.', $error->getMessage());
        self::assertSame(422, $error->getCode());
        self::assertFalse($connection->isTransactionActive());
        self::assertSame($before, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame($counter, (int) $connection->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM waybills_fuel_operation WHERE type = 'reconciliation'"));
        self::assertFalse($this->em->contains($sheet));
        $manager = static::getContainer()->get(ManagerRegistry::class)->resetManager();
        $restored = $manager->find(Waybill::class, $id);
        self::assertInstanceOf(Waybill::class, $restored);
        self::assertFalse($restored->isLocked());
        self::assertSame(41, $restored->getNumber());
    }

    #[DataProvider('approvalInvocationModes')]
    public function test_approval_rejects_stale_sheet_version(string $mode): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $sheet = $this->sheet($id);
        $command = new ApproveWaybillCommand($id, changes: $this->changeNumber($sheet, $period, 50));
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE waybills_waybill SET version = version + 1 WHERE id = ?', [$id]);
        if ('direct' === $mode) {
            try {
                $this->em->getConnection()->transactional(fn () => (static::getContainer()->get(ApproveWaybillCommandHandler::class))($command));
                self::fail('Устаревшая версия листа должна блокировать утверждение.');
            } catch (AppException $exception) {
                self::assertStringContainsString('Путевой лист изменился', $exception->getMessage());
                self::assertSame(422, $exception->getCode());
            }
        } else {
            $error = $this->waybillWriteFailure($command);
            self::assertStringContainsString('Путевой лист изменился', $error->getMessage());
            self::assertSame(422, $error->getCode());
        }
        self::assertFalse((bool) $connection->fetchOne('SELECT locked FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(2, (int) $connection->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
    }

    #[DataProvider('approvalInvocationModes')]
    public function test_failed_finalization_rolls_back_draft_but_not_saved_location(string $mode): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $sheet = $this->sheet($id);
        $trip = $sheet->trips()[0];
        $original = $trip->destination->location;
        self::assertNotNull($original->id);
        $locationId = (string) $original->id;
        $input = new TripInput($trip->id, $trip->date, new Destination(Location::reference($original->id), 10));
        $changes = self::updateWaybillCommand($id, $this->waybills->versionOf($sheet), $period, 110, $this->fuel(), true, [], null, 50, $input);
        $command = new ApproveWaybillCommand($id, changes: $changes);
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Сохранённая', $locationId]);
        $beforeLocation = $connection->fetchAssociative('SELECT * FROM waybills_location WHERE id = ?', [$locationId]);
        $beforeWaybill = $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]);
        $beforeTrips = $connection->fetchAllAssociative('SELECT * FROM waybills_route_log WHERE draft_waybill_id = ? ORDER BY id', [$id]);
        $beforeRefuelings = $connection->fetchAllAssociative('SELECT * FROM waybills_fuel_operation WHERE draft_waybill_id = ? ORDER BY id', [$id]);
        $beforeVehicle = $connection->fetchAssociative('SELECT * FROM waybills_vehicle WHERE id = ?', [$this->vehicle->getId()]);
        $beforeCounter = $connection->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]);
        $point = $connection->quote($locationId);
        $owner = $connection->quote($this->owner);
        $connection->executeStatement(<<<SQL
            CREATE FUNCTION pg_temp.reject_finalization_after_draft() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.locked AND NOT OLD.locked THEN
                    IF OLD.version <> 2 OR OLD.number <> 50
                        OR NOT EXISTS (SELECT 1 FROM waybills_location WHERE id = $point AND street = 'Сохранённая')
                        OR NOT EXISTS (SELECT 1 FROM waybills_driver_profile WHERE owner_id = $owner AND next_waybill_number = 51) THEN
                        RAISE EXCEPTION 'TEST_DRAFT_NOT_SAVED';
                    END IF;
                    RAISE EXCEPTION 'TEST_FINALIZATION_FAILURE';
                END IF;
                RETURN NEW;
            END;
            \$\$
            SQL);
        $connection->executeStatement('CREATE TRIGGER reject_finalization BEFORE UPDATE ON pg_temp.waybills_waybill FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_finalization_after_draft()');

        try {
            if ('direct' === $mode) {
                $this->em->getConnection()->transactional(fn () => (static::getContainer()->get(ApproveWaybillCommandHandler::class))($command));
            } else {
                $this->commands->execute($command);
            }
            self::fail('Финализация должна завершиться ошибкой после сохранения черновика.');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('TEST_FINALIZATION_FAILURE', $exception->getMessage());
        }
        self::assertFalse($connection->isTransactionActive());
        self::assertSame($beforeLocation, $connection->fetchAssociative('SELECT * FROM waybills_location WHERE id = ?', [$locationId]));
        self::assertSame($beforeWaybill, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame($beforeTrips, $connection->fetchAllAssociative('SELECT * FROM waybills_route_log WHERE draft_waybill_id = ? ORDER BY id', [$id]));
        self::assertSame($beforeRefuelings, $connection->fetchAllAssociative('SELECT * FROM waybills_fuel_operation WHERE draft_waybill_id = ? ORDER BY id', [$id]));
        self::assertSame($beforeVehicle, $connection->fetchAssociative('SELECT * FROM waybills_vehicle WHERE id = ?', [$this->vehicle->getId()]));
        self::assertSame($beforeCounter, $connection->fetchOne('SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = ?', [$this->owner]));
        self::assertFalse($this->em->isOpen());
        $manager = static::getContainer()->get(ManagerRegistry::class)->resetManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertTrue($manager->isOpen());
        $restored = $manager->find(CatalogLocation::class, $locationId);
        self::assertInstanceOf(CatalogLocation::class, $restored);
        self::assertSame('Сохранённая', $restored->snapshot()->street);
        self::assertInstanceOf(Vehicle::class, $manager->find(Vehicle::class, $this->vehicle->getId()));
        $manager->flush();
        self::assertSame($beforeWaybill, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
    }

    /** @return iterable<string, array{string}> */
    public static function approvalInvocationModes(): iterable
    {
        yield 'прямой вызов' => ['direct'];
        yield 'command bus' => ['bus'];
    }

    public function test_approval_rejects_changes_for_another_waybill_and_approves_matching_ids_atomically(): void
    {
        $periodA = $this->period('2026-10-01', '2026-10-10');
        $periodB = $this->period('2026-10-11', '2026-10-20');
        $otherProfile = $this->profiles->findByFilter(new ProfileFilter($this->other, Pager::fromPage(1, 1)))->items[0] ?? null;
        self::assertInstanceOf(DriverProfile::class, $otherProfile);
        $vehicleB = new Vehicle(Uuid::v7(), 'Второй автомобиль', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $this->baseLocation($otherProfile), 100, BigDecimal::of(10));
        $vehicleB->enter($otherProfile);
        $this->vehicles->add($vehicleB);
        $this->authenticateAs($this->other);
        $idB = $this->createWaybill($vehicleB->getId(), $periodB, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-13'), new Destination(self::address('Клиент Б'), 10)),
        );
        $this->authenticateAs($this->owner, ['ROLE_ADMIN']);
        $idA = $this->createWaybill($this->vehicle->getId(), $periodA, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент А'), 10)),
        );
        $sheetB = $this->sheet($idB);

        $error = $this->waybillWriteFailure(new ApproveWaybillCommand($idA, changes: $this->changeNumber($sheetB, $periodB, 99)));
        self::assertStringContainsString('другого', $error->getMessage());
        self::assertSame(422, $error->getCode());

        self::assertFalse($this->sheet($idA)->isLocked());
        self::assertFalse($this->sheet($idB)->isLocked());
        self::assertSame(1, $this->sheet($idA)->getNumber());
        self::assertSame(1, $this->sheet($idB)->getNumber());
        self::assertCount(1, $this->sheet($idB)->trips());

        $changesA = $this->changeNumber($this->sheet($idA), $periodA, 50);
        $result = $this->commands->execute(new ApproveWaybillCommand($idA, changes: $changesA));
        self::assertTrue($result->approved);
        self::assertSame($idA, $result->id);

        $approved = $this->sheet($idA);
        self::assertTrue($approved->isLocked());
        self::assertSame(50, $approved->getNumber());
        self::assertCount(1, $approved->trips());
        self::assertSame(1, $this->sheet($idB)->getNumber());
        self::assertFalse($this->sheet($idB)->isLocked());
    }

    private function changeNumber(Waybill $sheet, WaybillPeriod $period, int $number): UpdateWaybillCommand
    {
        $trips = array_map(
            static fn (RouteLog $trip): TripInput => new TripInput($trip->id, $trip->date, $trip->destination, $trip->origin),
            $sheet->trips(),
        );

        return self::updateWaybillCommand(
            $sheet->getId(),
            $this->waybills->versionOf($sheet),
            $period,
            $sheet->odometerEndOrNull(),
            $this->fuel(),
            $sheet->hasRoute(),
            [],
            null,
            $number,
            ...$trips,
        );
    }

    public function test_approved_empty_sheet_keeps_departure_after_location_changes(): void
    {
        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), 100, $this->fuel(), true, 100, '10');
        $this->commands->execute(new ApproveWaybillCommand($id, 1));
        $approved = $this->sheet($id);
        $locationId = $approved->vehicle()->currentLocation()->id;
        self::assertNotNull($locationId);
        self::assertSame('База', $approved->approvedDeparture()?->city?->name);

        $this->commands->execute(new UpdateLocationCommand($locationId, self::address('Обновлённая база'), $this->locationProof($locationId)));

        $approved = $this->sheet($id);
        self::assertSame('Обновлённая база', $approved->vehicle()->currentLocation()->city?->name);
        self::assertSame('База', $approved->approvedDeparture()?->city?->name);
    }

    public function test_approval_resolves_legacy_last_trip_without_catalog_id(): void
    {
        $id = $this->createWaybill($this->vehicle->getId(), $this->period('2026-10-01', '2026-10-10'), 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $connection = $this->em->getConnection();
        $oldId = $connection->fetchOne("SELECT location->>'id' FROM waybills_route_log WHERE draft_waybill_id = ?", [$id]);
        $connection->executeStatement("UPDATE waybills_route_log SET location = location - 'id' WHERE draft_waybill_id = ?", [$id]);
        $connection->executeStatement('DELETE FROM waybills_location WHERE id = ?', [$oldId]);
        $this->em->clear();

        $this->commands->execute(new ApproveWaybillCommand($id, 1));

        $approved = $this->sheet($id);
        $trip = $approved->trips()[0];
        self::assertTrue($approved->isLocked());
        self::assertNotNull($trip->destination->location->id);
        self::assertNotSame($oldId, (string) $trip->destination->location->id);
        self::assertTrue($trip->destination->location->id->equals($approved->vehicle()->currentLocation()->id));
        self::assertSame('Клиент', $approved->vehicle()->currentLocation()->city?->name);
    }

    public function test_approval_of_next_sheet_uses_the_actual_departure_and_keeps_the_previous_sheet(): void
    {
        $firstPeriod = $this->period('2026-10-01', '2026-10-10');
        $firstId = $this->createWaybill($this->vehicle->getId(), $firstPeriod, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка', 'Старая улица', '1'), 10)),
        );
        $this->commands->execute(new ApproveWaybillCommand($firstId, 1));
        $firstApproved = $this->sheet($firstId);
        self::assertSame('База', $firstApproved->departureOf($firstApproved->trips()[0])->city?->name);
        self::assertSame('Точка', $firstApproved->vehicle()->currentLocation()->city?->name);
        $previous = $this->waybills->findPredecessor($firstApproved->vehicle());
        self::assertNotNull($previous);
        self::assertSame('База', $previous->departure()->city?->name);
        self::assertSame('Точка', $previous->destination->location->city?->name);
        $departureId = $firstApproved->trips()[0]->destination->location->id;
        self::assertNotNull($departureId);

        $secondPeriod = $this->period('2026-10-11', '2026-10-20');
        $secondId = $this->createWaybill($this->vehicle->getId(), $secondPeriod, 120, new Fuel(5, 4, new Refuelings(), 'АИ-95'), true, 110, '5', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-12'), new Destination(self::address('Другая точка', 'Улица', '2'), 10)),
        );
        $this->commands->execute(new UpdateLocationCommand($departureId, self::address('Точка', 'Новая улица', '9'), $this->locationProof($departureId)));

        $draft = $this->sheet($secondId);
        self::assertSame('Новая улица', $draft->trips()[0]->departure()->street);
        self::assertSame('Новая улица', $draft->vehicle()->currentLocation()->street);

        $this->commands->execute(new ApproveWaybillCommand($secondId));

        $approved = $this->sheet($secondId);
        self::assertTrue($approved->isLocked());
        self::assertSame('Новая улица', $approved->approvedDeparture()->street);
        self::assertSame('Новая улица', $approved->departureOf($approved->trips()[0])->street);
        // RouteLog::departure() обращается к историческому предшественнику;
        // отправление конкретного листа предоставляет Waybill::departureOf().
        self::assertSame('Старая улица', $approved->trips()[0]->departure()->street);
        self::assertSame('Старая улица', $this->sheet($firstId)->trips()[0]->destination->location->street);
    }

    #[DataProvider('approvalPaths')]
    public function test_approval_freezes_current_repeated_locations_without_receipt(bool $withChanges, float $latitude, float $longitude): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $date = new \DateTimeImmutable('2026-10-03');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 130, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, $date, new Destination(self::address('Первая', 'Старая', '1'), 10)),
            new TripInput(null, $date, new Destination(self::address('Вторая', 'Улица', '2'), 10)),
            new TripInput(null, $date, new Destination(self::address('Первая', 'Старая', '1'), 10)),
        );
        $draft = $this->sheet($id);
        $locationId = (string) $draft->trips()[0]->destination->location->id;
        self::assertSame($locationId, (string) $draft->trips()[2]->destination->location->id);
        $this->em->find(CatalogLocation::class, $locationId);
        $changes = $withChanges ? $this->changeNumber($draft, $period, 50) : null;
        $this->em->getConnection()->executeStatement('UPDATE waybills_location SET street = ?, latitude = ?, longitude = ? WHERE id = ?', ['Актуальная', $latitude, $longitude, $locationId]);

        if ($withChanges) {
            $this->commands->execute(new ApproveWaybillCommand($id, changes: $changes));
        } else {
            $this->commands->execute(new ApproveWaybillCommand($id, $this->waybills->versionOf($draft)));
        }
        $approved = $this->sheet($id);
        self::assertTrue($approved->isLocked());
        self::assertSame('Актуальная', $approved->trips()[0]->destination->location->street);
        self::assertSame('Актуальная', $approved->trips()[2]->destination->location->street);
        self::assertSame($latitude, $approved->trips()[0]->destination->location->latitude);
        self::assertSame($longitude, $approved->trips()[0]->destination->location->longitude);
        self::assertSame($latitude, $approved->trips()[2]->destination->location->latitude);
        self::assertSame($longitude, $approved->trips()[2]->destination->location->longitude);
        self::assertSame($withChanges ? 3 : 2, $this->waybills->versionOf($approved));
        $this->em->getConnection()->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Поздняя', $locationId]);
        $again = $this->sheet($id);
        self::assertSame('Актуальная', $again->trips()[0]->destination->location->street);
        self::assertSame('Актуальная', $again->trips()[2]->destination->location->street);
    }

    /** @return iterable<string, array{bool, float, float}> */
    public static function approvalPaths(): iterable
    {
        yield 'lock, ненулевые координаты' => [false, 55.12345, 37.54321];
        yield 'lock, нулевые координаты' => [false, 0.0, 0.0];
        yield 'форма, ненулевые координаты' => [true, 55.12345, 37.54321];
        yield 'форма, нулевые координаты' => [true, 0.0, 0.0];
    }

    #[DataProvider('pendingLocationWriteCommands')]
    public function test_waybill_write_preserves_pending_location_before_starting(bool $updating): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, fuel: $this->fuel());
        $pending = new CatalogLocation(Uuid::v7(), $this->profileFor($this->owner), self::address('Несохранённая'), new \DateTimeImmutable());
        $this->em->persist($pending);
        $command = $updating
            ? self::updateWaybillCommand($id, 1, $period, null, $this->fuel(), false)
            : new CreateWaybillCommand($this->vehicle->getId(), $this->createWaybillInput($period));

        try {
            $this->commands->execute($command);
            self::fail('Несохранённая точка должна блокировать запись путевого листа.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('несохранёнными изменениями точек', $exception->getMessage());
        }
        self::assertTrue($this->em->getUnitOfWork()->isScheduledForInsert($pending));
        self::assertFalse($this->em->getConnection()->isTransactionActive());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
    }

    /** @return iterable<string, array{bool}> */
    public static function pendingLocationWriteCommands(): iterable
    {
        yield 'создание' => [false];
        yield 'обновление' => [true];
    }

    #[DataProvider('pendingLocationCases')]
    public function test_approval_rejects_pending_locations_without_discarding_them(bool $withChanges, string $state): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $draft = $this->sheet($id);
        $changes = $withChanges ? $this->changeNumber($draft, $period, 50) : null;
        $linkedId = (string) $draft->trips()[0]->destination->location->id;
        if ('linked' === $state) {
            $pending = $this->em->find(CatalogLocation::class, $linkedId);
        } else {
            $pending = new CatalogLocation(Uuid::v7(), $this->profileFor($this->owner), self::address('Посторонняя'), new \DateTimeImmutable());
            $this->em->persist($pending);
            if ('insert' !== $state) {
                $this->em->flush();
            }
        }
        if ('delete' === $state) {
            $this->em->remove($pending);
        } elseif ('insert' !== $state) {
            $pending->change(self::address('Изменённая'), new \DateTimeImmutable());
        }
        $connection = $this->em->getConnection();
        $before = $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]);
        try {
            if ($withChanges) {
                $this->commands->execute(new ApproveWaybillCommand($id, changes: $changes));
            } else {
                $this->commands->execute(new ApproveWaybillCommand($id, 1));
            }
            self::fail('Несохранённая точка должна блокировать утверждение.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('несохранёнными изменениями точек', $exception->getMessage());
        }
        self::assertTrue($this->em->isOpen());
        self::assertSame($before, $connection->fetchAssociative('SELECT * FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertFalse($connection->isTransactionActive());
        $uow = $this->em->getUnitOfWork();
        if ('insert' === $state) {
            self::assertTrue($uow->isScheduledForInsert($pending));
            self::assertFalse($connection->fetchOne('SELECT id FROM waybills_location WHERE id = ?', [$pending->getId()]));
        } elseif ('delete' === $state) {
            self::assertTrue($uow->isScheduledForDelete($pending));
            self::assertSame($pending->getId(), $connection->fetchOne('SELECT id FROM waybills_location WHERE id = ?', [$pending->getId()]));
        } else {
            self::assertTrue($this->em->contains($pending));
            self::assertSame('Изменённая', $pending->snapshot()->city->name);
            self::assertNotSame('Изменённая', $connection->fetchOne('SELECT city FROM waybills_location WHERE id = ?', [$pending->getId()]));
        }
        if ('linked' === $state) {
            $this->em->flush();
            if ($withChanges) {
                $this->commands->execute(new ApproveWaybillCommand($id, changes: $changes));
            } else {
                $this->commands->execute(new ApproveWaybillCommand($id, 1));
            }
            self::assertSame('Изменённая', $this->sheet($id)->trips()[0]->destination->location->city->name);
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function pendingLocationCases(): iterable
    {
        foreach ([false, true] as $withChanges) {
            foreach (['linked', 'unrelated', 'insert', 'delete'] as $state) {
                yield ($withChanges ? 'форма' : 'lock').', '.$state => [$withChanges, $state];
            }
        }
    }

    public function test_finalization_detaches_managed_trips_before_reloading_the_waybill(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент', 'Старая'), 10)),
        );
        $draft = $this->sheet($id);
        $trip = $draft->trips()[0];
        $managedTrip = $this->em->find(RouteLog::class, $trip->id);
        self::assertSame('Старая', $managedTrip->destination->location->street);
        $this->em->getConnection()->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Актуальная', (string) $trip->destination->location->id]);
        $this->commands->execute(new ApproveWaybillCommand($id, 1));
        self::assertFalse($this->em->contains($managedTrip));
        $this->em->detach($draft);
        $reloaded = $this->waybills->findOneById($id);
        self::assertTrue($reloaded->isLocked());
        self::assertSame('Актуальная', $reloaded->trips()[0]->destination->location->street);
    }

    public function test_direct_finalization_preserves_location_changed_inside_outer_transaction(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Клиент'), 10)),
        );
        $draft = $this->sheet($id);
        $pending = $this->em->find(CatalogLocation::class, $draft->trips()[0]->destination->location->id);
        try {
            $this->em->getConnection()->transactional(function () use ($pending, $draft): void {
                $pending->change(self::address('Несохранённая'), new \DateTimeImmutable());
                $this->waybills->finalize($draft);
            });
            self::fail('Несохранённая точка должна блокировать утверждение.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('несохранёнными изменениями точек', $exception->getMessage());
        }
        self::assertTrue($this->em->contains($pending));
        self::assertSame('Несохранённая', $pending->snapshot()->city->name);
        self::assertSame('Клиент', $this->em->getConnection()->fetchOne('SELECT city FROM waybills_location WHERE id = ?', [$pending->getId()]));
        self::assertFalse($this->em->getConnection()->isTransactionActive());
        self::assertFalse($draft->isLocked());
    }

    public function test_draft_keeps_linked_points_after_driver_change(): void
    {
        $period = $this->period('2026-10-01', '2026-10-10');
        $id = $this->createWaybill($this->vehicle->getId(), $period, 110, $this->fuel(), true, 100, '10', null, [], null,
            new TripInput(null, new \DateTimeImmutable('2026-10-03'), new Destination(self::address('Точка', 'Улица', '1'), 10)),
        );
        $draft = $this->sheet($id);
        $trip = $draft->trips()[0];
        $locationId = $trip->destination->location->id;
        self::assertNotNull($locationId);

        $profiles = $this->profiles->findByFilter(new ProfileFilter($this->other, Pager::fromPage(1, 1)));
        $otherDriver = $profiles->items[0];
        $vehicle = $this->vehicles->findOneById($this->vehicle->getId());
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $vehicle->leave($vehicle->driver());
        $vehicle->enter($otherDriver);
        $this->vehicles->add($vehicle);
        $this->em->clear();
        $this->authenticateAs($this->other);

        $loaded = $this->queries->execute(new GetWaybillQuery($id));
        self::assertTrue($loaded->trips()[0]->destination->location->id->equals($locationId));

        $this->commands->execute(self::updateWaybillCommand(
            $id, $this->waybills->versionOf($loaded), $period, 110, $this->fuel(), true, [], null, null,
            new TripInput($trip->id, $trip->date, new Destination(Location::reference($locationId), 10)),
        ));

        $saved = $this->sheet($id);
        self::assertTrue($saved->trips()[0]->destination->location->id->equals($locationId));
        self::assertSame('Улица', $saved->trips()[0]->destination->location->street);
    }

    public function test_route_settings_use_the_actual_location_and_keep_the_distance(): void
    {
        $this->commands->execute(new AddDriverDestinationCommand(new Destination(self::address('Новая', 'Улица', '3'), 25)));
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        self::assertNotNull($profile->routeSettings);
        $destination = $profile->routeSettings->destinations()[1];
        $locationId = $destination->location->id;
        self::assertNotNull($locationId);

        $this->commands->execute(new UpdateLocationCommand($locationId, self::address('Новая', 'Исправленная', '4'), $this->locationProof($locationId)));

        $updated = $this->queries->execute(new GetOwnDriverProfileQuery());
        self::assertNotNull($updated->routeSettings);
        $updatedDestination = $updated->routeSettings->destinations()[1];
        self::assertSame('Исправленная', $updatedDestination->location->street);
        self::assertSame(25, $updatedDestination->distance);
    }

    public function test_foreign_catalog_location_cannot_be_edited(): void
    {
        $this->authenticateAs($this->other);
        $foreignId = $this->commands->execute(new CreateLocationCommand(
            self::address('Чужая', 'Улица', '5'),
        ));
        $this->authenticateAs($this->owner);
        try {
            $this->commands->execute(new UpdateLocationCommand($foreignId->location->id, self::address('Чужая', 'Другая', '6'), $this->locationProof($foreignId->location->id)));
            self::fail('Чужую точку справочника нельзя редактировать.');
        } catch (ForbiddenException) {
        }
    }

    private function seedSelectedDestination(): string
    {
        $profile = $this->vehicle->driver();
        self::assertInstanceOf(DriverProfile::class, $profile);
        $id = $profile->getDestinations()[0]->location->id;
        self::assertNotNull($id);
        $this->em->clear();

        return (string) $id;
    }

    private function locationProof(Uuid $id): string
    {
        return $this->locationSigner->sign(
            LocationSnapshotSigner::SELECTION_CONTEXT.$this->actor,
            $this->locations->actualize(Location::reference($id)),
        );
    }

    private static function address(string $city, string $street = 'Транспортная', string $house = '1', ?string $enterprise = null, ?Uuid $id = null): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), $street, $house, $enterprise, id: $id);
    }

    private function profile(string $owner, string $destination): DriverProfile
    {
        $profile = new DriverProfile(Uuid::v7(), $owner, new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $base = new CatalogLocation(Uuid::v7(), $profile, self::address('База'), new \DateTimeImmutable());
        $point = new CatalogLocation(Uuid::v7(), $profile, self::address($destination), new \DateTimeImmutable());
        $profile->changeBase($base);
        $profile->addDestination($point, new PositiveNumber(15));
        $this->em->persist($base);
        $this->em->persist($point);
        $this->profiles->add($profile);

        return $profile;
    }

    private function profileFor(string $owner): DriverProfile
    {
        $profile = $this->profiles->findByFilter(new ProfileFilter($owner, Pager::fromPage(1, 1)))->items[0] ?? null;
        self::assertInstanceOf(DriverProfile::class, $profile);

        return $profile;
    }

    private function baseLocation(DriverProfile $profile): CatalogLocation
    {
        $base = $this->em->find(CatalogLocation::class, (string) $profile->getBase()->id);
        self::assertInstanceOf(CatalogLocation::class, $base);

        return $base;
    }

    private function addedLocationCount(): int
    {
        $placeholders = implode(', ', array_fill(0, count($this->fixtureLocationIds), '?'));
        $connection = $this->em->getConnection();
        self::assertSame($this->fixtureLocationIds, $connection->fetchFirstColumn('SELECT id FROM waybills_location WHERE id IN ('.$placeholders.') ORDER BY id', $this->fixtureLocationIds));

        return (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_location WHERE id NOT IN ('.$placeholders.')', $this->fixtureLocationIds);
    }

    private function fuel(): Fuel
    {
        return new Fuel(10, 5, new Refuelings(), 'АИ-95');
    }

    private function period(string $from, string $to): WaybillPeriod
    {
        return WaybillPeriod::fromDates(new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    /** @param class-string<AbstractMigration> $migrationClass */
    private function applyTemporaryMigration(string $migrationClass): void
    {
        $connection = $this->em->getConnection();
        $migration = new $migrationClass($connection, new NullLogger());
        $migration->up(new Schema());
        $connection->beginTransaction();
        try {
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $sql);
                $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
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
