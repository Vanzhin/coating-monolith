<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Repository;

use App\Shared\Domain\Repository\PaginationResult;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Location> */
final class LocationRepository extends ServiceEntityRepository implements LocationRepositoryInterface
{
    private const MAX_SEARCH_TOKENS = 12;
    private const MAX_TOKEN_LENGTH = 80;
    // Ниже 0.55 попадают, например, Краснодар/Красноярск и Советская/Соседская.
    private const FUZZY_THRESHOLD = 0.55;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Location::class);
    }

    public function transactional(callable $operation): mixed
    {
        return $this->getEntityManager()->getConnection()->transactional(static fn () => $operation());
    }

    public function findOneById(string $id, bool $forUpdate = false): ?Location
    {
        if (!$forUpdate) {
            return $this->find($id);
        }

        $location = $this->findOneBy(['id' => $id]);
        if (null !== $location) {
            $em = $this->getEntityManager();
            $unitOfWork = $em->getUnitOfWork();
            $unitOfWork->computeChangeSet($em->getClassMetadata(Location::class), $location);
            if ([] !== $unitOfWork->getEntityChangeSet($location)) {
                throw new \LogicException('Нельзя перечитать точку с несохранёнными изменениями.');
            }
            $em->refresh($location, LockMode::PESSIMISTIC_WRITE);

            return $location;
        }

        return $this->find($id, LockMode::PESSIMISTIC_WRITE);
    }

    public function findByFilter(LocationFilter $filter): PaginationResult
    {
        $builder = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $builder->select('location.id')->from('waybills_location', 'location');
        if (null !== $filter->ownerId) {
            $builder->innerJoin('location', 'waybills_driver_profile', 'profile', 'profile.id = location.profile_id')
                ->andWhere('profile.owner_id = :ownerId')->setParameter('ownerId', $filter->ownerId);
        }
        $scores = [];
        $search = trim($filter->search ?? '');
        if ('' !== $search) {
            if (strlen($search) > 4096) {
                return new PaginationResult([], 0);
            }
            $urbanLabel = preg_quote(SettlementType::UrbanSettlement->label(), '/');
            $search = preg_replace('/'.$urbanLabel.'/iu', SettlementType::UrbanSettlement->abbreviation(), $search) ?? $search;
            $search = preg_replace_callback('/(?<![\p{L}\p{N}])(?:б-р|пр-кт|пр-т|пр-д)(?![\p{L}\p{N}])/iu',
                static fn (array $match): string => StreetType::fromLabel($match[0])->label(), $search) ?? $search;
            preg_match_all('/(?<![\p{L}\p{N}])[\p{L}]\.(?![0-9])|(?<![\p{L}\p{N}])-\d+(?:\.\d+)?|[\p{L}\p{N}%_\\\\]+(?:\.\d+)?/u', $search, $matches);
            $tokens = $matches[0];
            if ([] === $tokens || count($tokens) > self::MAX_SEARCH_TOKENS) {
                return new PaginationResult([], 0);
            }

            $text = "concat_ws(' ', country, city, city_type, street_type, street, house, enterprise, latitude::text, longitude::text)";
            $fuzzyText = "concat_ws(' ', country, city, street, enterprise)";
            $hasStreetType = false;
            foreach ($tokens as $index => $token) {
                if (mb_strlen($token) > self::MAX_TOKEN_LENGTH) {
                    return new PaginationResult([], 0);
                }
                if ($hasStreetType && 'д.' === mb_strtolower($token) && isset($tokens[$index + 1]) && 1 === preg_match('/^\d/u', $tokens[$index + 1])) {
                    continue;
                }
                $type = null;
                foreach (SettlementType::cases() as $settlementType) {
                    if (in_array(mb_strtolower($token), [mb_strtolower($settlementType->abbreviation()), mb_strtolower($settlementType->label())], true)) {
                        $type = $settlementType;
                        break;
                    }
                }
                if (null !== $type) {
                    $builder->andWhere("(city_type = :matchedType$index OR $text ILIKE :typeToken$index)")
                        ->setParameter("matchedType$index", $type->value)
                        ->setParameter("typeToken$index", '%'.$token.'%');
                    continue;
                }
                $type = StreetType::fromLabel($token);
                if ($type instanceof StreetType) {
                    $hasStreetType = true;
                    $builder->andWhere("(street_type = :matchedStreetType$index OR $text ILIKE :streetTypeToken$index)")
                        ->setParameter("matchedStreetType$index", $type->value)
                        ->setParameter("streetTypeToken$index", '%'.$token.'%');
                    continue;
                }
                if (1 === preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $token)) {
                    // Цифры не должны совпадать внутри другого числа, но литера и разделитель допустимы.
                    $exact = "$text ~ :token$index";
                    $builder->setParameter("token$index", '(^|[^[:digit:]])'.str_replace('.', '\\.', $token).'([^[:digit:]]|$)');
                } else {
                    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $token);
                    $exact = "$text ILIKE :token$index";
                    $builder->setParameter("token$index", '%'.$escaped.'%');
                }
                $condition = $exact;
                if (mb_strlen($token) >= 5 && 1 === preg_match('/^\p{L}+$/u', $token)) {
                    $fuzzy = "EXISTS (SELECT 1 FROM regexp_split_to_table(lower($fuzzyText), '[^[:alnum:]]+') AS word WHERE similarity(word, lower(:fuzzy$index)) >= ".self::FUZZY_THRESHOLD.')';
                    $condition = "($exact OR $fuzzy)";
                    $builder->setParameter("fuzzy$index", $token);
                }
                $builder->andWhere($condition);
                $scores[] = "(CASE WHEN $exact THEN 0 ELSE 1 END)";
            }
        }

        $countBuilder = clone $builder;
        $total = (int) $countBuilder->select('COUNT(*)')->resetOrderBy()->executeQuery()->fetchOne();
        if (0 === $total) {
            return new PaginationResult([], 0);
        }

        if (null !== $filter->prioritizedIds && 0 < $filter->prioritizedIds->count()) {
            $builder->orderBy('CASE WHEN location.id IN (:prioritizedIds) THEN 0 ELSE 1 END', 'ASC')
                ->setParameter('prioritizedIds', $filter->prioritizedIds->getList(), ArrayParameterType::STRING);
        }
        if ([] !== $scores) {
            $builder->addOrderBy(implode(' + ', $scores), 'ASC');
        }
        $builder->addOrderBy('city', 'ASC')->addOrderBy('street', 'ASC')->addOrderBy('house', 'ASC')->addOrderBy('location.id', 'ASC');
        if (null !== $filter->pager) {
            $builder->setFirstResult($filter->pager->getOffset())->setMaxResults($filter->pager->getLimit());
        }
        $ids = $builder->executeQuery()->fetchFirstColumn();
        if ([] === $ids) {
            return new PaginationResult([], $total);
        }

        $locations = [];
        foreach ($this->findBy(['id' => $ids]) as $location) {
            $locations[$location->getId()] = $location;
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($locations[$id])) {
                $ordered[] = $locations[$id];
            }
        }

        return new PaginationResult($ordered, $total);
    }

    public function add(Location $location): void
    {
        $this->getEntityManager()->persist($location);
        $this->getEntityManager()->flush();
    }
}
