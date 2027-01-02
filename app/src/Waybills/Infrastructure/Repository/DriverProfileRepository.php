<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Repository;

use App\Shared\Domain\Repository\PaginationResult;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDestination;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\ProfileFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DriverProfile> */
final class DriverProfileRepository extends ServiceEntityRepository implements DriverProfileRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DriverProfile::class);
    }

    public function findOneById(string $id): ?DriverProfile
    {
        return $this->findOneBy(['id' => $id]);
    }

    public function withLocked(string $id, callable $operation): mixed
    {
        return $this->lockedTransaction(function () use ($id, $operation): mixed {
            $profile = $this->createQueryBuilder('p')
                ->where('p.id = :id')
                ->setParameter('id', $id)
                ->getQuery()
                ->setHint(Query::HINT_REFRESH, true)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();

            $this->refreshLocations($profile);

            return $operation($profile);
        });
    }

    public function withLockedOwner(string $ownerId, callable $operation): mixed
    {
        return $this->lockedTransaction(function () use ($ownerId, $operation): mixed {
            $profile = $this->createQueryBuilder('p')
                ->where('p.ownerId = :ownerId')
                ->setParameter('ownerId', $ownerId)
                ->getQuery()
                ->setHint(Query::HINT_REFRESH, true)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();

            $this->refreshLocations($profile);

            return $operation($profile);
        });
    }

    private function refreshLocations(?DriverProfile $profile): void
    {
        if (null === $profile) {
            return;
        }

        $this->createQueryBuilder('p')
            ->addSelect('location')
            ->leftJoin('p.locations', 'location')
            ->where('p.id = :id')
            ->setParameter('id', $profile->getId())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        $this->getEntityManager()->createQueryBuilder()
            ->select('destination')
            ->from(DriverDestination::class, 'destination')
            ->join('destination.location', 'location')
            ->where('location.profile = :profile')
            ->setParameter('profile', $profile)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Транзакция с блокировкой строки профиля. В отличие от wrapInTransaction не
     * закрывает EntityManager при доменном отказе — отказ можно показать и
     * повторить в том же запросе.
     */
    private function lockedTransaction(callable $operation): mixed
    {
        $manager = $this->getEntityManager();
        $connection = $manager->getConnection();
        $connection->beginTransaction();
        try {
            $result = $operation();
            $manager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($manager->isOpen()) {
                // После rollback UnitOfWork не знает, что ранее выполненный flush отменён.
                $manager->clear();
            }
            throw $exception;
        }
    }

    public function findByFilter(ProfileFilter $filter): PaginationResult
    {
        $qb = $this->createQueryBuilder('p')->orderBy('p.id', 'ASC');
        if (null !== $filter->ownerId) {
            $qb->andWhere('p.ownerId = :ownerId')->setParameter('ownerId', $filter->ownerId);
        }
        if (null !== $filter->pager) {
            $qb->setFirstResult($filter->pager->getOffset())->setMaxResults($filter->pager->getLimit());
        }
        $paginator = new Paginator($qb->getQuery());

        return new PaginationResult(array_values(iterator_to_array($paginator->getIterator())), $paginator->count());
    }

    public function add(DriverProfile $profile): void
    {
        try {
            $this->getEntityManager()->persist($profile);
            $this->getEntityManager()->flush();
        } catch (UniqueConstraintViolationException) {
            throw new AppException('Карточка водителя для этого пользователя уже существует.');
        }
    }
}
