<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Controller;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Exception\AppException;
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class LocationSuggestRoutesTest extends WebTestCase
{
    public function test_suggest_returns_route_flags_and_updates_them_after_profile_change(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        static::getContainer()->set(CachedAuditPolicy::class, new CachedAuditPolicy(static::getContainer()->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);
        $connection->executeStatement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $connection->executeStatement('CREATE TEMPORARY TABLE user_user (ulid VARCHAR(26) PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password VARCHAR(255), roles JSON NOT NULL, is_active BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE user_channel (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL REFERENCES user_user(ulid), type VARCHAR(100) NOT NULL, value TEXT NOT NULL, is_verified BOOLEAN NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE)');
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE waybills_driver_profile (id UUID PRIMARY KEY, owner_id TEXT NOT NULL UNIQUE, driver_details JSONB NOT NULL, base_location_id UUID)');
        $connection->executeStatement('CREATE TEMPORARY TABLE waybills_location (id UUID PRIMARY KEY, profile_id UUID NOT NULL REFERENCES waybills_driver_profile(id), country TEXT NOT NULL, city TEXT NOT NULL, city_type TEXT, street_type TEXT, street TEXT NOT NULL, house TEXT NOT NULL, enterprise TEXT, latitude DOUBLE PRECISION, longitude DOUBLE PRECISION, created_at TIMESTAMPTZ NOT NULL, updated_at TIMESTAMPTZ NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE waybills_driver_destination (id UUID PRIMARY KEY, location_id UUID NOT NULL REFERENCES waybills_location(id), distance INTEGER NOT NULL CHECK (distance > 0))');
        $user = new User(new Email(bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        $em->persist($user);
        $details = new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');
        $profile = new DriverProfile(Uuid::v7(), $user->getUlid(), $details);
        $foreignProfile = new DriverProfile(Uuid::v7(), 'foreign-owner', $details);
        $em->persist($profile);
        $em->persist($foreignProfile);
        $em->flush();
        $locations = [];
        for ($i = 0; $i < 12; ++$i) {
            $locations[] = new CatalogLocation(Uuid::v7(), $profile, new Location('Россия', new Settlement('Казань', SettlementType::City), 'Тестовая', sprintf('%02d', $i)), new \DateTimeImmutable());
            $em->persist($locations[$i]);
        }
        $foreign = new CatalogLocation(Uuid::v7(), $foreignProfile, new Location('Россия', new Settlement('Казань', SettlementType::City), 'Тестовая', 'чужая'), new \DateTimeImmutable());
        $em->persist($foreign);
        $em->flush();
        $profile->changeBase($locations[0]);
        $profile->addDestination($locations[11], new PositiveNumber(10));
        try {
            $profile->addDestination($foreign, new PositiveNumber(10));
            self::fail('Чужой адрес нельзя добавить в маршрут.');
        } catch (AppException $exception) {
            self::assertSame('Адрес принадлежит другому профилю водителя.', $exception->getMessage());
        }
        $em->flush();
        $client->loginUser($user);

        $client->request('GET', '/cabinet/waybill/locations/suggest?q=Тестовая');
        self::assertResponseIsSuccessful();
        $first = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($first['hasMore']);
        self::assertCount(5, $first['items']);
        self::assertSame($locations[11]->getId(), $first['items'][0]['id']);
        self::assertTrue($first['items'][0]['isRoute']);
        self::assertSame($locations[0]->getId(), $first['items'][1]['id']);
        self::assertFalse($first['items'][1]['isRoute']);
        self::assertArrayHasKey('approvalProof', $first['items'][0]);

        $client->request('GET', '/cabinet/waybill/locations/suggest?q=Тестовая&page=2');
        self::assertResponseIsSuccessful();
        $second = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($second['hasMore']);
        self::assertCount(5, $second['items']);
        $client->request('GET', '/cabinet/waybill/locations/suggest?q=Тестовая&page=3');
        self::assertResponseIsSuccessful();
        $third = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertFalse($third['hasMore']);
        self::assertCount(2, $third['items']);
        $items = [...$first['items'], ...$second['items'], ...$third['items']];
        self::assertCount(12, array_unique(array_column($items, 'id')));
        self::assertNotContains($foreign->getId(), array_column($items, 'id'));
        self::assertSame(1, count(array_filter($items, static fn (array $item): bool => $item['isRoute'])));

        $profile = $em->find(DriverProfile::class, $profile->getId());
        $newDestination = $em->find(CatalogLocation::class, $locations[10]->getId());
        self::assertNotNull($profile);
        self::assertNotNull($newDestination);
        $profile->removeDestination(Uuid::fromString($locations[11]->getId()));
        $profile->addDestination($newDestination, new PositiveNumber(10));
        $em->flush();
        self::assertSame([$newDestination->getId()], $connection->fetchFirstColumn('SELECT location_id FROM waybills_driver_destination'));
        $client->request('GET', '/cabinet/waybill/locations/suggest?q=Тестовая');
        self::assertResponseIsSuccessful();
        $updated = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame($locations[10]->getId(), $updated['items'][0]['id']);
        self::assertTrue($updated['items'][0]['isRoute']);
        $client->request('GET', '/cabinet/waybill/locations/suggest?q=Тестовая&page=2');
        self::assertResponseIsSuccessful();
        $updatedSecond = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $client->request('GET', '/cabinet/waybill/locations/suggest?q=Тестовая&page=3');
        self::assertResponseIsSuccessful();
        $updatedThird = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $updatedItems = [...$updated['items'], ...$updatedSecond['items'], ...$updatedThird['items']];
        self::assertCount(12, array_unique(array_column($updatedItems, 'id')));
        self::assertContains($locations[11]->getId(), array_column($updatedItems, 'id'));
        self::assertNotContains($foreign->getId(), array_column($updatedItems, 'id'));
        self::assertSame([$locations[10]->getId()], array_column(array_filter($updatedItems, static fn (array $item): bool => $item['isRoute']), 'id'));
    }
}
