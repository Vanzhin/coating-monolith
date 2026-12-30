<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Application\UseCase;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Aggregate\ValueObject\Email;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\Security\AuthUserInterface;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000002;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261224000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261230000000;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Tests\Support\AuthenticatesActorTrait;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\ChangeDriverBase\ChangeDriverBaseCommand;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommandResult;
use App\Waybills\Application\UseCase\Command\DeleteDriverDestination\DeleteDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverDestination\UpdateDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommand;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQuery;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQueryResult;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

final class DriverProfileUseCasesTest extends KernelTestCase
{
    use AuthenticatesActorTrait;

    private EntityManagerInterface $em;
    private CommandBusInterface $commands;
    private QueryBusInterface $queries;
    private DriverProfileRepositoryInterface $profiles;
    private LocationCatalog $locations;
    private string $owner;
    private string $otherOwner;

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
        foreach ([Version20261121000000::class, Version20261121000002::class, Version20261122000000::class, Version20261224000000::class, Version20261230000000::class] as $migrationClass) {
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
        $this->commands = $container->get(CommandBusInterface::class);
        $this->queries = $container->get(QueryBusInterface::class);
        $this->profiles = $container->get(DriverProfileRepositoryInterface::class);
        $this->locations = $container->get(LocationCatalog::class);
        $this->owner = (string) Uuid::v7();
        $this->otherOwner = (string) Uuid::v7();
        $this->authenticateAs($this->owner);
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            $this->em->getConnection()->close();
        }
        parent::tearDown();
    }

    public function test_create_query_refresh_and_update_round_trip(): void
    {
        $result = $this->create();
        $this->em->clear();
        $profile = $this->profiles->findOneById($result->id);
        self::assertNotNull($profile);
        $this->em->refresh($profile);
        self::assertSame($this->owner, $profile->getOwnerId());
        self::assertSame('2020-02-01T12:34:56.123456+03:00', $profile->getDriverDetails()->licenseIssuedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('Водитель', $profile->getDriverDetails()->fullName->lastName->value);
        self::assertSame('1234567890', $profile->getDriverDetails()->licenseNumber->value());
        self::assertSame('11223344595', $profile->getDriverDetails()->snils->value());
        self::assertSame('Россия, г. База, Транспортная, 1', $profile->getBase()->name);
        self::assertSame(10, $profile->getDestinations()[0]->distance);
        self::assertSame('Предприятие', $profile->getDestinations()[0]->enterprise);

        $query = $this->queries->execute(new GetOwnDriverProfileQuery());
        self::assertInstanceOf(GetOwnDriverProfileQueryResult::class, $query);
        self::assertSame($result->id, $query->id);
        self::assertSame('Россия, г. Клиент, Транспортная, 1', $query->routeSettings?->destinations()[0]->location->name);

        // Новая база была старым направлением, а старая база становится направлением.
        $destinationId = $profile->getDestinations()[0]->location->id;
        $this->commands->execute(new DeleteDriverDestinationCommand(0, locationId: $destinationId));
        $this->commands->execute(new ChangeDriverBaseCommand($this->location('Клиент')));
        $this->commands->execute(new AddDriverDestinationCommand(new Destination($this->location('База'), 7)));
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Новое имя')));
        $this->em->clear();
        $updated = $this->profiles->findOneById($result->id);
        self::assertNotNull($updated);
        self::assertSame('Новое имя', $updated->getDriverDetails()->fullName->lastName->value);
        self::assertSame('Россия, г. Клиент, Транспортная, 1', $updated->getBase()->name);
        self::assertSame('Россия, г. База, Транспортная, 1', $updated->getDestinations()[0]->location->name);
        self::assertSame(7, $updated->getDestinations()[0]->distance);
    }

    public function test_other_user_is_forbidden_and_sees_only_own_profile_manager_can_edit(): void
    {
        $result = $this->create();
        $this->authenticateAs($this->otherOwner);
        $query = $this->queries->execute(new GetOwnDriverProfileQuery());
        self::assertInstanceOf(GetOwnDriverProfileQueryResult::class, $query);
        self::assertNull($query->id);
        try {
            $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Чужой')));
            self::fail('Редактирование чужой карточки должно быть запрещено.');
        } catch (ForbiddenException) {
        }
        $this->authenticateAs((string) Uuid::v7(), ['ROLE_ADMIN']);
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Менеджер')));
        $this->em->clear();
        $profile = $this->profiles->findOneById($result->id);
        self::assertNotNull($profile);
        self::assertSame($this->owner, $profile->getOwnerId());
        self::assertSame('Менеджер', $profile->getDriverDetails()->fullName->lastName->value);
        $this->authenticateAsSystem();
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Система')));
        $this->em->clear();
        self::assertSame('Система', $this->profiles->findOneById($result->id)?->getDriverDetails()->fullName->lastName->value);
    }

    public function test_second_profile_is_rejected_by_database(): void
    {
        $this->create();
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Карточка водителя для этого пользователя уже существует.');
        $this->create();
    }

    public function test_different_owners_can_create_profiles_without_a_vehicle(): void
    {
        $first = $this->create();
        $this->authenticateAs($this->otherOwner);
        $second = $this->create();
        $this->em->clear();
        $query = $this->queries->execute(new GetOwnDriverProfileQuery());
        self::assertInstanceOf(GetOwnDriverProfileQueryResult::class, $query);
        self::assertSame($second->id, $query->id);
        self::assertNotSame($first->id, $second->id);
        self::assertSame($this->otherOwner, $this->profiles->findOneById($second->id)?->getOwnerId());
    }

    public function test_update_without_vehicle_preserves_owner(): void
    {
        $result = $this->create();
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Изменено')));
        $this->em->clear();
        $profile = $this->profiles->findOneById($result->id);
        self::assertNotNull($profile);
        self::assertSame('Изменено', $profile->getDriverDetails()->fullName->lastName->value);
        self::assertSame($this->owner, $profile->getOwnerId());
    }

    public function test_create_without_vehicle_persists_route(): void
    {
        $result = $this->create();
        $this->em->clear();
        self::assertSame('Россия, г. База, Транспортная, 1', $this->profiles->findOneById($result->id)?->getBase()->name);
    }

    public function test_profile_can_be_saved_without_a_vehicle(): void
    {
        $profile = new DriverProfile(Uuid::v7(), $this->owner, $this->details());
        $this->profiles->add($profile);
        $this->em->clear();
        self::assertSame($this->owner, $this->profiles->findOneById($profile->getId())?->getOwnerId());
    }

    public function test_last_profile_save_wins_without_route_signature(): void
    {
        $result = $this->create();
        $id = Uuid::fromString($result->id);
        $destination = $this->profiles->findOneById($result->id)->getDestinations()[0];
        $this->commands->execute(new UpdateDriverDestinationCommand(0, new Destination($destination->location, 44), originalLocationId: $destination->location->id));
        $this->commands->execute(new UpdateDriverProfileCommand($id, $this->details('Первый')));
        $this->commands->execute(new UpdateDriverProfileCommand($id, $this->details('Последний')));
        $this->em->clear();
        $stored = $this->profiles->findOneById($result->id);
        self::assertSame('Последний', $stored->getDriverDetails()->fullName->lastName->value);
        self::assertSame(44, $stored->getDestinations()[0]->distance);
    }

    public function test_locked_profile_is_refreshed_before_update(): void
    {
        $result = $this->create();
        $profile = $this->profiles->findOneById($result->id);
        self::assertSame(10, $profile->getDestinations()[0]->distance);
        $this->em->getConnection()->executeStatement('UPDATE waybills_driver_destination SET distance = 99 WHERE location_id IN (SELECT id FROM waybills_location WHERE profile_id = ?)', [$result->id]);

        $distance = $this->profiles->withLocked($result->id, static fn (?DriverProfile $locked): int => $locked->getDestinations()[0]->distance);
        self::assertSame(99, $distance);
    }

    public function test_stale_profile_save_keeps_current_catalog_location(): void
    {
        $result = $this->create();
        $route = $this->profiles->findOneById($result->id)->getRouteSettings();
        $repository = static::getContainer()->get(LocationRepositoryInterface::class);
        $location = $repository->findOneById((string) $route->destinations()[0]->location->id);
        $changed = Location::fromArray([...$location->snapshot()->jsonSerialize(), 'street' => 'Обновлённая']);
        $location->change($changed, new \DateTimeImmutable());
        $repository->add($location);
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Последний')));
        $this->em->clear();
        $stored = $this->profiles->findOneById($result->id);
        self::assertSame('Последний', $stored->getDriverDetails()->fullName->lastName->value);
        self::assertSame('Обновлённая', $this->locations->actualizeSettings($stored->getRouteSettings())->destinations()[0]->location->street);
    }

    public function test_destination_update_and_delete_resolve_id_after_reorder(): void
    {
        $result = $this->create();
        $this->commands->execute(new AddDriverDestinationCommand(new Destination($this->location('Другой'), 20)));
        $this->em->clear();
        $profile = $this->profiles->findOneById($result->id);
        [$first, $second] = $profile->getDestinations();
        $this->commands->execute(new UpdateDriverDestinationCommand(0, new Destination($second->location, 44), originalLocationId: $second->location->id));
        $this->em->clear();
        $destinations = $this->profiles->findOneById($result->id)->getDestinations();
        self::assertSame($first->distance, $destinations[0]->distance);
        self::assertSame(44, $destinations[1]->distance);
        $this->commands->execute(new DeleteDriverDestinationCommand(0, locationId: $second->location->id));
        $this->em->clear();
        $destinations = $this->profiles->findOneById($result->id)->getDestinations();
        self::assertCount(1, $destinations);
        self::assertTrue($first->location->id->equals($destinations[0]->location->id));
    }

    public function test_destination_mutations_reject_missing_and_ambiguous_id(): void
    {
        $result = $this->create();
        $profile = $this->profiles->findOneById($result->id);
        $destination = $profile->getDestinations()[0];
        $this->em->getConnection()->executeStatement('INSERT INTO waybills_driver_destination (id, location_id, distance) VALUES (?, ?, ?)', [(string) Uuid::v7(), (string) $destination->location->id, 30]);
        foreach ([null, Uuid::v7(), $destination->location->id] as $id) {
            foreach (['update', 'delete'] as $operation) {
                try {
                    $command = 'update' === $operation
                        ? new UpdateDriverDestinationCommand(0, new Destination($destination->location, 99), originalLocationId: $id)
                        : new DeleteDriverDestinationCommand(0, locationId: $id);
                    $this->commands->execute($command);
                    self::fail('Неоднозначное или отсутствующее направление нельзя изменить.');
                } catch (AppException) {
                }
                $this->em->clear();
                $stored = $this->profiles->findOneById($result->id)->getDestinations();
                $distances = array_map(static fn (Destination $item): int => $item->distance, $stored);
                sort($distances);
                self::assertSame([10, 30], $distances);
            }
        }
    }

    private function create(): CreateDriverProfileCommandResult
    {
        $result = $this->commands->execute(new CreateDriverProfileCommand($this->details()));
        self::assertInstanceOf(CreateDriverProfileCommandResult::class, $result);
        $this->commands->execute(new ChangeDriverBaseCommand($this->location('База')));
        $this->commands->execute(new AddDriverDestinationCommand(new Destination($this->location('Клиент'), 10, 'Предприятие')));

        return $result;
    }

    private function details(string $name = 'Водитель'): DriverDetails
    {
        return new DriverDetails(FullName::of($name, 'Иван'), '1234567890', new \DateTimeImmutable('2020-02-01T12:34:56.123456+03:00'), '11223344595');
    }

    private function location(string $city): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), 'Транспортная', '1');
    }

    /** @param list<string> $roles */
    private function authenticateAs(string $id, array $roles = ['ROLE_USER']): void
    {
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
