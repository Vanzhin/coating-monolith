<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Repository;

use App\Shared\Domain\Security\SystemUser;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Tests\Support\AuthenticatesActorTrait;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class LocationProfileOwnershipTest extends KernelTestCase
{
    use AuthenticatesActorTrait;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set('cache.app', new ArrayAdapter());
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE waybills_driver_profile (
                id UUID PRIMARY KEY, owner_id TEXT NOT NULL UNIQUE, driver_details JSONB NOT NULL, base_location_id UUID
            )
            SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE waybills_location (
                id UUID PRIMARY KEY, profile_id UUID NOT NULL REFERENCES waybills_driver_profile(id),
                country VARCHAR(255) NOT NULL, city VARCHAR(255) NOT NULL, city_type VARCHAR(255),
                street VARCHAR(255) NOT NULL, street_type TEXT, house VARCHAR(25) NOT NULL, enterprise VARCHAR(255),
                latitude DOUBLE PRECISION, longitude DOUBLE PRECISION,
                created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL
            )
            SQL);
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class VARCHAR(255) NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET LOCAL search_path TO pg_temp');
        $this->authenticateAsSystem();
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function test_address_creation_requires_a_profile(): void
    {
        try {
            static::getContainer()->get(LocationCatalog::class)->resolveExact($this->address('1'));
            self::fail('Адрес без профиля не должен создаваться.');
        } catch (AppException $exception) {
            self::assertStringContainsString('карточку водителя', $exception->getMessage());
        }

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM waybills_location'));
    }

    public function test_address_belongs_to_profile_and_search_is_scoped_to_its_owner(): void
    {
        $own = $this->profile(SystemUser::ID);
        $other = $this->profile('other-owner');
        $this->em->persist($own);
        $this->em->persist($other);
        $this->em->flush();
        $this->em->persist(new CatalogLocation(Uuid::v7(), $other, $this->address('2'), new \DateTimeImmutable()));
        $this->em->flush();

        $created = static::getContainer()->get(LocationCatalog::class)->resolveExact($this->address('1'));
        $this->em->clear();
        $repository = static::getContainer()->get(LocationRepositoryInterface::class);
        $location = $repository->findOneById((string) $created->id);

        self::assertTrue($location->isOwnedBy(SystemUser::ID));
        self::assertFalse($location->isOwnedBy('other-owner'));
        self::assertSame($own->getId(), $this->em->getConnection()->fetchOne('SELECT profile_id FROM waybills_location WHERE id = ?', [(string) $created->id]));
        $result = $repository->findByFilter(new LocationFilter(ownerId: SystemUser::ID));
        self::assertSame(1, $result->total);
        self::assertSame((string) $created->id, $result->items[0]->getId());
    }

    public function test_another_profiles_address_cannot_be_selected_even_by_manager(): void
    {
        $own = $this->profile(SystemUser::ID);
        $other = $this->profile('other-owner');
        $this->em->persist($own);
        $this->em->persist($other);
        $this->em->flush();
        $id = Uuid::v7();
        $this->em->persist(new CatalogLocation($id, $other, $this->address('2'), new \DateTimeImmutable()));
        $this->em->flush();

        $this->expectException(ForbiddenException::class);
        static::getContainer()->get(LocationCatalog::class)->resolveExact(Location::reference($id));
    }

    private function profile(string $owner): DriverProfile
    {
        $details = new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');

        return new DriverProfile(Uuid::v7(), $owner, $details);
    }

    private function address(string $house): Location
    {
        return new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', $house);
    }
}
