<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Repository;

use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class DriverProfileRollbackTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            $this->em->getConnection()->close();
        }
        parent::tearDown();
    }

    #[DataProvider('lockModes')]
    public function test_rollback_clears_flushed_objects_and_allows_retry(bool $byOwner): void
    {
        self::bootKernel();
        static::getContainer()->set(CachedAuditPolicy::class, new CachedAuditPolicy(static::getContainer()->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $em = $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);

        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE waybills_driver_profile (id UUID PRIMARY KEY, owner_id TEXT NOT NULL UNIQUE, driver_details JSONB NOT NULL, base_location_id UUID)');
        $connection->executeStatement('CREATE TEMPORARY TABLE waybills_location (id UUID PRIMARY KEY, profile_id UUID NOT NULL REFERENCES waybills_driver_profile(id), country TEXT NOT NULL, city TEXT NOT NULL, city_type TEXT, street_type TEXT, street TEXT NOT NULL, house TEXT NOT NULL, enterprise TEXT, latitude DOUBLE PRECISION, longitude DOUBLE PRECISION, created_at TIMESTAMPTZ NOT NULL, updated_at TIMESTAMPTZ NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE waybills_driver_destination (id UUID PRIMARY KEY, location_id UUID NOT NULL REFERENCES waybills_location(id), distance INTEGER NOT NULL CHECK (distance > 0))');

        $repository = static::getContainer()->get(DriverProfileRepositoryInterface::class);
        $id = Uuid::v7();
        $owner = (string) Uuid::v7();
        $base = $this->address('1');
        $profile = new DriverProfile($id, $owner, $this->details('Прежняя'));
        $location = new CatalogLocation(Uuid::v7(), $profile, $base, new \DateTimeImmutable());
        $em->persist($profile);
        $em->persist($location);
        $em->flush();
        $profile->changeBase($location);
        $em->flush();
        $locationId = $location->getId();
        $failure = new AppException('Проверка второй точки');

        try {
            $this->locked($repository, $byOwner, (string) $id, $owner, function (DriverProfile $locked) use ($em, $location, $failure): void {
                $locked->changeDriverDetails($this->details('Отклонено'));
                $location->change($this->address('2'), new \DateTimeImmutable());
                $em->flush();
                self::assertSame('2', $em->getConnection()->fetchOne('SELECT house FROM waybills_location WHERE id = ?', [$location->getId()]));
                throw $failure;
            });
            self::fail('Ожидался отказ.');
        } catch (AppException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertTrue($em->isOpen());
        $reloaded = $repository->findOneById((string) $id);
        $reloadedLocation = $em->find(CatalogLocation::class, $locationId);
        self::assertNotSame($profile, $reloaded);
        self::assertNotSame($location, $reloadedLocation);
        self::assertSame('Прежняя', $reloaded?->getDriverDetails()->fullName->lastName->value);
        self::assertSame('1', $reloadedLocation?->snapshot()->house);
        self::assertSame($locationId, (string) $reloaded?->getBase()?->id);
        self::assertSame('1', $reloaded?->getBase()?->house);

        $this->locked($repository, $byOwner, (string) $id, $owner, function (DriverProfile $locked): void {
            $locked->changeDriverDetails($this->details('Повтор'));
        });
        self::assertSame('1', $connection->fetchOne('SELECT house FROM waybills_location WHERE id = ?', [$locationId]));
        $em->clear();
        $retried = $repository->findOneById((string) $id);
        self::assertSame('Повтор', $retried?->getDriverDetails()->fullName->lastName->value);
        self::assertSame($locationId, (string) $retried?->getBase()?->id);
        self::assertSame('1', $retried?->getBase()?->house);
    }

    /** @return iterable<string, array{bool}> */
    public static function lockModes(): iterable
    {
        yield 'по id' => [false];
        yield 'по владельцу' => [true];
    }

    private function locked(DriverProfileRepositoryInterface $repository, bool $byOwner, string $id, string $owner, callable $operation): mixed
    {
        return $byOwner ? $repository->withLockedOwner($owner, $operation) : $repository->withLocked($id, $operation);
    }

    private function address(string $house): Location
    {
        return new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', $house);
    }

    private function details(string $lastName): DriverDetails
    {
        return new DriverDetails(FullName::of($lastName, 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');
    }
}
