<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Repository;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Security\SystemUser;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Tests\Support\AuthenticatesActorTrait;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommandHandler;
use App\Waybills\Application\UseCase\Command\ChangeDriverBase\ChangeDriverBaseCommand;
use App\Waybills\Application\UseCase\Command\ChangeDriverBase\ChangeDriverBaseCommandHandler;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommandHandler;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommandHandler;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class DriverProfileLocationsRepositoryTest extends KernelTestCase
{
    use AuthenticatesActorTrait;

    private EntityManagerInterface $em;
    private DriverProfileRepositoryInterface $profiles;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set('cache.app', new ArrayAdapter());
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE waybills_driver_profile (
                id UUID PRIMARY KEY, owner_id TEXT NOT NULL UNIQUE, driver_details JSONB NOT NULL,
                base_location_id UUID
            )
            SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE waybills_location (
                id UUID PRIMARY KEY, profile_id UUID NOT NULL REFERENCES waybills_driver_profile(id), country VARCHAR(255) NOT NULL,
                city VARCHAR(255) NOT NULL, city_type VARCHAR(255), street VARCHAR(255) NOT NULL,
                street_type TEXT, house VARCHAR(25) NOT NULL, enterprise VARCHAR(255), latitude DOUBLE PRECISION,
                longitude DOUBLE PRECISION, created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL
            )
            SQL);
        $connection->executeStatement('ALTER TABLE waybills_driver_profile ADD FOREIGN KEY (base_location_id) REFERENCES waybills_location(id)');
        $connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE waybills_driver_destination (
                id UUID PRIMARY KEY, location_id UUID NOT NULL REFERENCES waybills_location(id), distance INTEGER NOT NULL CHECK (distance > 0)
            )
            SQL);
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class VARCHAR(255) NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET LOCAL search_path TO pg_temp');
        $this->profiles = static::getContainer()->get(DriverProfileRepositoryInterface::class);
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function test_saves_and_loads_addresses_as_references(): void
    {
        $owner = (string) Uuid::v7();
        $profileId = Uuid::v7();
        $profile = new DriverProfile($profileId, $owner, $this->details());
        $this->profiles->add($profile);
        $location = new CatalogLocation(Uuid::v7(), $profile, $this->address('1'), new \DateTimeImmutable());
        $base = new CatalogLocation(Uuid::v7(), $profile, $this->address('2'), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->persist($base);
        $this->em->flush();

        $profile->addDestination($location, new PositiveNumber(12));
        $this->profiles->add($profile);
        $rowId = $this->em->getConnection()->fetchOne('SELECT id FROM waybills_driver_destination');
        $this->em->clear();

        $profile = $this->profiles->findOneById((string) $profileId);
        self::assertNotNull($profile);
        self::assertNull($profile->getBase());
        self::assertSame('1', $profile->getDestinations()[0]->location->house);
        self::assertSame(12, $profile->getDestinations()[0]->distance);

        $profile->changeBase($this->em->find(CatalogLocation::class, $base->getId()));
        $profile->changeDestination(Uuid::fromString($location->getId()), $this->em->find(CatalogLocation::class, $location->getId()), new PositiveNumber(24));
        $this->profiles->add($profile);
        self::assertSame($rowId, $this->em->getConnection()->fetchOne('SELECT id FROM waybills_driver_destination'));
        $this->em->clear();

        $reloaded = $this->profiles->findOneById((string) $profileId);
        self::assertSame('2', $reloaded->getBase()->house);
        self::assertSame(24, $reloaded->getDestinations()[0]->distance);
    }

    public function test_new_location_and_direction_are_rolled_back_together(): void
    {
        $owner = (string) Uuid::v7();
        $profile = new DriverProfile(Uuid::v7(), $owner, $this->details());
        $this->profiles->add($profile);
        $locationId = Uuid::v7();

        $caught = null;
        try {
            $this->profiles->withLockedOwner($owner, function (?DriverProfile $locked) use ($locationId): void {
                self::assertNotNull($locked);
                $location = new CatalogLocation($locationId, $locked, $this->address('1'), new \DateTimeImmutable());
                $this->em->persist($location);
                $this->em->flush();
                $locked->addDestination($location, new PositiveNumber(12));
                $this->profiles->add($locked);
                throw new AppException('Отмена сохранения');
            });
        } catch (AppException $exception) {
            $caught = $exception;
        }
        self::assertInstanceOf(AppException::class, $caught, 'Ожидался откат транзакции.');
        self::assertSame('Отмена сохранения', $caught->getMessage());

        $connection = $this->em->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_location WHERE id = ?', [(string) $locationId]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
    }

    public function test_handler_creates_location_and_direction_without_base(): void
    {
        $this->authenticateAsSystem();
        $profileId = Uuid::v7();
        $this->profiles->add(new DriverProfile($profileId, SystemUser::ID, $this->details()));

        $handler = static::getContainer()->get(AddDriverDestinationCommandHandler::class);
        $handler(new AddDriverDestinationCommand(new Destination($this->address('1'), 12)));
        $handler(new AddDriverDestinationCommand(new Destination($this->address('2'), 24)));
        $this->em->clear();

        $profile = $this->profiles->findOneById((string) $profileId);
        self::assertNotNull($profile);
        self::assertNull($profile->getBase());
        $byHouse = [];
        foreach ($profile->getDestinations() as $destination) {
            $byHouse[$destination->location->house] = $destination->distance;
        }
        ksort($byHouse);
        self::assertSame(['1' => 12, '2' => 24], $byHouse);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location'));
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
    }

    public function test_handler_rolls_back_new_location_when_direction_insert_fails(): void
    {
        $this->authenticateAsSystem();
        $this->profiles->add(new DriverProfile(Uuid::v7(), SystemUser::ID, $this->details()));
        $this->em->getConnection()->executeStatement('ALTER TABLE waybills_driver_destination ADD CONSTRAINT reject_distance CHECK (distance <> 99)');

        try {
            $handler = static::getContainer()->get(AddDriverDestinationCommandHandler::class);
            $handler(new AddDriverDestinationCommand(new Destination($this->address('1'), 99)));
            self::fail('Ошибка записи направления должна откатить транзакцию.');
        } catch (DriverException) {
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location'));
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        }
    }

    public function test_profile_base_and_destinations_are_saved_independently(): void
    {
        $this->authenticateAsSystem();
        $create = static::getContainer()->get(CreateDriverProfileCommandHandler::class);
        $created = $create(new CreateDriverProfileCommand($this->details()));
        $profile = $this->profiles->findOneById($created->id);
        self::assertNotNull($profile);
        self::assertNull($profile->getBase());
        self::assertSame([], $profile->getDestinations());

        $add = static::getContainer()->get(AddDriverDestinationCommandHandler::class);
        $add(new AddDriverDestinationCommand(new Destination($this->address('1'), 12)));
        $base = static::getContainer()->get(ChangeDriverBaseCommandHandler::class);
        $base(new ChangeDriverBaseCommand($this->address('2')));
        $update = static::getContainer()->get(UpdateDriverProfileCommandHandler::class);
        $update(new UpdateDriverProfileCommand(Uuid::fromString($created->id), $this->details()));
        $this->em->clear();

        $profile = $this->profiles->findOneById($created->id);
        self::assertSame('2', $profile->getBase()->house);
        self::assertSame('1', $profile->getDestinations()[0]->location->house);
        self::assertSame(12, $profile->getDestinations()[0]->distance);
    }

    public function test_base_can_be_set_to_an_existing_location(): void
    {
        $this->authenticateAsSystem();
        $profileId = Uuid::v7();
        $profile = new DriverProfile($profileId, SystemUser::ID, $this->details());
        $this->profiles->add($profile);
        $locationId = Uuid::v7();
        $this->em->persist(new CatalogLocation($locationId, $profile, $this->address('2'), new \DateTimeImmutable()));
        $this->em->flush();

        $handler = static::getContainer()->get(ChangeDriverBaseCommandHandler::class);
        $handler(new ChangeDriverBaseCommand(Location::reference($locationId)));
        $handler(new ChangeDriverBaseCommand(Location::reference($locationId)));
        $this->em->clear();

        self::assertSame((string) $locationId, (string) $this->profiles->findOneById((string) $profileId)->getBase()->id);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location'));
    }

    public function test_base_cannot_be_an_existing_destination(): void
    {
        $this->authenticateAsSystem();
        $profileId = Uuid::v7();
        $this->profiles->add(new DriverProfile($profileId, SystemUser::ID, $this->details()));
        $add = static::getContainer()->get(AddDriverDestinationCommandHandler::class);
        $add(new AddDriverDestinationCommand(new Destination($this->address('1'), 12)));

        try {
            $handler = static::getContainer()->get(ChangeDriverBaseCommandHandler::class);
            $handler(new ChangeDriverBaseCommand($this->address('1')));
            self::fail('База не должна совпадать с направлением.');
        } catch (AppException $exception) {
            self::assertStringContainsString('совпадать', $exception->getMessage());
        }

        $this->em->clear();
        self::assertNull($this->profiles->findOneById((string) $profileId)->getBase());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location'));
    }

    public function test_lock_refreshes_the_same_location_instance(): void
    {
        $profile = new DriverProfile(Uuid::v7(), (string) Uuid::v7(), $this->details());
        $this->profiles->add($profile);
        $location = new CatalogLocation(Uuid::v7(), $profile, $this->address('1'), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE waybills_location SET house = ? WHERE id = ?', ['2', $location->getId()]);

        $locations = static::getContainer()->get(LocationRepositoryInterface::class);
        $locked = $locations->findOneById($location->getId(), forUpdate: true);

        self::assertSame($location, $locked);
        self::assertSame('2', $locked->snapshot()->house);
    }

    public function test_lock_does_not_discard_unsaved_location_changes(): void
    {
        $profile = new DriverProfile(Uuid::v7(), (string) Uuid::v7(), $this->details());
        $this->profiles->add($profile);
        $location = new CatalogLocation(Uuid::v7(), $profile, $this->address('1'), new \DateTimeImmutable());
        $this->em->persist($location);
        $this->em->flush();
        $location->change($this->address('2'), new \DateTimeImmutable());

        try {
            static::getContainer()->get(LocationRepositoryInterface::class)->findOneById($location->getId(), forUpdate: true);
            self::fail('Несохранённые изменения не должны быть потеряны.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('несохранёнными изменениями', $exception->getMessage());
            self::assertSame('2', $location->snapshot()->house);
            self::assertTrue($this->em->contains($location));
        }
    }

    public function test_profile_lock_reloads_current_destination_distance(): void
    {
        $this->authenticateAsSystem();
        $profileId = Uuid::v7();
        $this->profiles->add(new DriverProfile($profileId, SystemUser::ID, $this->details()));
        $handler = static::getContainer()->get(AddDriverDestinationCommandHandler::class);
        $handler(new AddDriverDestinationCommand(new Destination($this->address('1'), 12)));
        $profile = $this->profiles->findOneById((string) $profileId);
        self::assertSame(12, $profile->getDestinations()[0]->distance);
        $this->em->getConnection()->executeStatement('UPDATE waybills_driver_destination SET distance = 99 WHERE location_id IN (SELECT id FROM waybills_location WHERE profile_id = ?)', [(string) $profileId]);

        $distance = $this->profiles->withLocked((string) $profileId, static fn (?DriverProfile $locked): int => $locked->getDestinations()[0]->distance);

        self::assertSame(99, $distance);
    }

    public function test_owner_lock_reloads_added_and_removed_locations_and_destinations(): void
    {
        $this->authenticateAsSystem();
        $profileId = Uuid::v7();
        $this->profiles->add(new DriverProfile($profileId, SystemUser::ID, $this->details()));
        static::getContainer()->get(AddDriverDestinationCommandHandler::class)(new AddDriverDestinationCommand(new Destination($this->address('1'), 12)));
        $profile = $this->profiles->findOneById((string) $profileId);
        self::assertSame('1', $profile->getDestinations()[0]->location->house);

        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM waybills_driver_destination');
        $connection->executeStatement('DELETE FROM waybills_location WHERE profile_id = ?', [(string) $profileId]);
        $locationId = Uuid::v7();
        $connection->executeStatement(<<<'SQL'
            INSERT INTO waybills_location (id, profile_id, country, city, street, house, created_at, updated_at)
            VALUES (?, ?, 'Россия', 'Москва', 'Ленина', '2', now(), now())
            SQL, [(string) $locationId, (string) $profileId]);
        $connection->executeStatement('INSERT INTO waybills_driver_destination (id, location_id, distance) VALUES (?, ?, ?)', [(string) Uuid::v7(), (string) $locationId, 24]);

        $destinations = $this->profiles->withLockedOwner(SystemUser::ID, static fn (?DriverProfile $locked): array => $locked->getDestinations());

        self::assertCount(1, $destinations);
        self::assertSame('2', $destinations[0]->location->house);
        self::assertSame(24, $destinations[0]->distance);
    }

    public function test_profile_lock_reloads_empty_destinations(): void
    {
        $this->authenticateAsSystem();
        $profileId = Uuid::v7();
        $this->profiles->add(new DriverProfile($profileId, SystemUser::ID, $this->details()));
        static::getContainer()->get(AddDriverDestinationCommandHandler::class)(new AddDriverDestinationCommand(new Destination($this->address('1'), 12)));
        $profile = $this->profiles->findOneById((string) $profileId);
        self::assertCount(1, $profile->getDestinations());
        $this->em->getConnection()->executeStatement('DELETE FROM waybills_driver_destination');

        $destinations = $this->profiles->withLocked((string) $profileId, static fn (?DriverProfile $locked): array => $locked->getDestinations());

        self::assertSame([], $destinations);
    }

    private function address(string $house): Location
    {
        return new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', $house);
    }

    private function details(): DriverDetails
    {
        return new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');
    }
}
