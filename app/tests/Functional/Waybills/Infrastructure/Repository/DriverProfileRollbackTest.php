<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Repository;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000002;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DriverProfileRollbackTest extends KernelTestCase
{
    #[DataProvider('lockModes')]
    public function test_rollback_clears_flushed_objects_and_allows_retry(bool $byOwner): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);

        foreach ([Version20261121000002::class, Version20261122000000::class] as $migrationClass) {
            $migration = new $migrationClass($connection, new NullLogger());
            $migration->up(new Schema());
            $sql = $migration->getSql()[0];
            $connection->executeStatement(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql->getStatement()));
        }
        $connection->executeStatement('ALTER TABLE pg_temp.waybills_location ADD COLUMN street_type TEXT');

        $repository = static::getContainer()->get(DriverProfileRepositoryInterface::class);
        $id = Uuid::v7();
        $owner = (string) Uuid::v7();
        $base = $this->address('1');
        $profile = new DriverProfile($id, $owner, $this->details('Прежняя'), $base);
        $location = new CatalogLocation(Uuid::v7(), $owner, $base, new \DateTimeImmutable());
        $em->persist($profile);
        $em->persist($location);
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

        $this->locked($repository, $byOwner, (string) $id, $owner, function (DriverProfile $locked): void {
            $locked->changeDriverDetails($this->details('Повтор'));
        });
        self::assertSame('1', $connection->fetchOne('SELECT house FROM waybills_location WHERE id = ?', [$locationId]));
        $em->clear();
        self::assertSame('Повтор', $repository->findOneById((string) $id)?->getDriverDetails()->fullName->lastName->value);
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
