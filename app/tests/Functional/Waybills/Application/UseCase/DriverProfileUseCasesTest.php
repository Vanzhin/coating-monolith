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
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Tests\Support\AuthenticatesActorTrait;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommandResult;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommand;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQuery;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQueryResult;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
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
    private RouteSnapshotSigner $signer;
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
        foreach ([Version20261121000000::class, Version20261121000002::class, Version20261122000000::class, Version20261224000000::class] as $migrationClass) {
            $migration = new $migrationClass($connection, new NullLogger());
            $migration->up(new Schema());
            $connection->transactional(function () use ($migration, $connection): void {
                foreach ($migration->getSql() as $query) {
                    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                    $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                    $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
                }
            });
        }
        $this->commands = $container->get(CommandBusInterface::class);
        $this->queries = $container->get(QueryBusInterface::class);
        $this->profiles = $container->get(DriverProfileRepositoryInterface::class);
        $this->signer = $container->get(RouteSnapshotSigner::class);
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
        $route = new RouteSettings($this->location('Клиент'), new Destination($this->location('База'), 7));
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Новое имя'), $route, $this->signature($result->id)));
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
            $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Чужой'), $this->route(), $this->signature($result->id)));
            self::fail('Редактирование чужой карточки должно быть запрещено.');
        } catch (ForbiddenException) {
        }
        $this->authenticateAs((string) Uuid::v7(), ['ROLE_ADMIN']);
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Менеджер'), $this->route(), $this->signature($result->id)));
        $this->em->clear();
        $profile = $this->profiles->findOneById($result->id);
        self::assertNotNull($profile);
        self::assertSame($this->owner, $profile->getOwnerId());
        self::assertSame('Менеджер', $profile->getDriverDetails()->fullName->lastName->value);
        $this->authenticateAsSystem();
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Система'), $this->route(), $this->signature($result->id)));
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
        $this->commands->execute(new UpdateDriverProfileCommand(Uuid::fromString($result->id), $this->details('Изменено'), $this->route(), $this->signature($result->id)));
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
        $route = $this->route();
        $profile = new DriverProfile(Uuid::v7(), $this->owner, $this->details(), $route->base, ...$route->destinations());
        $this->profiles->add($profile);
        $this->em->clear();
        self::assertSame($this->owner, $this->profiles->findOneById($profile->getId())?->getOwnerId());
    }

    private function create(): CreateDriverProfileCommandResult
    {
        $result = $this->commands->execute(new CreateDriverProfileCommand($this->details(), $this->route()));
        self::assertInstanceOf(CreateDriverProfileCommandResult::class, $result);

        return $result;
    }

    private function signature(string $id): string
    {
        $this->em->clear();
        $profile = $this->profiles->findOneById($id);
        self::assertNotNull($profile);

        return $this->signer->sign($id, $this->locations->actualizeSettings($profile->getRouteSettings()));
    }

    private function details(string $name = 'Водитель'): DriverDetails
    {
        return new DriverDetails(FullName::of($name, 'Иван'), '1234567890', new \DateTimeImmutable('2020-02-01T12:34:56.123456+03:00'), '11223344595');
    }

    private function route(): RouteSettings
    {
        return new RouteSettings($this->location('База'), new Destination($this->location('Клиент'), 10, 'Предприятие'));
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
