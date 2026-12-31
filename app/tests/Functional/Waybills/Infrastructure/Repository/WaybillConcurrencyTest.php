<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Repository;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Domain\Security\AuthUserInterface;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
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
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillTripInput;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\Service\RefuelingOperationBuilder;
use App\Waybills\Application\Service\WaybillDraftSaver;
use App\Waybills\Application\Service\WaybillRouteBuilder;
use App\Waybills\Application\Service\WaybillValuesBuilder;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommandHandler;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommandHandler;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommand;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommandHandler;
use App\Waybills\Application\UseCase\Command\UpdateDriverDestination\UpdateDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverDestination\UpdateDriverDestinationCommandHandler;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommandHandler;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommandHandler;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommandHandler;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelOperation;
use App\Waybills\Domain\Aggregate\Vehicle\FuelOperationType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\RefuelingOperations;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use App\Waybills\Infrastructure\Repository\DriverProfileRepository;
use App\Waybills\Infrastructure\Repository\LocationRepository;
use App\Waybills\Infrastructure\Repository\VehicleRepository;
use App\Waybills\Infrastructure\Repository\WaybillRepository;
use App\Waybills\Infrastructure\Security\HmacLocationSnapshotSigner;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\AbstractManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Uid\Uuid;

/** Две сессии в отдельной схеме тестовой БД; к рабочей БД не подключается. */
final class WaybillConcurrencyTest extends KernelTestCase
{
    use CreateWaybillFixtureTrait;

