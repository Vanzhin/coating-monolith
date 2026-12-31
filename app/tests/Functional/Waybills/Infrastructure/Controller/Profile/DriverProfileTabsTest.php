<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Controller\Profile;

use App\Shared\Infrastructure\Database\Migrations\Version20261121000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000001;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000002;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000003;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000004;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261130000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261210000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261212000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261224000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261230000000;
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DriverProfileTabsTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);
        $connection->executeStatement('CREATE TEMPORARY TABLE user_user (ulid VARCHAR(26) PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password VARCHAR(255), roles JSON NOT NULL, is_active BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE user_channel (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL REFERENCES user_user(ulid), type VARCHAR(100) NOT NULL, value TEXT NOT NULL, is_verified BOOLEAN NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE)');
        $connection->executeStatement('CREATE TEMPORARY TABLE notification (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL, is_read BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET search_path TO pg_temp');
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261122000000::class, Version20261130000000::class, Version20261210000000::class, Version20261212000000::class, Version20261224000000::class] as $class) {
            $migration = new $class($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
            }
        }
        $migration = new Version20261230000000($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $query->getStatement());
            $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
            $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
        }

        $user = new User(new Email('tabs-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);
    }

    public function test_tabs_save_driver_base_and_destinations_independently(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.wb-tab[aria-disabled="true"]'));
        $token = (string) $crawler->filter('form#driver-profile-form input[name="_token"]')->attr('value');

        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertResponseRedirects('/cabinet/waybills/profile/edit');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', [
            '_token' => $token, 'profileId' => '', 'lastName' => 'Иванов', 'firstName' => 'Иван', 'middleName' => '',
            'licenseNumber' => '1234567890', 'licenseIssuedAt' => '2020-01-01', 'snils' => '11223344595',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertNull($connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));

        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.wb-tab[aria-disabled="true"]'));
        $token = (string) $crawler->filter('form input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', [
            '_token' => $token, 'base' => ['country' => 'Россия', 'cityType' => 'city', 'city' => 'Москва', 'streetType' => 'street', 'street' => 'Ленина', 'house' => '1', 'latitude' => '56.8', 'longitude' => '60.6'],
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.address-card__address', 'Россия, г. Москва, ул. Ленина, д. 1');

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();
        $base = json_decode((string) $crawler->filter('#routeDestinationModal form')->attr('data-route-destination-distance-base-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'), $base['id']);
        self::assertSame(56.8, $base['latitude']);
        self::assertSame(60.6, $base['longitude']);
        $token = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token, 'action' => 'save_destination', 'country' => 'Россия', 'cityType' => 'city', 'city' => 'Москва',
            'streetType' => 'street', 'street' => 'Ленина', 'house' => '2', 'distance' => '10.5',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token, 'action' => 'save_destination', 'country' => 'Россия', 'cityType' => 'city', 'city' => 'Москва',
            'streetType' => 'street', 'street' => 'Ленина', 'house' => '2', 'distance' => '10',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.address-card__address', 'Россия, г. Москва, ул. Ленина, д. 2');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));

        $baseId = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $profileId = $connection->fetchOne('SELECT id FROM waybills_driver_profile');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=driver');
        $token = (string) $crawler->filter('form#driver-profile-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', [
            '_token' => $token, 'profileId' => $profileId, 'lastName' => 'Петров', 'firstName' => 'Иван', 'middleName' => '',
            'licenseNumber' => '1234567890', 'licenseIssuedAt' => '2020-01-01', 'snils' => '11223344595',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        self::assertSame($baseId, $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination'));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        $token = (string) $crawler->filter('noscript form input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token, 'action' => 'save_destination', 'country' => 'Россия', 'cityType' => 'city', 'city' => 'Москва',
            'street' => 'Другая', 'house' => '5', 'distance' => '0',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="house"][value="5"]');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE street = 'Другая'"));

        $destinationId = $connection->fetchOne('SELECT location_id FROM waybills_driver_destination');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token, 'action' => 'save_destination', 'index' => '0', 'id' => $destinationId,
            'originalLocationId' => $destinationId, 'distance' => '25',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        self::assertSame(25, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination'));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        $deleteToken = (string) $crawler->filter('noscript form input[name="locationId"]')->ancestors()->filter('form')->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations/0', ['_token' => $deleteToken, 'locationId' => $destinationId], [], ['HTTP_REFERER' => '/cabinet/waybills/profile/edit?tab=destinations']);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_location WHERE id = ?', [$destinationId]));
    }

    public function test_base_and_address_page_still_save_without_coordinates_when_javascript_is_disabled(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $token = (string) $crawler->filter('form#driver-profile-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', [
            '_token' => $token, 'profileId' => '', 'lastName' => 'Иванов', 'firstName' => 'Иван', 'middleName' => '',
            'licenseNumber' => '1234567890', 'licenseIssuedAt' => '2020-01-01', 'snils' => '11223344595',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        $token = (string) $crawler->filter('form input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', [
            '_token' => $token, 'base' => ['country' => 'Россия', 'cityType' => 'city', 'city' => 'Москва', 'streetType' => 'street', 'street' => 'Ленина', 'house' => '1', 'latitude' => '', 'longitude' => ''],
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        self::assertNotFalse($id);
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybill/locations/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#location-page-form button[type="submit"]')->form();
        $form['location[street]'] = 'Садовая';
        $this->client->submit($form);
        self::assertResponseRedirects('/cabinet/waybill/locations/'.$id.'/edit');
        self::assertSame('Садовая', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybill/locations/'.$id.'/edit');
        $form = $crawler->filter('#location-page-form button[type="submit"]')->form();
        $form['location[house]'] = '2';
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Центральная', $id]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('#location-conflict-confirm'));
        $this->client->submit($crawler->filter('#location-conflict-confirm button[type="submit"]')->form());
        self::assertResponseRedirects('/cabinet/waybill/locations/'.$id.'/edit');
        self::assertSame('Центральная', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('2', $connection->fetchOne('SELECT house FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
    }
}
