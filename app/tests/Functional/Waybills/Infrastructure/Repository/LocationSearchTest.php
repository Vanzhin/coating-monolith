<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Repository;

use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Shared\Domain\Aggregate\ValueObject\Email;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Domain\Security\AuthUserInterface;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Query\GetPagedLocations\GetPagedLocationsQuery;
use App\Waybills\Application\UseCase\Query\GetPagedLocations\GetPagedLocationsQueryHandler;
use App\Waybills\Application\UseCase\Query\GetPagedLocations\GetPagedLocationsWithRoutesResult;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Aggregate\Route\Location as Address;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

final class LocationSearchTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private LocationRepositoryInterface $repository;
    private string $owner;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set(CachedAuditPolicy::class, new CachedAuditPolicy(static::getContainer()->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->repository = static::getContainer()->get(LocationRepositoryInterface::class);
        self::assertSame('test_db', $this->em->getConnection()->getParams()['host'] ?? null);
        self::assertSame('app_test', $this->em->getConnection()->getParams()['dbname'] ?? null);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $this->em->getConnection()->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL) ON COMMIT DROP');
        $this->em->getConnection()->executeStatement('CREATE TEMPORARY TABLE waybills_driver_profile (id UUID PRIMARY KEY, owner_id TEXT NOT NULL UNIQUE, driver_details JSONB NOT NULL, base_location_id UUID) ON COMMIT DROP');
        $this->em->getConnection()->executeStatement('CREATE TEMPORARY TABLE waybills_location (id UUID PRIMARY KEY, profile_id UUID NOT NULL REFERENCES waybills_driver_profile(id), country TEXT NOT NULL, city TEXT NOT NULL, city_type TEXT, street_type TEXT, street TEXT NOT NULL, house TEXT NOT NULL, enterprise TEXT, latitude DOUBLE PRECISION, longitude DOUBLE PRECISION, created_at TIMESTAMPTZ NOT NULL, updated_at TIMESTAMPTZ NOT NULL) ON COMMIT DROP');
        $this->em->getConnection()->executeStatement('CREATE TEMPORARY TABLE waybills_driver_destination (id UUID PRIMARY KEY, location_id UUID NOT NULL REFERENCES waybills_location(id), distance INTEGER NOT NULL CHECK (distance > 0)) ON COMMIT DROP');
        $this->owner = (string) Uuid::v7();
    }

    protected function tearDown(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function test_full_address_title_coordinates_and_type(): void
    {
        $location = $this->add('Екатеринбург', '8 Марта', '98', 'Завод Ω', 56.12345, 60.54321);
        $urban = $this->add('Екатеринбург', '8 Марта', '98', 'Другой', type: SettlementType::UrbanSettlement);
        $this->em->clear();

        foreach (['8 марта 98', '98 МАРТА, 8', 'екатеринбург 98 марта', $location->snapshot()->title(), '56.12345', '60.54321', 'завод Ω'] as $search) {
            self::assertContains($location->getId(), $this->ids($search), $search);
        }
        self::assertSame([$location->getId()], $this->ids('г. Екатеринбург 8 марта'));
        self::assertSame([$location->getId()], $this->ids('город Екатеринбург 8 марта'));
        self::assertSame([$urban->getId()], $this->ids('пгт Екатеринбург 8 марта'));
        self::assertSame([$urban->getId()], $this->ids('посёлок городского типа Екатеринбург 8 марта'));
        $loaded = $this->repository->findOneById($location->getId());
        self::assertNotNull($loaded);
        self::assertSame(56.12345, $loaded->snapshot()->latitude);
        self::assertSame(60.54321, $loaded->snapshot()->longitude);
    }

    public function test_search_and_reload_different_street_types(): void
    {
        $street = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Street);
        $avenue = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Avenue);
        $boulevard = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Boulevard);
        $this->add('Москва', 'Лесная', '2', owner: 'other', streetType: StreetType::Street);
        $this->em->clear();

        self::assertSame([$street->getId()], $this->ids('ул. Лесная'));
        self::assertSame([$street->getId()], $this->ids('улица Лесная'));
        self::assertSame([$avenue->getId()], $this->ids('проспект Лесная'));
        self::assertSame([$street->getId()], $this->ids($street->snapshot()->title()));
        self::assertSame([$boulevard->getId()], $this->ids($boulevard->snapshot()->title()));
        self::assertSame(StreetType::Street, $this->repository->findOneById($street->getId())->snapshot()->streetType);
    }

    public function test_editing_type_persists_enterprise_coordinates_and_identity(): void
    {
        $location = $this->add('Москва', 'Лесная', '2', 'Склад', 0.0, 0.0, streetType: StreetType::Street);
        $id = $location->getId();
        $location->change(new Address('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '2', 'Склад', 0.0, 0.0, streetType: StreetType::Avenue), new \DateTimeImmutable());
        $this->repository->add($location);
        $this->em->clear();

        $snapshot = $this->repository->findOneById($id)->snapshot();
        self::assertSame($id, (string) $snapshot->id);
        self::assertSame(StreetType::Avenue, $snapshot->streetType);
        self::assertSame('Склад', $snapshot->enterprise);
        self::assertSame(0.0, $snapshot->latitude);
        self::assertSame(0.0, $snapshot->longitude);
    }

    public function test_search_street_type_aliases_without_splitting_hyphens(): void
    {
        $avenue = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Avenue);
        $passage = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Passage);
        $boulevard = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Boulevard);
        $alley = $this->add('Москва', 'Лесная', '2', streetType: StreetType::Alley);
        $this->add('Москва', 'Лесная', '2', owner: 'other', streetType: StreetType::Avenue);
        $this->em->clear();

        foreach (['пр-кт', 'ПР-КТ.', 'пр-т', 'проспект', 'просп.'] as $alias) {
            self::assertSame([$avenue->getId()], $this->ids($alias.' Лесная 2'), $alias);
        }
        foreach (['пр-д', 'ПР-Д.', 'проезд'] as $alias) {
            self::assertSame([$passage->getId()], $this->ids($alias.' Лесная 2'), $alias);
        }
        foreach (['б-р', 'бул', 'БУЛ.', 'бульв', 'бульвар'] as $alias) {
            self::assertSame([$boulevard->getId()], $this->ids($alias.' Лесная 2'), $alias);
        }
        foreach (['алл', 'АЛЛ.', 'аллея'] as $alias) {
            self::assertSame([$alley->getId()], $this->ids($alias.' Лесная 2'), $alias);
        }
    }

    public function test_fuzzy_ranking_numbers_and_stable_pages(): void
    {
        $fuzzy = $this->add('Екатеринбугр', '8 Марта', '98');
        $exact = $this->add('Екатеринбург', '8 Марта', '98');
        $this->add('Екатеринбург', '8 Марта', '99');
        $this->em->clear();

        self::assertSame([$exact->getId(), $fuzzy->getId()], $this->ids('Екатеринбург 98'));
        self::assertSame([$fuzzy->getId(), $exact->getId()], $this->ids('Екатеринбугр 98'));
        $first = $this->repository->findByFilter(new LocationFilter($this->owner, 'Екатеринбург 98', Pager::fromPage(1, 1)));
        $second = $this->repository->findByFilter(new LocationFilter($this->owner, 'Екатеринбург 98', Pager::fromPage(2, 1)));
        self::assertSame(2, $first->total);
        self::assertSame(2, $second->total);
        self::assertSame($exact->getId(), $first->items[0]->getId());
        self::assertSame($fuzzy->getId(), $second->items[0]->getId());
        self::assertSame([$exact->getId(), $fuzzy->getId()], $this->ids('Екатеринбург 98'));
        self::assertSame([], $this->ids('Екатеринбург 97'));
        self::assertSame([], $this->ids('Ек 97'));
    }

    public function test_fuzzy_rejects_similar_but_different_places_and_keeps_long_transposition(): void
    {
        $krasnodar = $this->add('Краснодар', 'Советская', '20');
        $this->add('Красноярск', 'Советская', '20');
        $this->add('Краснодар', 'Соседская', '20');
        $ekaterinburg = $this->add('Екатеринбург', 'Транспортная', '20');
        $ivanovo = $this->add('Иваново', 'Заводская', '30');
        $this->add('Ивановка', 'Заводская', '30');
        $this->em->clear();

        self::assertSame([$krasnodar->getId()], $this->ids('Краснодар Советская 20'));
        self::assertSame([$ekaterinburg->getId()], $this->ids('Екатеринбугр Транспортная 20'));
        self::assertSame([$ivanovo->getId()], $this->ids('Иваново Заводская 30'));
        self::assertSame([], $this->ids('Красноярсок Соседская 20'));
    }

    public function test_copied_urban_title_with_numbers_special_characters_and_coordinates(): void
    {
        $location = $this->add('Берёзовский', '50 лет Октября', '12/3', 'Завод 100%_\\Альфа', -56.12345, 60.54321, SettlementType::UrbanSettlement);
        $this->add('Берёзовский', '50 лет Октября', '12/4', 'Завод 100XXАльфа', 56.12345, 60.54321, SettlementType::UrbanSettlement);
        $this->em->clear();

        self::assertSame([$location->getId()], $this->ids($location->snapshot()->title()));
        self::assertSame([$location->getId()], $this->ids($location->snapshot()->title().' -56.12345 60.54321'));
        self::assertSame([$location->getId()], $this->ids('100%_\\Альфа'));
        self::assertSame([], $this->ids('100%_\\Бета'));
        self::assertSame([], $this->ids('Берёзовский 50 октября 12 9'));
    }

    public function test_numeric_tokens_match_complete_digit_fragments_across_pages(): void
    {
        $this->add('Казань', 'Марта', '98');
        $plain = $this->add('Казань', '8 Марта', '98');
        $hyphen = $this->add('Казань', '8 Марта', '98-1');
        $letter = $this->add('Казань', '8 Марта', '98А');
        $slash = $this->add('Казань', 'Ленина', '12/3', latitude: 56.12345, longitude: -60.54321);
        $this->em->clear();

        $ids = $this->ids('8 марта 98');
        self::assertCount(3, $ids);
        self::assertEqualsCanonicalizing([$plain->getId(), $hyphen->getId(), $letter->getId()], $ids);
        foreach ($ids as $index => $id) {
            $page = $this->repository->findByFilter(new LocationFilter($this->owner, '8 марта 98', Pager::fromPage($index + 1, 1)));
            self::assertSame(3, $page->total);
            self::assertSame($id, $page->items[0]->getId());
        }
        self::assertSame([$hyphen->getId()], $this->ids('8 марта 98 1'));
        self::assertSame([$slash->getId()], $this->ids('Ленина 12 3'));
        self::assertSame([$slash->getId()], $this->ids('56.12345 -60.54321'));
        self::assertSame([], $this->ids('56.1234'));
        self::assertSame([], $this->ids('Ленина 2'));
    }

    public function test_without_search_or_pager_preserves_address_order(): void
    {
        $last = $this->add('Тула', 'Мира', '1');
        $third = $this->add('Казань', 'Мира', '2');
        $second = $this->add('Казань', 'Мира', '1');
        $first = $this->add('Казань', 'Ленина', '1');
        $this->add('Астрахань', 'Мира', '1', owner: (string) Uuid::v7());
        $this->em->clear();

        $result = $this->repository->findByFilter(new LocationFilter($this->owner));
        self::assertSame(4, $result->total);
        self::assertSame([$first->getId(), $second->getId(), $third->getId(), $last->getId()], array_map(static fn (Location $item): string => $item->getId(), $result->items));
    }

    public function test_empty_search_escaping_and_same_record(): void
    {
        $special = $this->add('Казань', 'Заводская', '1', 'ООО 100%_\\Маркер');
        $other = $this->add('Омск', 'Мартовская', '98', 'Завод');
        $this->em->clear();
        self::assertCount(2, $this->ids(''));
        self::assertCount(2, $this->ids('   '));
        self::assertSame([$special->getId()], $this->ids('100%_\\Маркер'));
        self::assertSame([], $this->ids('100%_\\Несуществующий'));
        self::assertSame([], $this->ids('Казань 98'));
        self::assertSame([$other->getId()], $this->ids('98 мартовская'));
        self::assertSame([], $this->ids(str_repeat('слово ', 13)));
    }

    public function test_pagination_uses_id_as_stable_tie_breaker(): void
    {
        $expected = [];
        for ($i = 0; $i < 13; ++$i) {
            $expected[] = $this->add('Казань', 'Одинаковая', '1')->getId();
        }
        sort($expected);
        $this->em->clear();
        $actual = [];
        for ($page = 1; $page <= 3; ++$page) {
            $result = $this->repository->findByFilter(new LocationFilter($this->owner, 'одинаковая', Pager::fromPage($page, 5)));
            self::assertSame(13, $result->total);
            array_push($actual, ...array_map(static fn (Location $item): string => $item->getId(), $result->items));
        }
        self::assertSame($expected, $actual);
    }

    public function test_handler_always_scopes_both_admins_to_their_own_locations(): void
    {
        $otherOwner = (string) Uuid::v7();
        $first = $this->add('Казань', 'Общая', '1');
        $second = $this->add('Казань', 'Общая', '2', owner: $otherOwner);
        $this->em->clear();
        $handler = static::getContainer()->get(GetPagedLocationsQueryHandler::class);

        $this->authenticateAs($this->owner);
        $result = $handler(new GetPagedLocationsQuery(new LocationFilter($otherOwner, 'Казань')));
        self::assertSame([$first->getId()], array_map(static fn (Location $item): string => $item->getId(), $result->items));
        $this->authenticateAs($otherOwner);
        $result = $handler(new GetPagedLocationsQuery(new LocationFilter($this->owner, 'Казань')));
        self::assertSame([$second->getId()], array_map(static fn (Location $item): string => $item->getId(), $result->items));
    }

    public function test_route_priority_is_scoped_stable_and_updated_before_pagination(): void
    {
        $otherOwner = (string) Uuid::v7();
        $base = $this->add('Екатеринбург', 'Маршрутная', '0');
        $normal = $this->add('Екатеринбург', 'Маршрутная', '1');
        $exact = $this->add('Екатеринбург', 'Маршрутная', '2');
        $fuzzy = $this->add('Екатеринбугр', 'Маршрутная', '3');
        $other = $this->add('Екатеринбург', 'Маршрутная', '4', owner: $otherOwner);
        $profile = $this->profile($this->owner);
        $otherProfile = $this->profile($otherOwner);
        $profile->changeBase($base);
        $profile->addDestination($exact, new PositiveNumber(10));
        $profile->addDestination($fuzzy, new PositiveNumber(10));
        $otherProfile->changeBase($other);
        foreach ([[$profile, $other], [$otherProfile, $normal]] as [$routeProfile, $foreignLocation]) {
            try {
                $routeProfile->addDestination($foreignLocation, new PositiveNumber(10));
                self::fail('Чужой адрес нельзя добавить в маршрут.');
            } catch (AppException $exception) {
                self::assertSame('Адрес принадлежит другому профилю водителя.', $exception->getMessage());
            }
        }
        $this->em->flush();
        $this->em->clear();
        $this->authenticateAs($this->owner);
        $handler = static::getContainer()->get(GetPagedLocationsQueryHandler::class);
        $expected = [$exact->getId(), $fuzzy->getId(), $base->getId(), $normal->getId()];
        $found = [];
        for ($page = 1; $page <= 4; ++$page) {
            $result = $handler(new GetPagedLocationsQuery(new LocationFilter($otherOwner, 'Екатеринбург Маршрутная', Pager::fromPage($page, 1)), true));
            self::assertInstanceOf(GetPagedLocationsWithRoutesResult::class, $result);
            self::assertSame(4, $result->total);
            $found[] = $result->items[0]->getId();
            self::assertSame($page <= 2, in_array($result->items[0]->getId(), $result->routeIds->getList(), true));
        }
        self::assertSame($expected, $found);
        $ordinary = $handler(new GetPagedLocationsQuery(new LocationFilter(search: 'Екатеринбург Маршрутная', prioritizedIds: new StringCollection($fuzzy->getId()))));
        self::assertSame([$base->getId(), $normal->getId(), $exact->getId(), $fuzzy->getId()], array_map(static fn (Location $item): string => $item->getId(), $ordinary->items));

        $profile = $this->em->find(DriverProfile::class, $profile->getId());
        $profile->removeDestination(Uuid::fromString($exact->getId()));
        $profile->removeDestination(Uuid::fromString($fuzzy->getId()));
        $profile->addDestination($this->repository->findOneById($normal->getId()), new PositiveNumber(10));
        $this->em->flush();
        $this->em->clear();
        $updated = $handler(new GetPagedLocationsQuery(new LocationFilter(search: 'Екатеринбург Маршрутная'), true));
        self::assertSame([$normal->getId()], $updated->routeIds->getList());
        self::assertSame($normal->getId(), $updated->items[0]->getId());

        $this->authenticateAs($otherOwner);
        $otherResult = $handler(new GetPagedLocationsQuery(new LocationFilter(search: 'Маршрутная'), true));
        self::assertSame([$other->getId()], array_map(static fn (Location $item): string => $item->getId(), $otherResult->items));
        self::assertNotContains($other->getId(), $otherResult->routeIds->getList());
        $noProfileOwner = (string) Uuid::v7();
        $this->authenticateAs($noProfileOwner);
        $withoutProfile = $handler(new GetPagedLocationsQuery(new LocationFilter(search: 'Маршрутная'), true));
        self::assertSame([], $withoutProfile->routeIds->getList());
        self::assertSame([], $withoutProfile->items);
    }

    public function test_priority_keeps_id_tie_breaker_across_pages(): void
    {
        $locations = [];
        for ($i = 0; $i < 13; ++$i) {
            $locations[] = $this->add('Казань', 'Одинаковая', '1', 'Предприятие '.$i);
        }
        $routeIds = array_map(static fn (Location $location): string => $location->getId(), array_slice($locations, 0, 6));
        $otherIds = array_map(static fn (Location $location): string => $location->getId(), array_slice($locations, 6));
        sort($routeIds);
        sort($otherIds);
        $this->em->clear();
        $actual = [];
        for ($page = 1; $page <= 3; ++$page) {
            $result = $this->repository->findByFilter(new LocationFilter($this->owner, 'одинаковая', Pager::fromPage($page, 5), new StringCollection(...$routeIds)));
            self::assertSame(13, $result->total);
            array_push($actual, ...array_map(static fn (Location $item): string => $item->getId(), $result->items));
        }
        self::assertSame([...$routeIds, ...$otherIds], $actual);
    }

    private function add(string $city, string $street, string $house, ?string $enterprise = null, ?float $latitude = null, ?float $longitude = null, SettlementType $type = SettlementType::City, ?string $owner = null, ?StreetType $streetType = null): Location
    {
        $location = new Location(Uuid::v7(), $this->profile($owner ?? $this->owner), new Address('Россия', new Settlement($city, $type), $street, $house, $enterprise, $latitude, $longitude, streetType: $streetType), new \DateTimeImmutable());
        $this->repository->add($location);

        return $location;
    }

    private function profile(string $owner): DriverProfile
    {
        $profile = $this->em->getRepository(DriverProfile::class)->findOneBy(['ownerId' => $owner]);
        if (null === $profile) {
            $profile = new DriverProfile(Uuid::v7(), $owner, new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
            $this->em->persist($profile);
            $this->em->flush();
        }

        return $profile;
    }

    /** @return list<string> */
    private function ids(string $search): array
    {
        return array_map(static fn (Location $item): string => $item->getId(), $this->repository->findByFilter(new LocationFilter($this->owner, $search))->items);
    }

    private function authenticateAs(string $id): void
    {
        $user = new class($id) implements AuthUserInterface {
            public function __construct(private string $id)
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
                return ['ROLE_ADMIN'];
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