    private Connection $first;
    private Connection $second;
    private EntityManager $firstManager;
    private EntityManager $secondManager;
    private string $schema;
    private bool $ownsSchema = false;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        self::bootKernel();
        $params = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->getParams();
        self::assertSame('test_db', $params['host'] ?? null);
        self::assertSame('app_test', $params['dbname'] ?? null);
        $this->first = DriverManager::getConnection($params);
        $this->second = DriverManager::getConnection($params);
        self::assertSame('app_test', $this->first->fetchOne('SELECT current_database()'));
        $this->schema = 'wb_test_'.str_replace('-', '', (string) Uuid::v4());
        $this->first->executeStatement('CREATE SCHEMA '.$this->schema);
        $this->ownsSchema = true;
        $this->first->executeStatement('SET search_path TO '.$this->schema);
        $this->second->executeStatement('SET search_path TO '.$this->schema);
        $this->second->executeStatement("SET lock_timeout = '100ms'");
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261121000005::class, Version20261121000006::class, Version20261121000007::class, Version20261121000008::class, Version20261121000009::class, Version20261121000010::class, Version20261122000000::class, Version20261122000001::class, Version20261130000000::class, Version20261208000000::class, Version20261210000000::class, Version20261212000000::class] as $migrationClass) {
            $this->applyMigration($migrationClass);
        }
        $this->applyMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261224000000::class);
        $this->applyMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261230000000::class);
        $this->applyMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261231000000::class);
        $config = static::getContainer()->get(EntityManagerInterface::class)->getConfiguration();
        $this->firstManager = new EntityManager($this->first, $config);
        $this->secondManager = new EntityManager($this->second, $config);
        $base = new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1');
        $driver = new DriverProfile(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        (new DriverProfileRepository(self::registryFor($this->firstManager, $this->first)))->add($driver);
        $baseLocation = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $this->firstManager->persist($baseLocation);
        $this->firstManager->flush();
        $driver->changeBase($baseLocation);
        $this->vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $baseLocation, 100, BigDecimal::of(30));
        $this->vehicle->enter($driver);
        $this->firstManager->persist($this->vehicle);
        $this->firstManager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->firstManager)) {
            $this->firstManager->close();
        }
        if (isset($this->secondManager)) {
            $this->secondManager->close();
        }
        if (isset($this->second)) {
            if ($this->second->isTransactionActive()) {
                $this->second->rollBack();
            }
            $this->second->close();
        }
        if (isset($this->first)) {
            if ($this->first->isTransactionActive()) {
                $this->first->rollBack();
            }
            if ($this->ownsSchema) {
                $this->first->executeStatement('DROP SCHEMA '.$this->schema.' CASCADE');
            }
            $this->first->close();
        }
        parent::tearDown();
    }

    #[DataProvider('counterLockOperations')]
    public function test_waybill_waits_for_profile_before_locking_locations(string $operation): void
    {
        $location = new CatalogLocation(Uuid::v7(), $this->vehicle->driver(), self::address('Точка'), new \DateTimeImmutable());
        $this->firstManager->persist($location);
        $this->firstManager->flush();
        $draftId = null;
        if ('update-with-point' === $operation) {
            $draft = $this->draft($this->vehicle, 1);
            $this->first->transactional(fn () => (new WaybillRepository($this->firstManager, $this->first))->add($draft));
            $draftId = $draft->getId();
        }
        $this->first->beginTransaction();
        $worker = null;
        try {
            $this->first->fetchOne('SELECT id FROM waybills_driver_profile WHERE owner_id = ? FOR UPDATE', ['owner']);
            $worker = $this->startWorker([
                'operation' => $operation, 'vehicle' => $this->vehicle->getId(), 'waybill' => $draftId,
                'location' => (string) $location->getId(),
            ]);
            $this->assertWorkerIsBlocked($worker['pid']);
            self::assertSame((string) $location->getId(), $this->first->fetchOne('SELECT id FROM waybills_location WHERE id = ? FOR UPDATE NOWAIT', [(string) $location->getId()]));
            $this->first->commit();
            self::assertSame('success', $this->finishWorker($worker)['outcome']);
        } finally {
            if ($this->first->isTransactionActive()) {
                $this->first->rollBack();
            }
            $this->stopWorker($worker);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function counterLockOperations(): iterable
    {
        yield 'ручной номер при создании' => ['create-with-point'];
        yield 'изменение номера' => ['update-with-point'];
    }

    #[DataProvider('transactionEndModes')]
    public function test_waiting_automatic_creation_continues_after_commit_or_rollback(bool $commitFirst): void
    {
        [, $repository, $create] = self::handlersFor($this->firstManager, $this->first, 'owner');
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $command = self::createCommand($this->vehicle->getId(), $period);
        $firstId = null;
        $worker = null;
        try {
            try {
                $this->transaction($this->first, $this->firstManager, $repository, function () use ($create, $command, $commitFirst, &$firstId, &$worker): void {
                    $firstId = self::createdId($create($command));
                    $worker = $this->startWorker(['operation' => 'create', 'vehicle' => $this->vehicle->getId()]);
                    $this->assertWorkerIsBlocked($worker['pid']);
                    if (!$commitFirst) {
                        throw new \RuntimeException('Откат первой попытки создания.');
                    }
                });
            } catch (\RuntimeException $exception) {
                if ($commitFirst || 'Откат первой попытки создания.' !== $exception->getMessage()) {
                    throw $exception;
                }
            }
            self::assertIsString($firstId);
            $result = $this->finishWorker($worker);
            self::assertTrue($result['managerOpen']);
            self::assertTrue($result['flushed']);
            self::assertFalse($result['isManager']);
            if ($commitFirst) {
                self::assertSame('error', $result['outcome']);
                self::assertSame(AppException::class, $result['exception']);
                self::assertStringContainsString('черновик', $result['message']);
                $savedId = $firstId;
            } else {
                self::assertSame('success', $result['outcome']);
                self::assertIsString($result['value']);
                self::assertNotSame($firstId, $result['value']);
                self::assertTrue($this->firstManager->isOpen());
                self::assertFalse($this->firstManager->contains($this->vehicle));
                $this->firstManager->flush();
                self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$firstId]));
                $savedId = $result['value'];
            }
            self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
            self::assertSame($savedId, $this->first->fetchOne('SELECT id FROM waybills_waybill'));
            self::assertSame(1, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill'));
            self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill'));
            self::assertSame(2, $repository->suggestedNumber('owner'));
        } finally {
            $this->stopWorker($worker);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function transactionEndModes(): iterable
    {
        yield 'first transaction commits' => [true];
        yield 'first transaction rolls back' => [false];
    }

    public function test_second_creation_waits_for_vehicle_then_refuses_a_second_draft(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $secondVehicle = $this->secondManager->find(Vehicle::class, $this->vehicle->getId());
        self::assertInstanceOf(Vehicle::class, $secondVehicle);
        $firstDraft = $this->draft($this->vehicle, 1);
        $secondDraft = $this->draft($secondVehicle, 2);

        $this->first->beginTransaction();
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($firstDraft));
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($secondDraft));
            self::fail('Второе соединение должно ждать блокировку автомобиля.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($secondDraft));
            self::fail('Второй черновик автомобиля должен быть отклонён.');
        } catch (AppException $exception) {
            self::assertStringContainsString('черновик', $exception->getMessage());
        }
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame($firstDraft->getId(), $this->first->fetchOne('SELECT id FROM waybills_waybill'));
        self::assertSame(2, $firstRepo->suggestedNumber('owner'));
    }

    public function test_second_automatic_creation_does_not_consume_a_number_after_waiting_for_the_vehicle(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 1);
        [, $repository, $create] = $this->handlers();
        $command = self::createCommand($this->vehicle->getId(), $draft->period());
        $this->first->beginTransaction();
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        try {
            $this->transaction($this->second, $this->secondManager, $repository, fn () => $create($command));
            self::fail('Создание должно ждать блокировку автомобиля.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        try {
            $this->transaction($this->second, $this->secondManager, $repository, fn () => $create($command));
            self::fail('Второй черновик должен быть отклонён.');
        } catch (AppException $exception) {
            self::assertStringContainsString('черновик', $exception->getMessage());
        }
        $this->secondManager->flush();
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame(2, $firstRepo->suggestedNumber('owner'));
    }

    public function test_driver_exit_blocks_a_waiting_save_after_the_lock_is_released(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 1);
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $stale = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $stale);
        $trip = new RouteLog(Uuid::v7(), $stale->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Назначение'), 1), RouteLogOrigin::Manual);
        $stale->setTrips($trip);

        $this->first->beginTransaction();
        $this->first->executeStatement('UPDATE waybills_vehicle SET driver_id = NULL WHERE id = ?', [$this->vehicle->getId()]);
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($stale));
            self::fail('Сохранение должно ждать смену водителя.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($stale));
            self::fail('Без водителя сохранить лист нельзя.');
        } catch (AppException $exception) {
            self::assertStringContainsString('без водителя', $exception->getMessage());
        }
        self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
    }

    public function test_number_allocation_waits_and_rolls_back(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $this->first->beginTransaction();
        self::assertSame(1, $firstRepo->nextNumber('owner'));
        $this->second->beginTransaction();
        try {
            $secondRepo->nextNumber('owner');
            self::fail('Второе выделение номера должно ждать первую транзакцию.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->second->rollBack();
        $this->first->rollBack();
        $this->second->beginTransaction();
        self::assertSame(1, $secondRepo->nextNumber('owner'));
        $this->second->commit();
        self::assertSame(2, (int) $this->first->fetchOne("SELECT next_waybill_number FROM waybills_driver_profile WHERE owner_id = 'owner'"));
    }

    public function test_stale_number_change_does_not_reset_driver_sequence(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 10);
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $stale = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $stale);
        $draft->changeNumber(20);
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $stale->changeNumber(30);

        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($stale));
            self::fail('Устаревшее изменение номера должно быть отклонено.');
        } catch (AppException $exception) {
            self::assertStringContainsString('изменился', $exception->getMessage());
        }

        self::assertFalse($this->secondManager->contains($stale));
        $this->secondManager->flush();
        self::assertSame(20, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(21, $firstRepo->suggestedNumber('owner'));
        $restored = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $restored);
        self::assertSame(20, $restored->getNumber());
        self::assertSame(2, $secondRepo->versionOf($restored));
    }

    #[DataProvider('waitingActors')]
    public function test_waiting_stale_edit_is_rejected_for_driver_and_administrator(bool $admin): void
    {
        $adminProfile = $this->profileWithBase('admin', new DriverDetails(FullName::of('Администратор', 'Другой'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->firstManager->persist($adminProfile);
        $this->firstManager->flush();
        $repository = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 41);
        $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
        $worker = null;
        try {
            $this->transaction($this->first, $this->firstManager, $repository, function () use ($repository, $draft, $admin, &$worker): void {
                $draft->changeNumber(20);
                $repository->add($draft);
                $worker = $this->startWorker([
                    'operation' => 'update', 'waybill' => $draft->getId(),
                    'actor' => $admin ? 'admin' : 'owner', 'admin' => $admin,
                ]);
                $this->assertWorkerIsBlocked($worker['pid']);
            });
            $result = $this->finishWorker($worker);
            self::assertSame('error', $result['outcome']);
            self::assertSame(AppException::class, $result['exception']);
            self::assertStringContainsString('изменился', $result['message']);
            self::assertSame($admin, $result['isManager']);
            self::assertTrue($result['managerOpen']);
            self::assertTrue($result['flushed']);
            self::assertSame(20, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            self::assertSame(2, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            self::assertSame(21, $repository->suggestedNumber('owner'));
            self::assertSame(1, $repository->suggestedNumber('admin'));
        } finally {
            $this->stopWorker($worker);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function waitingActors(): iterable
    {
        yield 'current driver' => [false];
        yield 'other administrator' => [true];
    }

    public function test_original_number_is_checked_even_if_the_version_did_not_change(): void
    {
        $repository = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 41);
        $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
        $this->first->executeStatement('UPDATE waybills_waybill SET number = 22 WHERE id = ?', [$draft->getId()]);
        $draft->changeNumber(7);

        try {
            $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
            self::fail('Изменение исходного номера нельзя скрыть неизменной версией.');
        } catch (AppException $exception) {
            self::assertStringContainsString('изменился', $exception->getMessage());
        }
        $this->firstManager->flush();
        self::assertSame(22, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(42, $repository->suggestedNumber('owner'));
    }

    public function test_rejection_before_the_repository_transaction_cannot_leak_into_a_later_flush(): void
    {
        $repository = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 41);
        $trip = new RouteLog(Uuid::v7(), $this->vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Назначение'), 5), RouteLogOrigin::Manual);
        $draft->revise($draft->period(), 105, new Fuel(30, 25, new Refuelings(), 'АИ-95'), new Route($this->vehicle, $trip, $trip));
        $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
        $draft->changeNumber(7);
        $draft->lock();

        try {
            $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
            self::fail('Утверждённый в памяти лист нельзя сохранить как черновик.');
        } catch (AppException $exception) {
            self::assertStringContainsString('Зафиксированный', $exception->getMessage());
        }
        self::assertFalse($this->firstManager->contains($draft));
        $this->firstManager->flush();
        self::assertSame(41, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertFalse((bool) $this->first->convertToPHPValue($this->first->fetchOne('SELECT locked FROM waybills_waybill WHERE id = ?', [$draft->getId()]), 'boolean'));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(42, $repository->suggestedNumber('owner'));
    }

    public function test_closed_manager_can_be_replaced_after_a_failed_flush(): void
    {
        $repository = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 41);
        $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
        $draft->changeNumber(7);
        $listener = new class {
            public function onFlush(OnFlushEventArgs $event): void
            {
                $event->getObjectManager()->close();
                throw new \RuntimeException('EntityManager закрыт при ошибке flush.');
            }
        };
        $events = $this->firstManager->getEventManager();
        $events->addEventListener(Events::onFlush, $listener);
        try {
            $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
            self::fail('Сохранение должно отклониться при ошибке flush.');
        } catch (\RuntimeException $exception) {
            self::assertSame('EntityManager закрыт при ошибке flush.', $exception->getMessage());
        } finally {
            $events->removeEventListener(Events::onFlush, $listener);
        }
        self::assertFalse($this->firstManager->isOpen());
        $this->firstManager = new EntityManager($this->first, $this->firstManager->getConfiguration());
        $restored = new WaybillRepository($this->firstManager, $this->first);
        $loaded = $restored->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $loaded);
        self::assertSame(41, $loaded->getNumber());
        self::assertSame(1, $restored->versionOf($loaded));
        self::assertSame(42, $restored->suggestedNumber('owner'));
        $this->firstManager->flush();
        self::assertSame(41, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
    }

    public function test_automatic_allocation_waits_for_a_manual_assignment(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $this->first->beginTransaction();
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($this->draft($this->vehicle, 41)));
        $this->second->beginTransaction();
        try {
            $secondRepo->nextNumber('owner');
            self::fail('Автоматическое выделение должно ждать ручное назначение.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->second->rollBack();
        $this->first->commit();
        $this->second->beginTransaction();
        self::assertSame(42, $secondRepo->nextNumber('owner'));
        $this->second->commit();
        self::assertSame(43, $firstRepo->suggestedNumber('owner'));
    }

    #[DataProvider('numberLockOrders')]
    public function test_waiting_manual_and_automatic_number_operations_follow_transaction_outcome(bool $manualFirst, bool $commitFirst): void
    {
        $repository = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 41);
        $this->transaction($this->first, $this->firstManager, $repository, fn () => $repository->add($draft));
        self::assertSame(42, $repository->suggestedNumber('owner'));
        $worker = null;
        $allocated = null;
        $advisoryLockHeld = false;
        try {
            if (!$manualFirst) {
                $this->first->executeStatement(<<<'SQL'
                    CREATE FUNCTION pause_manual_counter_assignment() RETURNS trigger LANGUAGE plpgsql AS $$
                    BEGIN
                        PERFORM pg_advisory_xact_lock(hashtextextended(current_schema(), 0));
                        RETURN NEW;
                    END;
                    $$
                    SQL);
                $this->first->executeStatement(<<<'SQL'
                    CREATE TRIGGER pause_manual_counter_assignment
                    BEFORE UPDATE OF next_waybill_number ON waybills_driver_profile
                    FOR EACH ROW WHEN (NEW.next_waybill_number = 8)
                    EXECUTE FUNCTION pause_manual_counter_assignment()
                    SQL);
                $this->second->executeStatement('SELECT pg_advisory_lock(hashtextextended(current_schema(), 0))');
                $advisoryLockHeld = true;
            }
            try {
                $this->transaction($this->first, $this->firstManager, $repository, function () use ($repository, $draft, $manualFirst, $commitFirst, &$allocated, &$worker): void {
                    if ($manualFirst) {
                        $draft->changeNumber(7);
                        $repository->add($draft);
                        $worker = $this->startWorker(['operation' => 'automatic']);
                    } else {
                        $allocated = $repository->nextNumber('owner');
                        $worker = $this->startWorker(['operation' => 'manual', 'waybill' => $draft->getId()]);
                    }
                    $this->assertWorkerIsBlocked($worker['pid']);
                    if (!$commitFirst) {
                        throw new \RuntimeException('Откат первого назначения номера.');
                    }
                });
            } catch (\RuntimeException $exception) {
                if ($commitFirst || 'Откат первого назначения номера.' !== $exception->getMessage()) {
                    throw $exception;
                }
            }
            if (!$manualFirst) {
                $this->assertWorkerIsBlocked($worker['pid'], $this->second);
                self::assertSame($commitFirst ? 43 : 42, $repository->suggestedNumber('owner'));
                $this->second->executeStatement('SELECT pg_advisory_unlock(hashtextextended(current_schema(), 0))');
                $advisoryLockHeld = false;
            }
            $result = $this->finishWorker($worker);
            self::assertSame('success', $result['outcome']);
            self::assertTrue($result['managerOpen']);
            self::assertTrue($result['flushed']);
            if ($manualFirst) {
                self::assertSame($commitFirst ? 8 : 42, $result['value']);
                $expectedNumber = $commitFirst ? 7 : 41;
                $expectedVersion = $commitFirst ? 2 : 1;
                $expectedNext = $commitFirst ? 9 : 43;
            } else {
                self::assertSame(42, $allocated);
                self::assertSame(7, $result['value']);
                $expectedNumber = 7;
                $expectedVersion = 2;
                $expectedNext = 8;
            }
            if (!$commitFirst) {
                self::assertTrue($this->firstManager->isOpen());
                self::assertFalse($this->firstManager->contains($draft));
                $this->firstManager->flush();
            }
            self::assertSame($expectedNumber, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            self::assertSame($expectedVersion, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            self::assertSame($expectedNext, $repository->suggestedNumber('owner'));
        } finally {
            try {
                if ($advisoryLockHeld) {
                    $this->second->executeStatement('SELECT pg_advisory_unlock(hashtextextended(current_schema(), 0))');
                }
            } finally {
                $this->stopWorker($worker);
            }
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function numberLockOrders(): iterable
    {
        yield 'manual commits, then automatic' => [true, true];
        yield 'manual rolls back, then automatic' => [true, false];
        yield 'automatic commits, then manual' => [false, true];
        yield 'automatic rolls back, then manual' => [false, false];
    }

    public function test_manual_assignment_waits_for_automatic_allocation_and_resets_the_counter(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $vehicle = $this->secondManager->find(Vehicle::class, $this->vehicle->getId());
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $this->first->beginTransaction();
        self::assertSame(1, $firstRepo->nextNumber('owner'));
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($this->draft($vehicle, 7)));
            self::fail('Ручное назначение должно ждать автоматическое выделение.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        $vehicle = $this->secondManager->find(Vehicle::class, $this->vehicle->getId());
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($this->draft($vehicle, 7)));
        self::assertSame(8, $firstRepo->suggestedNumber('owner'));
    }

    public function test_number_locks_are_independent_for_different_drivers(): void
    {
        $driver = $this->profileWithBase('other', new DriverDetails(FullName::of('Другой', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->firstManager->persist($driver);
        $this->firstManager->flush();
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $this->first->beginTransaction();
        self::assertSame(1, $firstRepo->nextNumber('owner'));
        $this->second->beginTransaction();
        self::assertSame(1, $secondRepo->nextNumber('other'));
        $this->second->commit();
        $this->first->rollBack();
        self::assertSame(1, $firstRepo->suggestedNumber('owner'));
        self::assertSame(2, $firstRepo->suggestedNumber('other'));
    }

    public function test_another_driver_can_create_while_the_first_counter_is_locked(): void
    {
        $otherDriver = $this->profileWithBase('other', new DriverDetails(FullName::of('Другой', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $otherBase = $this->firstManager->find(CatalogLocation::class, (string) $otherDriver->getBase()->id);
        self::assertInstanceOf(CatalogLocation::class, $otherBase);
        $otherVehicle = new Vehicle(Uuid::v7(), 'Другой', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $otherBase, 100, BigDecimal::of(30));
        $otherVehicle->enter($otherDriver);
        $this->firstManager->persist($otherDriver);
        $this->firstManager->persist($otherVehicle);
        $this->firstManager->flush();
        $repository = new WaybillRepository($this->firstManager, $this->first);
        $worker = null;
        try {
            $this->first->beginTransaction();
            self::assertSame(1, $repository->nextNumber('owner'));
            $worker = $this->startWorker(['operation' => 'create', 'actor' => 'other', 'vehicle' => $otherVehicle->getId()]);
            $result = $this->finishWorker($worker);
            self::assertSame('success', $result['outcome']);
            self::assertTrue($result['managerOpen']);
            self::assertTrue($result['flushed']);
            $this->first->rollBack();
            self::assertSame(1, $repository->suggestedNumber('owner'));
            self::assertSame(2, $repository->suggestedNumber('other'));
            self::assertSame(1, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$result['value']]));
            self::assertSame($otherVehicle->getId(), $this->first->fetchOne('SELECT vehicle_id FROM waybills_waybill WHERE id = ?', [$result['value']]));
        } finally {
            if ($this->first->isTransactionActive()) {
                $this->first->rollBack();
            }
            $this->stopWorker($worker);
        }
    }

    public function test_stale_edit_on_second_connection_does_not_replace_saved_trips(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 1);
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $stale = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $stale);
        $firstTrip = new RouteLog(Uuid::v7(), $this->vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Первая точка'), 1), RouteLogOrigin::Manual);
        $draft->setTrips($firstTrip);
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $staleTrip = new RouteLog(Uuid::v7(), $stale->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Другая точка'), 1), RouteLogOrigin::Manual);
        $stale->setTrips($staleTrip);

        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($stale));
            self::fail('Устаревший лист не должен менять журнал.');
        } catch (AppException $exception) {
            self::assertStringContainsString('изменился', $exception->getMessage());
        }
        self::assertSame((string) $firstTrip->id, $this->first->fetchOne('SELECT id FROM waybills_route_log WHERE draft_waybill_id = ?', [$draft->getId()]));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
        self::assertSame(2, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
    }

    public function test_trip_id_claimed_after_availability_check_rolls_back_new_draft(): void
    {
        $repository = new WaybillRepository($this->secondManager, $this->second);
        $id = Uuid::v7();
        self::assertFalse($repository->hasExistingTripIds(new StringCollection((string) $id)));

        $otherBase = new CatalogLocation(Uuid::v7(), $this->vehicle->driver(), self::address('Другая база'), new \DateTimeImmutable());
        $this->firstManager->persist($otherBase);
        $otherVehicle = new Vehicle(Uuid::v7(), 'Другой', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $otherBase, 0, BigDecimal::zero());
        $occupied = new RouteLog($id, $otherVehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Чужая точка'), 7, 'Чужое предприятие'), RouteLogOrigin::Manual);
        $this->first->beginTransaction();
        $this->firstManager->persist($otherVehicle);
        $this->firstManager->persist($occupied);
        $this->firstManager->flush();
        $this->first->commit();
        $original = $this->first->fetchAssociative('SELECT * FROM waybills_route_log WHERE id = ?', [(string) $id]);
        self::assertIsArray($original);

        $vehicle = $this->secondManager->find(Vehicle::class, $this->vehicle->getId());
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $draft = $this->draft($vehicle, 1);
        $trip = new RouteLog($id, $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Своя точка'), 5), RouteLogOrigin::Manual);
        $draft->setTrips($trip);

        try {
            $this->transaction($this->second, $this->secondManager, $repository, fn () => $repository->add($draft));
            self::fail('Занятый после проверки UUID должен отклонить сохранение.');
        } catch (AppException $exception) {
            self::assertSame('Поездка не принадлежит этому черновику.', $exception->getMessage());
        }

        self::assertTrue($this->secondManager->isOpen());
        self::assertFalse($this->secondManager->contains($draft));
        $this->secondManager->flush();
        self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log WHERE draft_waybill_id = ?', [$draft->getId()]));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
        self::assertSame($original, $this->first->fetchAssociative('SELECT * FROM waybills_route_log WHERE id = ?', [(string) $id]));
        self::assertSame(100, (int) $this->first->fetchOne('SELECT current_odometer FROM waybills_vehicle WHERE id = ?', [$vehicle->getId()]));
    }

    public function test_failed_automatic_creation_rolls_back_number_and_location_before_manager_reuse(): void
    {
        $this->first->executeStatement(<<<'SQL'
            CREATE FUNCTION reject_automatic_creation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM waybills_location WHERE city = 'Новая точка') THEN
                    RAISE EXCEPTION 'TEST_LOCATION_NOT_WRITTEN';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM waybills_waybill WHERE number = 1) THEN
                    RAISE EXCEPTION 'TEST_DRAFT_NOT_WRITTEN';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM waybills_driver_profile WHERE owner_id = 'owner' AND next_waybill_number = 2) THEN
                    RAISE EXCEPTION 'TEST_COUNTER_NOT_WRITTEN';
                END IF;
                RAISE EXCEPTION 'TEST_AUTOMATIC_CREATION_FAILURE' USING ERRCODE = 'P0001';
            END;
            $$
            SQL);
        $this->first->executeStatement('CREATE TRIGGER reject_automatic_creation BEFORE INSERT ON waybills_route_log FOR EACH ROW EXECUTE FUNCTION reject_automatic_creation()');
        $vehicle = $this->secondManager->find(Vehicle::class, $this->vehicle->getId());
        self::assertInstanceOf(Vehicle::class, $vehicle);
        [, $repository, $create] = $this->handlers();
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $command = self::createCommand($vehicle->getId(), $period, 105, true, 100, '30', trip: self::createTrip(self::address('Новая точка')));

        try {
            $this->transaction($this->second, $this->secondManager, $repository, fn () => $create($command));
            self::fail('Ошибка после назначения номера должна откатить создание.');
        } catch (DriverException $exception) {
            self::assertStringContainsString('TEST_AUTOMATIC_CREATION_FAILURE', $exception->getMessage());
        }
        self::assertTrue($this->secondManager->isOpen());
        self::assertFalse($this->secondManager->contains($vehicle));
        $this->secondManager->flush();
        self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame(0, (int) $this->first->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE city = 'Новая точка'"));
        self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
        self::assertSame(1, $repository->suggestedNumber('owner'));

        $this->first->executeStatement('DROP TRIGGER reject_automatic_creation ON waybills_route_log');
        $id = self::createdId($this->transaction($this->second, $this->secondManager, $repository, fn () => $create($command)));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(2, $repository->suggestedNumber('owner'));
        self::assertSame(1, (int) $this->first->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE city = 'Новая точка'"));
    }

    public function test_stale_edit_cannot_replace_or_delete_saved_refuelings(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 1);
        $id = Uuid::v7();
        $date = new \DateTimeImmutable('2026-01-10 12:00:00');
        $initial = new FuelOperation($id, $this->vehicle, $date, FuelType::Ai95, BigDecimal::of('1'), FuelOperationType::Refueling);
        $draft->reviseDraftWithRefuelingOperations($draft->period(), null, new Fuel((string) $draft->fuelStart(), 25, new Refuelings(), 'АИ-95'), null, new RefuelingOperations($initial));
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $stale = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $stale);

        $updated = new FuelOperation($id, $this->vehicle, $date, FuelType::Ai95, BigDecimal::of('2.00000000000000000001'), FuelOperationType::Refueling);
        $added = new FuelOperation(Uuid::v7(), $this->vehicle, $date, FuelType::Ai95, BigDecimal::of('3'), FuelOperationType::Refueling);
        $draft->reviseDraftWithRefuelingOperations($draft->period(), null, $draft->fuel(), null, new RefuelingOperations($updated, $added));
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $stale->reviseDraftWithRefuelingOperations($stale->period(), null, $stale->fuel(), null, new RefuelingOperations());
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->add($stale));
            self::fail('Устаревший лист не должен удалять заправки.');
        } catch (AppException $exception) {
            self::assertStringContainsString('изменился', $exception->getMessage());
        }
        self::assertSame('2.00000000000000000001', $this->first->fetchOne('SELECT amount::text FROM waybills_fuel_operation WHERE id = ?', [(string) $id]));
        self::assertSame(2, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_fuel_operation WHERE draft_waybill_id = ?', [$draft->getId()]));
        self::assertSame(2, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
    }

    public function test_driver_change_rechecks_authorization_after_the_vehicle_lock(): void
    {
        $newDriver = $this->profileWithBase('other', new DriverDetails(FullName::of('Новый', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->firstManager->persist($newDriver);
        $this->firstManager->flush();
        $draft = $this->draft($this->vehicle, 1);
        $this->first->transactional(fn () => (new WaybillRepository($this->firstManager, $this->first))->add($draft));
        [$handler] = $this->handlers();
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $command = self::updateWaybillCommand($draft->getId(), 1, $period, null, null, true, [], null, null, new TripInput(null, new \DateTimeImmutable('2026-01-10'), new Destination(self::address('Назначение'), 1)));

        $this->first->beginTransaction();
        $this->first->executeStatement('UPDATE waybills_vehicle SET driver_id = ? WHERE id = ?', [$newDriver->getId(), $this->vehicle->getId()]);
        try {
            $this->second->transactional(fn () => $handler($command));
            self::fail('Сохранение должно ждать смену водителя.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        try {
            $this->second->transactional(fn () => $handler($command));
            self::fail('Прежний водитель больше не может редактировать лист.');
        } catch (ForbiddenException) {
            self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log'));
        }
        self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
    }

    public function test_delete_checks_current_driver_through_the_locked_waybill_vehicle(): void
    {
        $newDriver = $this->profileWithBase('other', new DriverDetails(FullName::of('Новый', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->firstManager->persist($newDriver);
        $this->firstManager->flush();
        $draft = $this->draft($this->vehicle, 1);
        $this->first->transactional(fn () => (new WaybillRepository($this->firstManager, $this->first))->add($draft));
        [, $repository, , , , $handler] = $this->handlers();
        $loaded = $repository->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $loaded);
        self::assertTrue($loaded->vehicle()->isDrivenBy('owner'));
        $command = new DeleteWaybillCommand($draft->getId(), 1);

        $this->first->beginTransaction();
        $this->first->executeStatement('UPDATE waybills_vehicle SET driver_id = ? WHERE id = ?', [$newDriver->getId(), $this->vehicle->getId()]);
        try {
            $this->second->transactional(fn () => $handler($command));
            self::fail('Удаление должно ждать смену водителя.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        self::assertTrue($loaded->vehicle()->isDrivenBy('owner'));

        try {
            $this->second->transactional(fn () => $handler($command));
            self::fail('Прежний водитель больше не может удалить лист.');
        } catch (ForbiddenException) {
            self::assertTrue($loaded->vehicle()->isDrivenBy('other'));
        }
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
    }

    public function test_direct_handler_rolls_back_a_new_location_and_can_be_used_again(): void
    {
        $draft = $this->draft($this->vehicle, 41);
        $this->first->transactional(fn () => (new WaybillRepository($this->firstManager, $this->first))->add($draft));
        [$handler, $repository] = $this->handlers();
        $period = $draft->period();
        $date = new \DateTimeImmutable('2026-01-10');
        $fuel = new Fuel(30, 25, new Refuelings(), 'АИ-95');
        foreach (['rollBack', 'commit'] as $finishTransaction) {
            $loaded = $repository->findOneById($draft->getId());
            self::assertInstanceOf(Waybill::class, $loaded);
            $loaded->changeNumber(7);
            $this->second->beginTransaction();
            $observer = new class($this->second, $draft->getId()) {
                public int $flushes = 0;
                public ?int $number = null;
                public int $locations = 0;

                public function __construct(private Connection $connection, private string $id)
                {
                }

                public function postFlush(PostFlushEventArgs $event): void
                {
                    ++$this->flushes;
                    $this->number = (int) $this->connection->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$this->id]);
                    $this->locations = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE city = 'Новая точка'");
                }
            };
            $events = $this->secondManager->getEventManager();
            $events->addEventListener(Events::postFlush, $observer);
            try {
                $this->transaction($this->second, $this->secondManager, $repository, fn () => $handler(self::updateWaybillCommand($draft->getId(), 1, $period, 104, $fuel, true, [], null, 7,
                    new TripInput(null, $date, new Destination(self::address('Новая точка'), 5)),
                )));
                self::fail('Некорректный пробег должен отклонить прямой вызов.');
            } catch (AppException $exception) {
                self::assertStringContainsString('не может превышать', $exception->getMessage());
            } finally {
                $events->removeEventListener(Events::postFlush, $observer);
            }
            self::assertSame(1, $observer->flushes);
            self::assertSame(7, $observer->number);
            self::assertSame(1, $observer->locations);
            self::assertTrue($this->second->isTransactionActive());
            self::assertSame(0, (int) $this->second->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE city = 'Новая точка'"));
            self::assertSame(41, (int) $this->second->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            $this->second->$finishTransaction();
            self::assertTrue($this->secondManager->isOpen());
            self::assertFalse($this->secondManager->contains($loaded));
            $this->secondManager->flush();
            self::assertSame(0, (int) $this->first->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE city = 'Новая точка'"));
            self::assertSame(41, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            self::assertSame(1, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
            self::assertSame(42, $repository->suggestedNumber('owner'));
        }

        $this->transaction($this->second, $this->secondManager, $repository, fn () => $handler(self::updateWaybillCommand($draft->getId(), 1, $period, 105, $fuel, true, [], null, 7,
            new TripInput(null, $date, new Destination(self::address('Новая точка'), 5)),
        )));
        self::assertSame(7, (int) $this->first->fetchOne('SELECT number FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(2, (int) $this->first->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$draft->getId()]));
        self::assertSame(8, $repository->suggestedNumber('owner'));
        self::assertSame(1, (int) $this->first->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE city = 'Новая точка'"));
    }

    public function test_second_approval_cannot_update_vehicle_and_journal_twice(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $destination = new CatalogLocation(Uuid::v7(), $this->vehicle->driver(), self::address('Назначение'), new \DateTimeImmutable());
        $this->firstManager->persist($destination);
        $this->firstManager->flush();
        $trip = new RouteLog(Uuid::v7(), $this->vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($destination->snapshot(), 5), RouteLogOrigin::Manual);
        $draft = $this->draft($this->vehicle, 1);
        $draft->revise($draft->period(), 105, new Fuel(30, 25, new Refuelings(), 'АИ-95'), new Route($this->vehicle, $trip, $trip));
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $stale = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $stale);

        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->finalize($draft));
        try {
            $this->transaction($this->second, $this->secondManager, $secondRepo, fn () => $secondRepo->finalize($stale));
            self::fail('Повторное утверждение устаревшей копии должно быть отклонено.');
        } catch (AppException $exception) {
            self::assertStringContainsString('изменился', $exception->getMessage());
        }

        self::assertSame(105, $this->firstManager->find(Vehicle::class, $this->vehicle->getId())->currentOdometer());
        self::assertSame('25', (string) $this->firstManager->find(Vehicle::class, $this->vehicle->getId())->fuelRemaining());
        self::assertSame(1, (int) $this->first->fetchOne("SELECT COUNT(*) FROM waybills_fuel_operation WHERE type = 'reconciliation'"));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_route_log WHERE draft_waybill_id IS NULL'));
    }

    public function test_deletion_waits_for_vehicle_lock_and_removes_only_the_draft(): void
    {
        $firstRepo = new WaybillRepository($this->firstManager, $this->first);
        $draft = $this->draft($this->vehicle, 1);
        $this->transaction($this->first, $this->firstManager, $firstRepo, fn () => $firstRepo->add($draft));
        $secondRepo = new WaybillRepository($this->secondManager, $this->second);
        $loaded = $secondRepo->findOneById($draft->getId());
        self::assertInstanceOf(Waybill::class, $loaded);

        $this->first->beginTransaction();
        $this->first->fetchOne('SELECT id FROM waybills_vehicle WHERE id = ? FOR UPDATE', [$this->vehicle->getId()]);
        try {
            $this->second->transactional(fn () => $secondRepo->remove($loaded));
            self::fail('Удаление должно ждать блокировку автомобиля.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->first->commit();
        $this->second->transactional(fn () => $secondRepo->remove($loaded));

        self::assertSame(0, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_waybill'));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT COUNT(*) FROM waybills_vehicle'));
    }

    public function test_location_for_update_refreshes_cached_data_and_blocks_concurrent_changes(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->vehicle->driver(), self::address('Склад', enterprise: 'Старое название'), new \DateTimeImmutable());
        $this->firstManager->persist($location);
        $this->firstManager->flush();

        $cached = $this->secondManager->find(CatalogLocation::class, $id);
        self::assertInstanceOf(CatalogLocation::class, $cached);
        self::assertSame('Старое название', $cached->snapshot()->enterprise);
        $this->first->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Новое название', (string) $id]);
        $this->second->beginTransaction();
        $locations = new LocationRepository(self::registryFor($this->secondManager, $this->second));
        $locked = $locations->findOneById((string) $id, forUpdate: true);
        self::assertSame($cached, $locked);
        self::assertSame('Новое название', $locked?->snapshot()->enterprise);

        $this->first->executeStatement("SET lock_timeout = '100ms'");
        try {
            $this->first->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Параллельное изменение', (string) $id]);
            self::fail('Заблокированную точку нельзя изменить в другой транзакции.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        }
        $this->second->commit();
        self::assertSame(1, $this->first->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Параллельное изменение', (string) $id]));
    }

    public function test_location_for_update_does_not_discard_pending_changes(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->vehicle->driver(), self::address('Склад', enterprise: 'Исходное название'), new \DateTimeImmutable());
        $this->firstManager->persist($location);
        $this->firstManager->flush();
        $cached = $this->secondManager->find(CatalogLocation::class, $id);
        self::assertInstanceOf(CatalogLocation::class, $cached);
        $cached->change(self::address('Склад', enterprise: 'Несохранённое название'), new \DateTimeImmutable());
        $this->second->beginTransaction();
        $locations = new LocationRepository(self::registryFor($this->secondManager, $this->second));

        try {
            $locations->findOneById((string) $id, forUpdate: true);
            self::fail('Перечитывание не должно терять несохранённые изменения.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('несохранёнными изменениями', $exception->getMessage());
            self::assertTrue($this->secondManager->contains($cached));
            self::assertSame('Несохранённое название', $cached->snapshot()->enterprise);
        }
    }

    #[DataProvider('manualApprovalCases')]
    public function test_approval_accepts_manual_rows_without_receipts(string $case): void
    {
        $catalogAddress = new Location('Россия', new Settlement('Клиент', SettlementType::City), 'Транспортная', '1', latitude: 55.0, longitude: 37.0);
        $catalog = new CatalogLocation(Uuid::v7(), $this->vehicle->driver(), $catalogAddress, new \DateTimeImmutable());
        $this->firstManager->persist($catalog);
        $this->firstManager->flush();
        [, $repository, $create, $approve] = self::handlersFor($this->firstManager, $this->first, 'owner');
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $fuel = new Fuel(30, 25, new Refuelings(), 'АИ-95');
        $id = self::createdId($this->transaction($this->first, $this->firstManager, $repository, fn () => $create(self::createCommand($this->vehicle->getId(), $period))));
        $date = new \DateTimeImmutable('2026-01-10');
        $address = 'unseen' === $case ? self::address('Клиент') : $catalogAddress;
        $inputs = [new TripInput(null, $date, new Destination($address, 5))];
        if ('ambiguous' === $case) {
            $inputs[] = new TripInput(null, $date, new Destination(self::address('Другой клиент'), 5));
            $inputs[] = new TripInput(null, $date, new Destination($address, 5));
        } elseif ('distinct' === $case) {
            $inputs[] = new TripInput(null, $date, new Destination(self::address('Другой клиент'), 5));
        }
        $changes = self::updateWaybillCommand($id, 1, $period, 100 + 5 * count($inputs), $fuel, true, [], null, null, ...$inputs);

        self::assertTrue($this->transaction($this->first, $this->firstManager, $repository, fn () => $approve(new ApproveWaybillCommand($id, changes: $changes)))->approved);
        self::assertTrue((bool) $this->second->fetchOne('SELECT locked FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(3, (int) $this->second->fetchOne('SELECT version FROM waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(count($inputs), (int) $this->second->fetchOne('SELECT COUNT(*) FROM waybills_route_log WHERE draft_waybill_id IS NULL'));
    }

    /** @return iterable<string, array{string}> */
    public static function manualApprovalCases(): iterable
    {
        yield 'координаты не были введены' => ['unseen'];
        yield 'строки неоднозначны' => ['ambiguous'];
        yield 'две различимые строки' => ['distinct'];
    }

    public function test_approval_does_not_lock_catalog_and_keeps_the_fixed_snapshot(): void
    {
        [, $repository, $create, $approve] = self::handlersFor($this->firstManager, $this->first, 'owner');
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $id = self::createdId($this->transaction($this->first, $this->firstManager, $repository, fn () => $create(self::createCommand($this->vehicle->getId(), $period, 105, true, 100, '30', trip: self::createTrip(self::address('Клиент', enterprise: 'Исходное название'))))));
        $draft = $repository->findOneById($id);
        self::assertInstanceOf(Waybill::class, $draft);
        $point = $draft->trips()[0]->destination->location;
        self::assertNotNull($point->id);
        $listener = new class($this->second, (string) $point->id) {
            public ?string $sqlState = null;

            public function __construct(private Connection $connection, private string $id)
            {
            }

            public function onFlush(OnFlushEventArgs $event): void
            {
                try {
                    $this->connection->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Параллельное название', $this->id]);
                } catch (DriverException $exception) {
                    $this->sqlState = $exception->getSQLState();
                }
            }
        };
        $events = $this->firstManager->getEventManager();
        $events->addEventListener(Events::onFlush, $listener);
        try {
            self::assertTrue($this->transaction($this->first, $this->firstManager, $repository, fn () => $approve(new ApproveWaybillCommand($id)))->approved);
        } finally {
            $events->removeEventListener(Events::onFlush, $listener);
        }

        self::assertNull($listener->sqlState);
        self::assertSame('Параллельное название', $this->second->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $point->id]));
        self::assertSame('Исходное название', $this->second->fetchOne("SELECT location->>'enterprise' FROM waybills_route_log WHERE draft_waybill_id IS NULL"));
        self::assertSame(1, $this->second->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Параллельное название', (string) $point->id]));
        self::assertSame('Исходное название', $this->second->fetchOne("SELECT location->>'enterprise' FROM waybills_route_log WHERE draft_waybill_id IS NULL"));
    }

    public function test_direct_location_edit_starts_transaction_and_refreshes_cached_snapshot(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->vehicle->driver(), self::address('Клиент', enterprise: 'Исходное'), new \DateTimeImmutable());
        $this->firstManager->persist($location);
        $this->firstManager->flush();
        $this->second->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Актуальное', (string) $id]);
        $this->secondManager->clear();
        $current = $this->secondManager->find(CatalogLocation::class, $id);
        $proof = (new HmacLocationSnapshotSigner('test'))->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'owner', $current->snapshot());
        [, , , , $update] = self::handlersFor($this->firstManager, $this->first, 'owner');

        $result = $update(new UpdateLocationCommand($id, self::address('Клиент', enterprise: 'Изменено'), $proof));

        self::assertSame('Изменено', $result->location->enterprise);
        self::assertFalse($this->first->isTransactionActive());
        self::assertSame('Изменено', $this->second->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $id]));
        try {
            $update(new UpdateLocationCommand($id, self::address('Клиент', enterprise: 'Устаревшее'), $proof));
            self::fail('Устаревший снимок должен вызывать конфликт.');
        } catch (LocationSnapshotConflictException) {
            self::assertFalse($this->first->isTransactionActive());
            self::assertSame('Изменено', $this->second->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $id]));
        }
    }

    public function test_nested_location_edit_remains_part_of_outer_transaction(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->vehicle->driver(), self::address('Клиент', enterprise: 'Исходное'), new \DateTimeImmutable());
        $this->firstManager->persist($location);
        $this->firstManager->flush();
        $proof = (new HmacLocationSnapshotSigner('test'))->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'owner', $location->snapshot());
        [, , , , $update] = self::handlersFor($this->firstManager, $this->first, 'owner');

        $this->first->beginTransaction();
        try {
            $update(new UpdateLocationCommand($id, self::address('Клиент', enterprise: 'Изменено'), $proof));
            self::assertTrue($this->first->isTransactionActive());
            self::assertSame('Исходное', $this->second->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $id]));
        } finally {
            $this->first->rollBack();
        }
        self::assertSame(['enterprise' => 'Исходное'], $this->second->fetchAssociative('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $id]));

        // Повторный вызов обязан перечитать строку после отката внешней транзакции.
        $update(new UpdateLocationCommand($id, self::address('Клиент', enterprise: 'Повторно'), $proof));
        self::assertSame('Повторно', $this->second->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $id]));
    }

    public function test_signed_location_edit_holds_a_lock_and_rejects_an_old_snapshot(): void
    {
        $id = Uuid::v7();
        $location = new CatalogLocation($id, $this->vehicle->driver(), self::address('Клиент', enterprise: 'Изначальное'), new \DateTimeImmutable());
        $this->firstManager->persist($location);
        $this->firstManager->flush();
        $proof = (new HmacLocationSnapshotSigner('test'))->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'owner', $location->snapshot());
        [, , , , $update] = self::handlersFor($this->firstManager, $this->first, 'owner');
        $listener = new class($this->second, (string) $id) {
            public ?string $sqlState = null;

            public function __construct(private Connection $connection, private string $id)
            {
            }

            public function onFlush(OnFlushEventArgs $event): void
            {
                try {
                    $this->connection->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Параллельное', $this->id]);
                } catch (DriverException $exception) {
                    $this->sqlState = $exception->getSQLState();
                }
            }
        };
        $events = $this->firstManager->getEventManager();
        $events->addEventListener(Events::onFlush, $listener);
        try {
            $result = $this->first->transactional(fn () => $update(new UpdateLocationCommand($id, self::address('Клиент', enterprise: 'Моё изменение'), $proof)));
        } finally {
            $events->removeEventListener(Events::onFlush, $listener);
        }
        self::assertSame('Моё изменение', $result->location->enterprise);
        self::assertSame('55P03', $listener->sqlState);
        self::assertSame(1, $this->second->executeStatement('UPDATE waybills_location SET enterprise = ? WHERE id = ?', ['Параллельное', (string) $id]));

        try {
            $this->first->transactional(fn () => $update(new UpdateLocationCommand($id, self::address('Клиент', enterprise: 'Устаревшее'), $proof)));
            self::fail('Старое подтверждение не должно перезаписать параллельное изменение.');
        } catch (AppException $exception) {
            self::assertStringContainsString('Точка изменилась', $exception->getMessage());
        }
        self::assertSame('Параллельное', $this->second->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [(string) $id]));
    }

    public function test_profile_destination_edits_keep_catalog_point_and_last_distance_wins(): void
    {
        [$profileId, , $destinationId] = $this->seedProfileWithCatalogLocations();
        [$updateDestination] = self::profileHandlersFor($this->firstManager, $this->first, 'profile-owner');
        $updateDestination(new UpdateDriverDestinationCommand(
            0,
            new Destination(self::address('Клиент', 'Первая улица', '1', id: $destinationId), 20),
            originalLocationId: $destinationId,
        ));
        [$staleUpdate] = self::profileHandlersFor($this->secondManager, $this->second, 'profile-owner');
        $staleUpdate(new UpdateDriverDestinationCommand(
            0,
            new Destination(self::address('Клиент', 'Устаревшая улица', '2', id: $destinationId), 30),
            originalLocationId: $destinationId,
        ));
        self::assertSame('Старая улица', $this->first->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [(string) $destinationId]));
        self::assertSame((string) $destinationId, $this->first->fetchOne('SELECT location_id FROM waybills_driver_destination WHERE location_id = ?', [(string) $destinationId]));
        self::assertSame(30, (int) $this->first->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [(string) $destinationId]));
    }

    public function test_last_profile_save_wins_without_overwriting_catalog_points(): void
    {
        [$profileId, $baseId, $destinationId] = $this->seedProfileWithCatalogLocations();
        [, $updateProfile] = self::profileHandlersFor($this->firstManager, $this->first, 'profile-owner');
        $details = new DriverDetails(FullName::of('Первый', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');
        $updateProfile(new UpdateDriverProfileCommand(
            Uuid::fromString($profileId),
            $details,
        ));
        [, $staleProfile] = self::profileHandlersFor($this->secondManager, $this->second, 'profile-owner');
        $staleProfile(new UpdateDriverProfileCommand(
            Uuid::fromString($profileId),
            new DriverDetails(FullName::of('Устаревший', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'),
        ));
        self::assertSame('Старая улица', $this->first->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [(string) $destinationId]));
        self::assertSame('Устаревший', $this->first->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile WHERE id = ?", [$profileId]));
        self::assertSame(10, (int) $this->first->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [(string) $destinationId]));
    }

    public function test_destination_update_rejects_unrelated_foreign_point(): void
    {
        [$profileId, $baseId, $destinationId] = $this->seedProfileWithCatalogLocations();
        $foreignProfile = new DriverProfile(Uuid::v7(), 'other-owner', new DriverDetails(FullName::of('Другой', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->firstManager->persist($foreignProfile);
        $this->firstManager->flush();
        $foreign = new CatalogLocation(Uuid::v7(), $foreignProfile, self::address('Чужая'), new \DateTimeImmutable());
        $this->firstManager->persist($foreign);
        $this->firstManager->flush();
        [$updateDestination] = self::profileHandlersFor($this->firstManager, $this->first, 'profile-owner');
        try {
            $updateDestination(new UpdateDriverDestinationCommand(0, new Destination($foreign->snapshot(), 10), originalLocationId: $destinationId));
            self::fail('Чужую точку нельзя добавить в профиль.');
        } catch (ForbiddenException) {
        }

        self::assertSame('Транспортная', $this->first->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [(string) $baseId]));
        self::assertSame('Старая улица', $this->first->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [(string) $destinationId]));
        self::assertSame('Водитель', $this->first->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile WHERE id = ?", [$profileId]));
        self::assertSame((string) $destinationId, $this->first->fetchOne('SELECT location_id FROM waybills_driver_destination WHERE location_id = ?', [(string) $destinationId]));
    }

    private function draft(Vehicle $vehicle, int $number): Waybill
    {
        return Waybill::createDraft(Uuid::v7(), $number, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
    }

    private function profileWithBase(string $owner, DriverDetails $details): DriverProfile
    {
        $profile = new DriverProfile(Uuid::v7(), $owner, $details);
        $this->firstManager->persist($profile);
        $this->firstManager->flush();
        $base = new CatalogLocation(Uuid::v7(), $profile, self::address('База'), new \DateTimeImmutable());
        $this->firstManager->persist($base);
        $this->firstManager->flush();
        $profile->changeBase($base);
        $this->firstManager->flush();

        return $profile;
    }

    /**
     * @return array{UpdateDriverDestinationCommandHandler, UpdateDriverProfileCommandHandler}
     */
    private static function profileHandlersFor(EntityManager $manager, Connection $connection, string $actor): array
    {
        $registry = self::registryFor($manager, $connection);
        $fetcher = new class($actor) implements AuthUserFetcherInterface {
            public function __construct(private string $actor)
            {
            }

            public function getAuthUser(): AuthUserInterface
            {
                throw new \LogicException('В тесте используется только идентификатор.');
            }

            public function getAuthUserId(): string
            {
                return $this->actor;
            }

            public function isAuthenticated(): bool
            {
                return true;
            }
        };
        $guard = static::getContainer()->get(AccessGuard::class);
        $profiles = new DriverProfileRepository($registry);
        $locations = new LocationCatalog(new LocationRepository($registry), new LocationAccessControl($guard, $fetcher), new HmacLocationSnapshotSigner('test'), $profiles);

        return [
            new UpdateDriverDestinationCommandHandler($profiles, new DriverProfileAccessControl($guard, $fetcher), $locations),
            new UpdateDriverProfileCommandHandler($profiles, new DriverProfileAccessControl($guard, $fetcher)),
        ];
    }

    private static function address(string $city, string $street = 'Транспортная', string $house = '1', ?string $enterprise = null, ?Uuid $id = null): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), $street, $house, $enterprise, id: $id);
    }

    private static function createCommand(string $vehicleId, WaybillPeriod $period, ?int $odometerEnd = null, bool $routePresent = false, ?int $expectedOdometerStart = null, ?string $expectedFuelStart = null, ?int $number = null, ?WaybillTripInput $trip = null): CreateWaybillCommand
    {
        return new CreateWaybillCommand($vehicleId, new WaybillInput(
            new WaybillPeriodInput($period->from(), $period->to()),
            $odometerEnd,
            new WaybillFuelInput('25', 'АИ-95'),
            $routePresent,
            null,
            [],
            $number,
            null === $trip ? [] : [$trip],
        ));
    }

    private static function createTrip(Location $location): WaybillTripInput
    {
        $address = new WaybillLocationInput(
            null === $location->id ? null : (string) $location->id,
            $location->isReference(),
            '',
            $location->country,
            $location->city?->name,
            $location->city?->type?->value,
            $location->streetType?->value,
            $location->street,
            $location->house,
            $location->enterprise,
            null === $location->latitude ? null : (string) $location->latitude,
            null === $location->longitude ? null : (string) $location->longitude,
            $location->isReference() ? [] : ['country', 'city', 'cityType', 'street', 'house', 'enterprise'],
        );

        return new WaybillTripInput(null, new \DateTimeImmutable('2026-01-10'), $address, 5, RouteLogOrigin::Manual->value, null, null, null, null);
    }

    private static function createdId(WaybillOperationDTO $result): string
    {
        self::assertNotSame('', $result->id);

        return $result->id;
    }

    /** @return array{string, Uuid, Uuid} */
    private function seedProfileWithCatalogLocations(): array
    {
        $baseId = Uuid::v7();
        $destinationId = Uuid::v7();
        $profile = new DriverProfile(
            Uuid::v7(),
            'profile-owner',
            new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'),
        );
        (new DriverProfileRepository(self::registryFor($this->firstManager, $this->first)))->add($profile);
        $base = new CatalogLocation($baseId, $profile, self::address('База'), new \DateTimeImmutable());
        $destination = new CatalogLocation($destinationId, $profile, self::address('Клиент', 'Старая улица'), new \DateTimeImmutable());
        $this->firstManager->persist($base);
        $this->firstManager->persist($destination);
        $this->firstManager->flush();
        $profile->changeBase($base);
        $profile->addDestination($destination, new PositiveNumber(10));
        (new DriverProfileRepository(self::registryFor($this->firstManager, $this->first)))->add($profile);

        return [$profile->getId(), $baseId, $destinationId];
    }

    /** @return array{UpdateWaybillCommandHandler, WaybillRepository, CreateWaybillCommandHandler, ApproveWaybillCommandHandler, UpdateLocationCommandHandler, DeleteWaybillCommandHandler} */
    private function handlers(): array
    {
        return self::handlersFor($this->secondManager, $this->second, 'owner');
    }

    /** @return array{UpdateWaybillCommandHandler, WaybillRepository, CreateWaybillCommandHandler, ApproveWaybillCommandHandler, UpdateLocationCommandHandler, DeleteWaybillCommandHandler} */
    private static function handlersFor(EntityManager $manager, Connection $connection, string $actor): array
    {
        $registry = self::registryFor($manager, $connection);
        $fetcher = new class($actor) implements AuthUserFetcherInterface {
            public function __construct(private string $actor)
            {
            }

            public function getAuthUser(): AuthUserInterface
            {
                throw new \LogicException('В тесте используется только идентификатор.');
            }

            public function getAuthUserId(): string
            {
                return $this->actor;
            }

            public function isAuthenticated(): bool
            {
                return true;
            }
        };
        $access = new WaybillAccessControl(static::getContainer()->get(AccessGuard::class), $fetcher);
        $locations = new LocationCatalog(new LocationRepository($registry), new LocationAccessControl(static::getContainer()->get(AccessGuard::class), $fetcher), new HmacLocationSnapshotSigner('test'), new DriverProfileRepository($registry));
        $repository = new WaybillRepository($manager, $connection);

        $vehicles = new VehicleRepository($registry);
        $routes = new WaybillRouteBuilder($repository);
        $refuelings = new RefuelingOperationBuilder();

        $saver = new WaybillDraftSaver($repository, $vehicles, $access, $routes, $refuelings, $locations, new WaybillValuesBuilder());

        return [
            new UpdateWaybillCommandHandler($saver),
            $repository,
            new CreateWaybillCommandHandler($vehicles, $repository, $access, $routes, $refuelings, $locations, new WaybillValuesBuilder()),
            new ApproveWaybillCommandHandler($repository, $vehicles, $access, $saver, $locations),
            new UpdateLocationCommandHandler(new LocationRepository($registry), $locations),
            new DeleteWaybillCommandHandler($repository, $vehicles, $access),
        ];
    }

    private static function registryFor(EntityManager $manager, Connection $connection): AbstractManagerRegistry
    {
        return new class($manager, $connection) extends AbstractManagerRegistry {
            public function __construct(private EntityManager $em, private Connection $connection)
            {
                parent::__construct('test', ['default' => 'connection'], ['default' => 'manager'], 'default', 'default');
            }

            protected function getService(string $name): object
            {
                return 'manager' === $name ? $this->em : $this->connection;
            }

            protected function resetService(string $name): void
            {
            }
        };
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function transaction(Connection $connection, EntityManager $manager, WaybillRepository $repository, callable $operation): mixed
    {
        try {
            return $connection->transactional(static fn () => $operation());
        } catch (\Throwable $exception) {
            if (!$exception instanceof \App\Waybills\Infrastructure\Repository\PendingLocationChangesException) {
                $repository->clearTracking();
                if ($manager->isOpen()) {
                    $manager->clear();
                }
            }
            throw $exception;
        }
    }

    /** Исполнитель отдельного процесса для операций, которые должны дождаться разблокировки без повторного вызова. */
    public static function runConcurrentWorker(): void
    {
        $input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if ('test_db' !== $input['database']['host'] || 'app_test' !== $input['database']['dbname']
            || 1 !== preg_match('/\Awb_test_[0-9a-f]{32}\z/', $input['schema'])) {
            throw new \RuntimeException('Для конкурентного теста требуется изолированная тестовая схема.');
        }
        $_SERVER['KERNEL_CLASS'] = \App\Shared\Infrastructure\Kernel::class;
        self::bootKernel();
        $connection = DriverManager::getConnection($input['database']);
        $connection->executeStatement('SET search_path TO '.$input['schema']);
        $connection->executeStatement("SET lock_timeout = '12s'");
        $configuration = static::getContainer()->get(EntityManagerInterface::class)->getConfiguration();
        $manager = new EntityManager($connection, $configuration);
        $roles = $input['admin'] ? ['ROLE_ADMIN'] : ['ROLE_USER'];
        $user = new InMemoryUser($input['actor'], null, $roles);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $roles));
        [$update, $repository, $create] = self::handlersFor($manager, $connection, $input['actor']);
        $isManager = static::getContainer()->get(AccessGuard::class)->isManager();
        fwrite(STDOUT, json_encode(['pid' => (int) $connection->fetchOne('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
        fflush(STDOUT);

        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $fuel = new Fuel(30, 25, new Refuelings(), 'АИ-95');
        $trip = isset($input['location']) ? new TripInput(
            null, new \DateTimeImmutable('2026-01-10'), new Destination(Location::reference(Uuid::fromString($input['location'])), 5),
        ) : null;
        try {
            $value = $connection->transactional(fn () => match ($input['operation']) {
                'create' => self::createdId($create(self::createCommand($input['vehicle'], $period))),
                'update' => $update(self::updateWaybillCommand($input['waybill'], 1, $period, null, $fuel, false, number: 7)),
                'create-with-point' => self::createdId($create(self::createCommand($input['vehicle'], $period, 105, true, number: 7, trip: self::createTrip(Location::reference(Uuid::fromString($input['location'])))))),
                'update-with-point' => $update(self::updateWaybillCommand($input['waybill'], 1, $period, 105, $fuel, true, [], null, 7, $trip)),
                'automatic' => $repository->nextNumber($input['actor']),
                'manual' => self::assignWorkerNumber($repository, $input['waybill']),
                default => throw new \LogicException('Неизвестная операция конкурентного теста.'),
            });
            $result = ['outcome' => 'success', 'value' => $value];
        } catch (\Throwable $exception) {
            $repository->clearTracking();
            if ($manager->isOpen()) {
                $manager->clear();
            }
            $result = ['outcome' => 'error', 'exception' => $exception::class, 'message' => $exception->getMessage()];
        }
        $result['managerOpen'] = $manager->isOpen();
        if ($manager->isOpen()) {
            $manager->flush();
            $result['flushed'] = true;
        }
        $result['isManager'] = $isManager;
        fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
        $connection->close();
    }

    private static function assignWorkerNumber(WaybillRepository $repository, string $id): int
    {
        $waybill = $repository->findOneById($id) ?? throw new \LogicException('Путевой лист теста не найден.');
        $waybill->changeNumber(7);
        $repository->add($waybill);

        return $waybill->getNumber();
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{process: resource, pipes: array<int, resource>, pid: int}
     */
    private function startWorker(array $options): array
    {
        if (!function_exists('proc_open') || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('Для конкурентной операции нужен отдельный PHP-процесс с PDO PostgreSQL.');
        }
        $script = <<<'PHP'
            putenv('APP_ENV=test');
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'test';
            require $argv[2].'/tests/bootstrap.php';
            require $argv[1];
            App\Tests\Functional\Waybills\Infrastructure\Repository\WaybillConcurrencyTest::runConcurrentWorker();
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, __FILE__, dirname(__DIR__, 5)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $params = $this->first->getParams();
            $input = array_merge([
                'database' => [
                    'driver' => 'pdo_pgsql', 'host' => $params['host'], 'port' => $params['port'] ?? 5432,
                    'dbname' => $params['dbname'], 'user' => $params['user'], 'password' => $params['password'] ?? '',
                ],
                'schema' => $this->schema, 'actor' => 'owner', 'admin' => false,
            ], $options);
            fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR)."\n");
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            $line = fgets($pipes[1]);
            if (false === $line) {
                stream_set_blocking($pipes[2], false);
                throw new \RuntimeException(sprintf('Конкурентный процесс не запустился. stdout: EOF; stderr: %s; состояние потока: %s; процесс: %s', var_export(stream_get_contents($pipes[2]), true), var_export(stream_get_meta_data($pipes[1]), true), var_export(proc_get_status($process), true)));
            }
            try {
                $ready = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                stream_set_blocking($pipes[2], false);
                throw new \RuntimeException(sprintf('Некорректное стартовое сообщение конкурентного процесса. stdout: %s; stderr: %s; состояние потока: %s; процесс: %s', var_export($line, true), var_export(stream_get_contents($pipes[2]), true), var_export(stream_get_meta_data($pipes[1]), true), var_export(proc_get_status($process), true)), previous: $exception);
            }
            if (!is_array($ready) || !is_int($ready['pid'] ?? null)) {
                stream_set_blocking($pipes[2], false);
                throw new \RuntimeException(sprintf('Стартовое сообщение не содержит PID соединения. stdout: %s; stderr: %s; процесс: %s', var_export($line, true), var_export(stream_get_contents($pipes[2]), true), var_export(proc_get_status($process), true)));
            }

            return ['process' => $process, 'pipes' => $pipes, 'pid' => $ready['pid']];
        } catch (\Throwable $exception) {
            proc_terminate($process, 9);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
            throw $exception;
        }
    }

    private function assertWorkerIsBlocked(int $workerPid, ?Connection $blocker = null): void
    {
        $blockerPid = (int) ($blocker ?? $this->first)->fetchOne('SELECT pg_backend_pid()');
        $deadline = microtime(true) + 10;
        do {
            $blocked = $this->first->fetchOne('SELECT CASE WHEN CAST(? AS integer) = ANY(pg_blocking_pids(CAST(? AS integer))) THEN 1 ELSE 0 END', [$blockerPid, $workerPid]);
            if (1 === (int) $blocked) {
                self::assertSame(1, (int) $blocked);

                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Операция второго соединения не дождалась первой транзакции.');
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>, pid: int}|null $worker
     *
     * @param-out null $worker
     *
     * @return array<string, mixed>
     */
    private function finishWorker(?array &$worker): array
    {
        self::assertNotNull($worker);
        $output = '';
        $error = '';
        $deadline = microtime(true) + 20;
        $timedOut = false;
        stream_set_blocking($worker['pipes'][1], false);
        stream_set_blocking($worker['pipes'][2], false);
        while (true) {
            $output .= stream_get_contents($worker['pipes'][1]);
            $error .= stream_get_contents($worker['pipes'][2]);
            $status = proc_get_status($worker['process']);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($worker['process'], 9);
                break;
            }
            $read = array_values(array_filter([$worker['pipes'][1], $worker['pipes'][2]], static fn ($pipe): bool => !feof($pipe)));
            if ([] === $read) {
                usleep(10000);
                continue;
            }
            $write = null;
            $except = null;
            stream_select($read, $write, $except, 0, 100000);
        }
        $output .= stream_get_contents($worker['pipes'][1]);
        $error .= stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        $closedCode = proc_close($worker['process']);
        $exitCode = $status['exitcode'] >= 0 ? $status['exitcode'] : $closedCode;
        $worker = null;
        $diagnostics = sprintf('stdout: %s; stderr: %s; код завершения: %d', var_export($output, true), var_export($error, true), $exitCode);
        self::assertFalse($timedOut, 'Конкурентный процесс не завершился. '.$diagnostics);
        self::assertSame(0, $exitCode, $diagnostics);
        try {
            $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('Некорректный результат конкурентного процесса. stdout: %s; stderr: %s; код завершения: %d', var_export($output, true), var_export($error, true), $exitCode), previous: $exception);
        }
        self::assertIsArray($result);

        return $result;
    }

    /** @param array{process: resource, pipes: array<int, resource>, pid: int}|null $worker */
    private function stopWorker(?array $worker): void
    {
        if (null === $worker || !is_resource($worker['process'])) {
            return;
        }
        proc_terminate($worker['process'], 9);
        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($worker['process']);
    }

    /** @param class-string<AbstractMigration> $migrationClass */
    private function applyMigration(string $migrationClass): void
    {
        $migration = new $migrationClass($this->first, new NullLogger());
        $migration->up(new Schema());
        $this->first->beginTransaction();
        try {
            foreach ($migration->getSql() as $query) {
                $this->first->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $this->first->commit();
        } catch (\Throwable $exception) {
            $this->first->rollBack();
            throw $exception;
        }
    }
}
