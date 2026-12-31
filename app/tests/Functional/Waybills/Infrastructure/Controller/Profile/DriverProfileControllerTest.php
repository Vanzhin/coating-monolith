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
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

final class DriverProfileControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        self::assertSame('test_db', $em->getConnection()->getParams()['host'] ?? null);
        self::assertSame('app_test', $em->getConnection()->getParams()['dbname'] ?? null);
        $connection = $em->getConnection();
        $connection->executeStatement('CREATE TEMPORARY TABLE user_user (ulid VARCHAR(26) PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password VARCHAR(255), roles JSON NOT NULL, is_active BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE user_channel (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL REFERENCES user_user(ulid), type VARCHAR(100) NOT NULL, value TEXT NOT NULL, is_verified BOOLEAN NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE)');
        $connection->executeStatement('CREATE TEMPORARY TABLE notification (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL, is_read BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET search_path TO pg_temp');
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261122000000::class, Version20261130000000::class, Version20261210000000::class, Version20261212000000::class, Version20261224000000::class] as $migrationClass) {
            $migration = new $migrationClass($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                $connection->executeQuery($sql, $query->getParameters(), $query->getTypes());
            }
        }
        $migration = new Version20261230000000($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $query->getStatement());
            $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
            $connection->executeQuery($sql, $query->getParameters(), $query->getTypes());
        }
        $user = new User(new Email('driver-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        self::assertResponseIsSuccessful();
        $this->token = (string) $crawler->filter('input[name="_token"]')->attr('value');
    }

    public function test_waybill_module_has_its_own_menu_and_returns_to_cabinet(): void
    {
        self::assertSelectorExists('.wb-top a[href="/cabinet"]');
        self::assertSelectorExists('.wb-top .wb-topnav-btn.is-active[href="/cabinet/waybills/profile"]');
        self::assertSelectorExists('.wb-top .wb-topnav-btn[href="/cabinet/waybill/sheets"]');
        self::assertSelectorExists('.wb-top .wb-topnav-btn[href="/cabinet/waybill/vehicle"]');
        self::assertSelectorNotExists('.wb-top a[href="/cabinet/waybill/sheets/new"]');
        self::assertSelectorExists('.wb-top .wb-topuser[href="/cabinet/waybills/profile/edit"]');
        self::assertSelectorTextContains('.wb-top .wb-topuser-name', 'Карточка водителя');
        self::assertSelectorNotExists('.app-sidebar');
        self::assertSelectorNotExists('.app-tabbar');

        $this->client->request('GET', '/cabinet/waybill/vehicle');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-top .wb-topnav-btn.is-active[href="/cabinet/waybill/vehicle"]');
        self::assertSelectorNotExists('.wb-top .wb-topnav-btn.is-active[href="/cabinet/waybills/profile"]');
    }

    public function test_non_admin_cannot_access_auto_routes_or_see_menu(): void
    {
        $user = new User(new Email('regular-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);

        $this->client->request('GET', '/cabinet/profile');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#mainMenu a[href="/cabinet/waybill/sheets"]');
        self::assertSelectorNotExists('.app-sidebar a[href="/cabinet/waybill/sheets"]');
        self::assertSelectorTextNotContains('#mainMenu', 'Путевые листы');
        self::assertSelectorTextNotContains('.app-sidebar', 'Путевые листы');

        foreach (['/cabinet/waybills/profile', '/cabinet/waybills/profile/edit', '/cabinet/waybill/vehicle', '/cabinet/waybill/vehicle/new', '/cabinet/waybill/vehicle/suggest'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
        foreach (['/cabinet/waybills/profile/edit', '/cabinet/waybill/vehicle/new', '/cabinet/waybill/vehicle/00000000-0000-0000-0000-000000000000/enter'] as $url) {
            $this->client->request('POST', $url, ['_token' => $this->token]);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function test_anonymous_user_is_redirected_to_login_for_auto_routes(): void
    {
        $this->client->request('GET', '/logout');
        $this->client->request('GET', '/cabinet/waybills/profile');
        self::assertResponseRedirects();
        $this->client->request('GET', '/cabinet/waybill/vehicle');
        self::assertResponseRedirects();
    }

    public function test_structured_base_and_destination_survive_validation_and_reopening(): void
    {
        $data = $this->data();
        $data['base'] = [...$data['base'], 'streetType' => 'street', 'house' => '1, корп. 2', 'latitude' => '0', 'longitude' => '0'];
        $data['destinations'][0]['location'] = [...$data['destinations'][0]['location'], 'streetType' => 'avenue', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $data['base']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $payload = [...$data['destinations'][0]['location'], '_token' => $this->csrfToken('waybills_route_destination'), 'action' => 'save_destination', 'distance' => 'не число'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('select[name="streetType"] option[value="avenue"][selected]');
        self::assertSelectorExists('input[name="longitude"][value="60.6"]');

        $payload['distance'] = '10';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#driver-route [data-route-street-type="street"][data-route-house="1, корп. 2"][data-route-latitude="0"][data-route-longitude="0"]');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-route-row[data-route-street-type="avenue"][data-route-latitude="56.8"][data-route-longitude="60.6"]');
    }

    public function test_create_view_edit_and_server_side_rows_without_javascript(): void
    {
        self::assertSelectorExists('form#driver-profile-form > section#driver-details.wb-card');
        self::assertSelectorExists('input[name="lastName"][required]');
        self::assertSelectorExists('input[name="firstName"][required]');
        self::assertSelectorExists('input[name="middleName"]:not([required])');
        self::assertSelectorExists('input[name="licenseIssuedAt"][type="date"]');
        self::assertSelectorExists('input[name="licenseNumber"][data-controller="driver-license-mask"]');
        self::assertSelectorExists('input[name="snils"][inputmode="numeric"][data-controller="snils-mask"]');
        self::assertSelectorCount(2, '.wb-tab[aria-disabled="true"]');
        self::assertSelectorNotExists('input[name="base[country]"]');

        $data = $this->data();
        $data['licenseNumber'] = '77 аа 123456';
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertNull($connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame('Иван', $connection->fetchOne("SELECT driver_details->'fullName'->>'firstName' FROM waybills_driver_profile"));
        self::assertSame('Иванович', $connection->fetchOne("SELECT driver_details->'fullName'->>'middleName' FROM waybills_driver_profile"));
        self::assertSame('11223344595', $connection->fetchOne("SELECT driver_details->>'snils' FROM waybills_driver_profile"));
        self::assertSame('77AA123456', $connection->fetchOne("SELECT driver_details->>'licenseNumber' FROM waybills_driver_profile"));

        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertSelectorCount(0, '.wb-tab[aria-disabled="true"]');
        self::assertSelectorExists('#driver-route input[name="base[country]"][value="Россия"]');
        self::assertSelectorExists('#driver-route select[name="base[cityType]"] option[value="city"][selected]');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $data['base']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');

        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertSelectorExists('noscript form input[name="distance"][required]');
        self::assertSelectorExists('#routeDestinationModal input[name="distance"][required]');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            ...$data['destinations'][0]['location'], '_token' => $this->csrfToken('waybills_route_destination'),
            'action' => 'save_destination', 'distance' => '10',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        $destinationId = $connection->fetchOne('SELECT location_id FROM waybills_driver_destination');
        self::assertIsString($destinationId);
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$destinationId]));
        self::assertSame('Предприятие', $connection->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [$destinationId]));

        $this->client->request('GET', '/cabinet/waybills/profile');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.wb-vehicle-grid .wb-vehicle');
        self::assertSelectorExists('.wb-vehicle a[href="/cabinet/waybills/profile/details"][data-bs-target="#driverPreview"]');
        self::assertSelectorExists('.wb-vehicle-kebab[data-bs-toggle="dropdown"] .bi-three-dots-vertical');
        self::assertSelectorExists('.wb-vehicle .dropdown-menu a[href="/cabinet/waybills/profile/edit"]');
        self::assertSelectorTextContains('.wb-vehicle-driver', 'Автомобиль не выбран');
        self::assertSelectorTextContains('body', 'Иванов Иван');
        self::assertSelectorTextNotContains('body', 'Склад');
        self::assertSelectorTextNotContains('body', 'Предприятие');
        $this->client->request('GET', '/cabinet/waybills/profile/details');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-kv-grid', 'Иванов Иван');
        self::assertSelectorExists('a[href="/cabinet/waybills/profile/edit"]');
        self::assertSelectorNotExists('.wb-dir');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=driver');
        self::assertSelectorNotExists('input[name="vehicleId"]');
        self::assertSelectorExists('input[name="snils"][value="112-233-445 95"]');
        self::assertSelectorExists('input[name="licenseNumber"][value="77 AA 123456"]');
        $form = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $form['lastName'] = 'Петров';
        $form['firstName'] = 'Пётр';
        $form['middleName'] = '';
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', $form);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        self::assertSame('Предприятие', $connection->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [$destinationId]));
        $this->client->request('GET', '/cabinet/waybills/profile');
        self::assertSelectorTextContains('body', 'Петров Пётр');
        self::assertSelectorTextNotContains('body', 'Предприятие');
    }

    public function test_switching_existing_base_preserves_previous_location_and_coordinates(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $locationIds = [];
        foreach ([['city' => 'База A', 'latitude' => 56.8, 'longitude' => 60.6], ['city' => 'База B', 'latitude' => 55.7, 'longitude' => 37.6]] as $location) {
            $this->client->request('POST', '/cabinet/waybill/locations/quick', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                '_token' => $this->csrfToken('waybill_location_quick'),
                'country' => 'Россия', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '', ...$location,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            self::assertResponseStatusCodeSame(201);
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $locationIds[] = ($response['data'] ?? $response)['id'];
        }

        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $locationIds[0]]]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $locationIds[1]]]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $previousLocation = $connection->fetchAssociative('SELECT city, latitude, longitude FROM waybills_location WHERE id = ?', [$locationIds[0]]);
        self::assertEquals(['city' => 'База A', 'latitude' => 56.8, 'longitude' => 60.6], $previousLocation);
        self::assertSame($locationIds[1], $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_location'));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_location WHERE profile_id = (SELECT id FROM waybills_driver_profile)'));

        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertSelectorExists('#driver-route [data-route-id="'.$locationIds[1].'"]');
        self::assertSelectorTextContains('#driver-route', 'База B');
    }

    public function test_profile_coordinates_update_clear_and_legacy_form_preserves_them(): void
    {
        $data = $this->data();
        $data['base']['latitude'] = '56.8';
        $data['base']['longitude'] = '60.6';
        $this->createProfileWithRoute($data);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        self::assertIsString($id);
        $this->editLocationWithoutJs($id, ['latitude' => '0', 'longitude' => '0']);
        self::assertResponseRedirects();
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));

        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $id]]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $this->editLocationWithoutJs($id, ['latitude' => '', 'longitude' => '']);
        self::assertResponseRedirects();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));
    }

    public function test_destination_coordinates_and_legacy_submission(): void
    {
        $data = $this->data();
        $data['destinations'][0]['location']['latitude'] = '56.8';
        $data['destinations'][0]['location']['longitude'] = '60.6';
        $id = $this->createProfileWithRoute($data);
        $payload = ['id' => $id, '_token' => $this->csrfToken('waybills_route_destination'), 'originalLocationId' => $id, 'index' => '0', 'distance' => '10'];
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        unset($payload['latitude'], $payload['longitude']);
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertEquals(56.8, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $payload = [...$payload, 'distance' => '25', 'latitude' => '0', 'longitude' => '0'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseIsSuccessful();
        self::assertEquals(56.8, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame(25, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne('SELECT location_id FROM waybills_driver_destination'));
    }

    public function test_one_changed_duplicate_destination_updates_both_links(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        // Миграция сохраняет старые дубликаты, хотя добавить их заново нельзя.
        $connection->insert('waybills_driver_destination', ['id' => (string) Uuid::v7(), 'location_id' => $id, 'distance' => 20]);
        $this->editLocationWithoutJs($id, ['latitude' => '0', 'longitude' => '0']);
        self::assertResponseRedirects();
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '.wb-route-row[data-route-id="'.$id.'"][data-route-latitude="0"][data-route-longitude="0"]');
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination WHERE location_id = ?', [$id]));
    }

    public function test_driver_save_ignores_conflicting_submitted_location_snapshots(): void
    {
        $id = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['destinations'][0]['location']['id'] = $id;
        $values['destinations'][0]['location']['latitude'] = '1';
        $values['destinations'][0]['location']['longitude'] = '2';
        $values['destinations'][1]['location']['id'] = $id;
        $values['destinations'][1]['location']['latitude'] = '3';
        $values['destinations'][1]['location']['longitude'] = '4';
        $values['lastName'] = 'Петров';
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_failed_profile_save_does_not_rollback_a_separately_saved_point(): void
    {
        $id = $this->createProfileWithRoute();
        $this->editLocationWithoutJs($id, ['latitude' => '1', 'longitude' => '2']);
        self::assertResponseRedirects();
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', ['_token' => $this->csrfToken('waybills_route_destination'), 'id' => $id, 'originalLocationId' => $id, 'index' => '0', 'distance' => '0']);
        self::assertResponseStatusCodeSame(422);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertEquals(1, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertEquals(2, $connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
    }

    public function test_catalog_edit_uses_same_proof_and_coordinate_rules(): void
    {
        $data = $this->data();
        $data['base']['latitude'] = '56.8';
        $data['base']['longitude'] = '60.6';
        $this->createProfileWithRoute($data);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $crawler = $this->client->request('GET', '/cabinet/waybill/locations/'.$id.'/edit');
        $payload = $crawler->filter('#location-page-form')->form()->getPhpValues();
        unset($payload['location']['latitude'], $payload['location']['longitude']);
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseIsSuccessful();
        self::assertEquals(56.8, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybill/locations/'.$id.'/edit');
        $payload = $crawler->filter('#location-page-form')->form()->getPhpValues();
        $payload['location']['latitude'] = '0';
        $payload['location']['longitude'] = '0';
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseIsSuccessful();
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        $payload['location']['latitude'] = '1';
        $payload['location']['longitude'] = '2';
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybill/locations/'.$id.'/edit');
        $payload = $crawler->filter('#location-page-form')->form()->getPhpValues();
        $payload['location']['latitude'] = '';
        $payload['location']['longitude'] = '';
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseIsSuccessful();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_invalid_values_are_preserved_and_domain_errors_shown(): void
    {
        $data = $this->data();
        $this->createProfileWithRoute();
        $payload = [...$data['destinations'][0]['location'], 'street' => 'Другая', '_token' => $this->csrfToken('waybills_route_destination'), 'action' => 'save_destination', 'distance' => 'не число'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Укажите расстояние до базы целым числом больше нуля.');
        self::assertSelectorExists('input[name="distance"][value="не число"]');
        self::assertSelectorExists('input[name="enterprise"][value="  Предприятие  "]');
        self::assertSelectorNotExists('input[name="vehicleId"]');

        $payload['distance'] = '0';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="distance"][value="0"]');

        $data['licenseIssuedAt'] = 'ошибка';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="licenseIssuedAt"][value="ошибка"]');
    }

    public function test_enterprise_named_zero_is_shown(): void
    {
        $data = $this->data();
        $data['destinations'][0]['location']['enterprise'] = '0';
        $id = $this->createProfileWithRoute($data);
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-route-row[data-route-id="'.$id.'"][data-route-enterprise="0"][data-route-street="Склад"][data-route-distance="10"]');
        self::assertSame('0', static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT enterprise FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_invalid_snils_is_rejected_and_input_is_preserved(): void
    {
        $data = $this->data();
        $data['snils'] = '112-233-445 96';
        $this->post($data);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Неверная контрольная сумма СНИЛС.');
        self::assertSelectorExists('input[name="snils"][value="112-233-445 96"]');
        self::assertSelectorExists('input[name="lastName"][value="Иванов"]');
        self::assertSelectorExists('input[name="firstName"][value="Иван"]');
        self::assertSelectorExists('input[name="middleName"][value="Иванович"]');

        $data['snils'] = '123';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'СНИЛС из 11 цифр');
        self::assertSelectorExists('input[name="snils"][value="123"]');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM waybills_driver_profile'));
    }

    public function test_missing_first_name_is_rejected_and_name_fields_are_preserved(): void
    {
        $data = $this->data();
        $data['firstName'] = '';
        $this->post($data);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Фамилия и имя обязательны.');
        self::assertSelectorExists('input[name="lastName"][value="Иванов"]');
        self::assertSelectorExists('input[name="firstName"][value=""]');
        self::assertSelectorExists('input[name="middleName"][value="Иванович"]');
    }

    public function test_invalid_license_is_rejected_and_input_is_preserved(): void
    {
        $data = $this->data();
        $data['licenseNumber'] = '77 АБ 123456';
        $this->post($data);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'водительского удостоверения');
        self::assertSelectorExists('input[name="licenseNumber"][value="77 АБ 123456"]');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM waybills_driver_profile'));
    }

    #[DataProvider('invalidDistances')]
    public function test_invalid_distances_are_rejected_by_the_server(string $distance): void
    {
        $data = $this->data();
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $data['base']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            ...$data['destinations'][0]['location'],
            '_token' => $this->csrfToken('waybills_route_destination'),
            'action' => 'save_destination',
            'distance' => $distance,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="distance"][value="'.$distance.'"]');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_profile'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM waybills_location WHERE street = 'Склад'"));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDistances(): iterable
    {
        yield 'text' => ['ывапмвап'];
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'infinite' => ['1e999'];
    }

    public function test_invalid_calendar_date_is_rejected_by_the_server(): void
    {
        $data = $this->data();
        $data['licenseIssuedAt'] = '2026-02-30';
        $this->post($data);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Укажите корректную дату выдачи удостоверения.');
    }

    public function test_invalid_csrf_does_not_save_or_change_rows(): void
    {
        $this->token = 'invalid';
        $this->post($this->data());
        self::assertResponseStatusCodeSame(403);
        $this->post($this->data() + ['action' => 'add']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/cabinet/waybills/profile');
        self::assertSelectorTextContains('body', 'ещё не создана');
    }

    public function test_other_user_sees_only_their_own_profile(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $other = new User(new Email('driver-other-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        (new \ReflectionProperty($other, 'roles'))->setValue($other, ['ROLE_ADMIN']);
        $em->persist($other);
        $em->flush();
        $this->client->loginUser($other);
        $this->client->request('GET', '/cabinet/waybills/profile');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'ещё не создана');
        self::assertSelectorTextNotContains('body', 'Иванов Иван');
    }

    public function test_user_without_access_cannot_edit_another_users_location(): void
    {
        $data = $this->data();
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $data['base']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            ...$data['destinations'][0]['location'],
            '_token' => $this->csrfToken('waybills_route_destination'),
            'action' => 'save_destination',
            'distance' => '10',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $id = $connection->fetchOne('SELECT location_id FROM waybills_driver_destination');
        self::assertIsString($id);
        $other = new User(new Email('location-other-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        $em->persist($other);
        $em->flush();
        $this->client->loginUser($other);

        $this->client->request('GET', '/cabinet/waybill/locations/'.$id.'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, ['_token' => $this->csrfToken('waybill_location_edit'), 'location' => ['street' => 'Подмена']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_point_save_is_independent_from_unsaved_profile(): void
    {
        $destinationId = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $form = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertSelectorExists('noscript a[href="/cabinet/waybill/locations/'.$id.'/edit"]');
        $form['lastName'] = 'Петров';
        $this->editLocationWithoutJs($id, ['street' => 'Новая база']);
        self::assertResponseRedirects();
        self::assertSame('Новая база', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$destinationId]));

        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', $form);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$destinationId]));
    }

    public function test_profile_save_uses_location_reference_without_snapshot_proof(): void
    {
        $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $id, 'street' => 'Новая база']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertSame('База', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));
    }

    public function test_saved_points_submit_as_references_without_javascript(): void
    {
        $destinationId = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $baseId = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $baseId]]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        $form = $crawler->filter('noscript form input[name="originalLocationId"][value="'.$destinationId.'"]')->ancestors()->filter('form')->form();
        $form['distance'] = '33';
        $this->client->submit($form);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        self::assertSame('База', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$baseId]));
        self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$destinationId]));
        self::assertSame(33, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$destinationId]));
    }

    public function test_destination_validation_preserves_reference_and_unsaved_distance(): void
    {
        $destinationId = $this->createProfileWithRoute();
        $values = [...$this->data()['destinations'][0]['location'], 'id' => $destinationId, 'originalLocationId' => $destinationId, 'index' => '0',
            '_token' => $this->csrfToken('waybills_route_destination'), 'action' => 'save_destination', 'distance' => 'ошибка'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="id"][value="'.$destinationId.'"]');
        self::assertSelectorExists('input[name="originalLocationId"][value="'.$destinationId.'"]');
        self::assertSelectorExists('input[name="distance"][value="ошибка"]');
        self::assertSelectorTextContains('body', 'Склад');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$destinationId]));
        $values['distance'] = '15';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        self::assertSame(15, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$destinationId]));
    }

    public function test_selected_catalog_point_is_restored_on_validation_error(): void
    {
        $this->createProfileWithRoute();
        $this->client->request('POST', '/cabinet/waybill/locations/quick', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            '_token' => $this->csrfToken('waybill_location_quick'),
            'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Выбранная', 'house' => '7',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', [
            '_token' => $this->token, 'base' => ['id' => $location['id'], 'cityType' => 'invalid'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="base[street]"][value="Выбранная"]');
        self::assertSelectorExists('input[name="base[id]"][value="'.$location['id'].'"]');
        self::assertSelectorTextContains('.alert-danger', 'Некорректный тип населённого пункта.');
    }

    public function test_foreign_profile_location_cannot_be_selected_as_base(): void
    {
        $data = $this->data();
        $data['base']['street'] = 'Секретная улица первого водителя';
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $data['base']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $foreignId = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $foreignProfileId = $connection->fetchOne('SELECT id FROM waybills_driver_profile');
        self::assertIsString($foreignId);

        $other = new User(new Email('other-profile-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        (new \ReflectionProperty($other, 'roles'))->setValue($other, ['ROLE_ADMIN']);
        $em->persist($other);
        $em->flush();
        $this->client->loginUser($other);
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $this->token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $foreignId]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('Секретная улица первого водителя', (string) $this->client->getResponse()->getContent());
        self::assertNull($connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile WHERE id <> ?', [$foreignProfileId]));
        self::assertSame($foreignId, $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile WHERE id = ?', [$foreignProfileId]));

        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => ['id' => $foreignId, 'cityType' => 'invalid']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('Секретная улица первого водителя', (string) $this->client->getResponse()->getContent());
        self::assertNull($connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile WHERE id <> ?', [$foreignProfileId]));
    }

    public function test_foreign_profile_location_cannot_be_added_as_destination(): void
    {
        $data = $this->data();
        $data['destinations'][0]['location']['enterprise'] = 'Уникальное чужое предприятие';
        $foreignId = $this->createProfileWithRoute($data);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $other = new User(new Email('destination-other-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        (new \ReflectionProperty($other, 'roles'))->setValue($other, ['ROLE_ADMIN']);
        $em->persist($other);
        $em->flush();
        $this->client->loginUser($other);
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $this->token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $this->post($this->data());
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $this->csrfToken('waybills_route_destination'), 'id' => $foreignId,
            'distance' => '25', 'action' => 'save_destination',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$foreignId]));
        self::assertStringNotContainsString('Уникальное чужое предприятие', (string) $this->client->getResponse()->getContent());
    }

    public function test_switching_tabs_without_javascript_does_not_save_other_profile_input(): void
    {
        $id = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['lastName'] = 'Петров';
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base&change=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[name="base[id]"]');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-route-row[data-route-id="'.$id.'"][data-route-distance="10"]');
        $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=driver');
        self::assertSelectorExists('input[name="lastName"][value="Иванов"]');
    }

    public function test_async_destination_edit_requires_original_id_not_snapshot(): void
    {
        $locationId = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $payload = [
            '_token' => $this->csrfToken('waybills_route_destination'),
            'index' => '0',
            'id' => $locationId,
            'distance' => '10',
            'country' => 'Россия',
            'city' => 'Москва',
            'cityType' => 'city',
            'street' => 'Изменённая улица',
            'house' => '2',
            'enterprise' => '',
        ];

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseStatusCodeSame(422);
        $payload['originalLocationId'] = $locationId;
        $payload['distance'] = '23';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(23, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$locationId]));
        self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$locationId]));
    }

    public function test_async_destination_responses_preserve_selected_ids(): void
    {
        $id = $this->createProfileWithRoute();
        $token = $this->csrfToken('waybills_route_destination');
        $deleteToken = $this->csrfToken('delete');
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];

        $this->client->request('GET', '/cabinet/waybills/profile/destinations', server: $headers);
        self::assertResponseIsSuccessful();
        $initial = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $initial['result']);
        self::assertSame(1, $initial['data']['count']);
        $selection = ['selectionMode' => 'include', 'selectionJson' => json_encode([$id])];

        $point = ['_token' => $token, 'index' => '', 'distance' => '15', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Новая', 'house' => '3', ...$selection];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseIsSuccessful();
        $added = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $added['result']);
        self::assertSame(2, $added['data']['count']);
        self::assertSame(1, $added['data']['selectedCount']);

        $this->client->request('GET', '/cabinet/waybills/profile/destinations', $selection, server: $headers);
        $recovered = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $recovered['data']['selectedCount']);
        self::assertSame([$id], json_decode($recovered['data']['selectionJson'], true));

        $point['index'] = '0';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseStatusCodeSame(422);
        $error = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('error', $error['result']);
        self::assertNotEmpty($error['message']);
        $point['originalLocationId'] = $id;
        $point['id'] = $id;
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseIsSuccessful();
        $updated = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $updated['data']['selectedCount']);

        $this->client->request('POST', '/cabinet/waybills/profile/destinations/0', ['_token' => $deleteToken, 'locationId' => $id, ...$selection], server: $headers);
        self::assertResponseIsSuccessful();
        $deleted = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $deleted['data']['count']);
        self::assertSame(0, $deleted['data']['selectedCount']);

        $point['_token'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseStatusCodeSame(403);
    }

    public function test_async_destination_distance_save_keeps_concurrently_edited_point(): void
    {
        $locationId = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        $proof = $crawler->filter('.wb-route-row[data-route-id="'.$locationId.'"]')->attr('data-route-proof');
        self::assertNotEmpty($proof);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Внешнее изменение', $locationId]);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $this->csrfToken('waybills_route_destination'),
            'locationProof' => $proof,
            'index' => '0',
            'id' => $locationId,
            'originalLocationId' => $locationId,
            'distance' => '25',
            'country' => 'Россия',
            'city' => 'Москва',
            'cityType' => 'city',
            'street' => 'Склад',
            'house' => '2',
            'enterprise' => '',
        ], server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame('Внешнее изменение', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$locationId]));
        self::assertSame(25, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$locationId]));
    }

    public function test_location_page_preserves_id_input_and_requires_explicit_repeated_conflict_confirmation(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $url = '/cabinet/waybill/locations/'.$id.'/edit';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $values = $crawler->filter('#location-page-form')->form()->getPhpValues();
        $values['location']['street'] = 'Моя улица';
        $values['location']['streetType'] = 'avenue';
        $values['location']['latitude'] = '0';
        $values['location']['longitude'] = '0';
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Первая правка', $id]);
        $crawler = $this->client->request('POST', $url, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Первая правка');
        self::assertSelectorTextContains('body', 'Моя улица');
        self::assertSelectorTextContains('body', 'Широта: 0');
        self::assertSelectorExists('select[name="location[streetType]"] option[value="avenue"][selected]');
        $confirmed = $crawler->filter('#location-conflict-confirm')->form()->getPhpValues();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Вторая правка', $id]);
        $crawler = $this->client->request('POST', $url, $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Вторая правка');
        self::assertSelectorTextContains('body', 'Моя улица');
        self::assertSame('Вторая правка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        $confirmed = $crawler->filter('#location-conflict-confirm')->form()->getPhpValues();
        $confirmed['location']['street'] = 'Подмена';
        $this->client->request('POST', $url, $confirmed);
        self::assertResponseRedirects($url);
        self::assertSame('Моя улица', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne('SELECT location_id FROM waybills_driver_destination'));
        $this->client->request('POST', $url, $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Исходные данные устарели');
        self::assertSame('Моя улица', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_location_page_merges_partial_input_with_each_reviewed_current_version(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $url = '/cabinet/waybill/locations/'.$id.'/edit';
        $crawler = $this->client->request('GET', $url);
        $values = $crawler->filter('#location-page-form')->form()->getPhpValues();
        $values['location'] = ['enterprise' => 'Моё предприятие'];
        $connection->executeStatement('UPDATE waybills_location SET latitude = ?, longitude = ?, street_type = ? WHERE id = ?', [1, 2, 'avenue', $id]);
        $crawler = $this->client->request('POST', $url, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#location-review-result', 'Широта: 1');
        self::assertSelectorTextContains('#location-review-result', 'Долгота: 2');
        self::assertSelectorTextContains('#location-review-result', 'Тип улицы: avenue');
        self::assertSelectorTextContains('#location-review-result', 'Предприятие: Моё предприятие');
        $confirmed = $crawler->filter('#location-conflict-confirm')->form()->getPhpValues();
        $connection->executeStatement('UPDATE waybills_location SET latitude = ?, longitude = ?, house = ? WHERE id = ?', [3, 4, '9', $id]);
        $crawler = $this->client->request('POST', $url, $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#location-review-result', 'Широта: 3');
        self::assertSelectorTextContains('#location-review-result', 'Долгота: 4');
        self::assertSelectorTextContains('#location-review-result', 'Дом: 9');
        self::assertSelectorTextContains('#location-review-result', 'Предприятие: Моё предприятие');
        $this->client->request('POST', $url, $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextNotContains('body', 'Подтверждение устарело');
        $confirmed = $crawler->filter('#location-conflict-confirm')->form()->getPhpValues();
        $this->client->request('POST', $url, $confirmed);
        self::assertResponseRedirects($url);
        $saved = $connection->fetchAssociative('SELECT latitude, longitude, street_type, house, enterprise FROM waybills_location WHERE id = ?', [$id]);
        self::assertEquals(3, $saved['latitude']);
        self::assertEquals(4, $saved['longitude']);
        self::assertSame('avenue', $saved['street_type']);
        self::assertSame('9', $saved['house']);
        self::assertSame('Моё предприятие', $saved['enterprise']);
    }

    public function test_location_page_keeps_invalid_input_and_rejects_invalid_csrf(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $url = '/cabinet/waybill/locations/'.$id.'/edit';
        $crawler = $this->client->request('GET', $url);
        $values = $crawler->filter('#location-page-form')->form()->getPhpValues();
        $forged = $values;
        $forged['location']['street'] = 'Подмена';
        $forged['locationProof'] = 'invalid';
        $this->client->request('POST', $url, $forged);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        $values['location']['latitude'] = '0';
        $values['location']['longitude'] = '';
        $this->client->request('POST', $url, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="location[latitude]"][value="0"]');
        self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        $values['_token'] = 'invalid';
        $this->client->request('POST', $url, $values);
        self::assertResponseStatusCodeSame(403);
    }

    public function test_destination_distance_without_js_keeps_separately_edited_location(): void
    {
        $id = $this->createProfileWithRoute();
        $payload = ['id' => $id, '_token' => $this->csrfToken('waybills_route_destination'), 'originalLocationId' => $id, 'index' => '0', 'distance' => '25', 'latitude' => '0', 'longitude' => '0'];
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Первая правка', $id]);

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseRedirects();
        self::assertSame('Первая правка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame(25, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
        $this->editLocationWithoutJs($id, ['street' => 'Вторая правка', 'latitude' => '0', 'longitude' => '0']);
        self::assertResponseRedirects();
        self::assertSame('Вторая правка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertEquals(0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_ambiguous_destination_id_cannot_change_or_delete_a_row(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('waybills_driver_destination', ['id' => (string) Uuid::v7(), 'location_id' => $id, 'distance' => 20]);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $payload = ['id' => $id, '_token' => $this->csrfToken('waybills_route_destination'), 'originalLocationId' => $id, 'index' => '0', 'distance' => '77'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$id, ['_token' => $this->csrfToken('delete')], server: $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([10, 20], array_map('intval', $connection->fetchFirstColumn('SELECT distance FROM waybills_driver_destination WHERE location_id = ? ORDER BY distance', [$id])));
    }

    public function test_deleting_a_destination_preserves_other_selected_id(): void
    {
        $data = $this->data();
        $data['destinations'][] = ['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Вторая', 'house' => '1'], 'distance' => '20'];
        $data['destinations'][] = ['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Третья', 'house' => '1'], 'distance' => '30'];
        $this->createProfileWithRoute($data);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne("SELECT id FROM waybills_location WHERE street = 'Вторая'");
        $selectedId = $connection->fetchOne("SELECT id FROM waybills_location WHERE street = 'Третья'");
        self::assertIsString($id);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$id, [
            '_token' => $this->csrfToken('delete'),
            'selectionMode' => 'include',
            'selectionJson' => json_encode([$selectedId]),
        ], server: $headers);
        self::assertResponseIsSuccessful();
        $deleted = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $deleted['data']['count']);
        self::assertSame(1, $deleted['data']['selectedCount']);
        self::assertSame('include', $deleted['data']['selectionMode']);
        self::assertSame([$selectedId], json_decode($deleted['data']['selectionJson'], true));
        self::assertSame('Третья', $connection->fetchOne('SELECT l.street FROM waybills_driver_destination d JOIN waybills_location l ON l.id = d.location_id WHERE d.location_id = ?', [$selectedId]));
    }

    public function test_deleting_a_destination_by_id_does_not_delete_other_rows(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $this->csrfToken('waybills_route_destination'),
            'distance' => '15', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Новая', 'house' => '1',
        ], server: $headers);
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$id, ['_token' => $this->csrfToken('delete')], server: $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame('Новая', $connection->fetchOne('SELECT l.street FROM waybills_driver_destination d JOIN waybills_location l ON l.id = d.location_id'));
        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$id, ['_token' => $this->csrfToken('delete')], server: $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
    }

    public function test_stale_index_updates_and_deletes_only_the_requested_id(): void
    {
        $data = $this->data();
        $data['destinations'][] = ['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Вторая', 'house' => '1'], 'distance' => '20'];
        $this->createProfileWithRoute($data);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $first = $connection->fetchOne("SELECT id FROM waybills_location WHERE street = 'Склад'");
        $second = $connection->fetchOne("SELECT id FROM waybills_location WHERE street = 'Вторая'");
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=destinations');
        $staleIndex = $crawler->filter('.wb-route-row[data-route-id="'.$first.'"]')->attr('data-route-index');
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $payload = ['id' => $second, '_token' => $this->csrfToken('waybills_route_destination'), 'originalLocationId' => $second, 'index' => $staleIndex, 'distance' => '77'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$first]));
        self::assertSame(77, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$second]));

        $this->client->request('POST', '/cabinet/waybills/profile/destinations/'.$staleIndex, ['_token' => $this->csrfToken('delete'), 'locationId' => $second], server: $headers);
        self::assertResponseIsSuccessful();
        self::assertSame($first, $connection->fetchOne('SELECT location_id FROM waybills_driver_destination'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
    }

    public function test_locked_profile_is_refreshed_if_it_was_already_loaded(): void
    {
        $this->createProfileWithRoute();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(DriverProfile::class)->findAll()[0];
        self::assertSame(10, $profile->getDestinations()[0]->distance);
        $em->getConnection()->executeStatement('UPDATE waybills_driver_destination SET distance = 99');
        $repository = static::getContainer()->get(DriverProfileRepositoryInterface::class);
        $locked = $repository->withLockedOwner($profile->getOwnerId(), static fn (?DriverProfile $locked): ?DriverProfile => $locked);

        self::assertInstanceOf(DriverProfile::class, $locked);
        self::assertSame(99, $locked->getDestinations()[0]->distance);
    }

    public function test_driver_save_does_not_overwrite_a_separately_added_destination(): void
    {
        $id = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $original = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $original['lastName'] = 'Петров';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $this->csrfToken('waybills_route_destination'), 'action' => 'save_destination',
            'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Вторая', 'house' => '1', 'distance' => '99',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', $original);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_destination'));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
        self::assertSame(99, (int) $connection->fetchOne("SELECT d.distance FROM waybills_driver_destination d JOIN waybills_location l ON l.id = d.location_id WHERE l.street = 'Вторая'"));
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_profile_save_preserves_concurrent_location_edit_and_submitted_fields(): void
    {
        $id = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['lastName'] = 'Петров';
        // Чужие поля старой общей формы не должны менять маршрут.
        $values['destinations'][0]['location']['street'] = 'Моя улица';
        $values['destinations'][0]['distance'] = '25';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Изменено в другой вкладке', $id]);

        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame('Изменено в другой вкладке', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
    }

    public function test_profile_csrf_rejects_tampering_after_location_changes(): void
    {
        $id = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['lastName'] = 'Петров';
        $values['destinations'][0]['location']['street'] = 'Моя улица';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Первое изменение', $id]);
        $tampered = $values;
        $tampered['_token'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $tampered);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Первое изменение', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));

        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Второе изменение', $id]);
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        self::assertSame('Второе изменение', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_replacing_base_does_not_overwrite_a_concurrently_changed_point(): void
    {
        $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $baseId = $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile');
        $base = $this->data()['base'];
        $base['street'] = 'Моя новая база';
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Актуальная база', $baseId]);
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $base]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertSame('Актуальная база', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$baseId]));
        self::assertSame('Моя новая база', $connection->fetchOne('SELECT l.street FROM waybills_location l JOIN waybills_driver_profile p ON p.base_location_id = l.id'));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_selecting_changed_catalog_point_uses_its_current_state(): void
    {
        $this->createProfileWithRoute();
        $this->client->request('POST', '/cabinet/waybill/locations/quick', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            '_token' => $this->csrfToken('waybill_location_quick'),
            'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Выбранная точка', 'house' => '7',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        $base = [
            'id' => $location['id'], 'locationProof' => $location['approvalProof'], 'country' => $location['country'],
            'city' => $location['city'], 'cityType' => $location['cityType'], 'street' => $location['street'],
            'house' => $location['house'], 'enterprise' => '',
        ];
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Новое имя выбранной точки', $location['id']]);
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $base]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertSame($location['id'], $connection->fetchOne('SELECT base_location_id FROM waybills_driver_profile'));
        self::assertSame('Новое имя выбранной точки', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$location['id']]));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_changing_base_without_js_preserves_saved_driver_and_destination(): void
    {
        $id = $this->createProfileWithRoute();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base&change=1');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#driver-route form')->form()->getPhpValues();
        $form['base'] = ['country' => 'Россия', 'cityType' => 'city', 'city' => 'Казань', 'street' => 'Новая', 'house' => '1'];
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', $form);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertSame('Казань', $connection->fetchOne('SELECT l.city FROM waybills_driver_profile p JOIN waybills_location l ON l.id = p.base_location_id'));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame(10, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
    }

    public function test_driver_save_does_not_overwrite_a_later_route_distance_change(): void
    {
        $id = $this->createProfileWithRoute();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['lastName'] = 'Петров';
        $values['destinations'][0]['distance'] = '25';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Изменённая точка', $id]);
        $connection->executeStatement('UPDATE waybills_driver_destination SET distance = 99 WHERE location_id = ?', [$id]);
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        self::assertSame(99, (int) $connection->fetchOne('SELECT distance FROM waybills_driver_destination WHERE location_id = ?', [$id]));
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame('Изменённая точка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
    }

    /** @return array{lastName: string, firstName: string, middleName: string, licenseNumber: string, licenseIssuedAt: string, snils: string, base: array<string, string>, destinations: list<array{location: array<string, string>, distance: string}>} */
    private function data(): array
    {
        return [
            'lastName' => 'Иванов', 'firstName' => 'Иван', 'middleName' => 'Иванович', 'licenseNumber' => '12 34 567890', 'licenseIssuedAt' => '2020-01-01',
            'snils' => '112-233-445 95',
            'base' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'База', 'house' => '1'],
            'destinations' => [['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Склад', 'house' => '2', 'enterprise' => '  Предприятие  '], 'distance' => '10']],
        ];
    }

    /**
     * Токен CSRF вне HTTP-запроса: SessionTokenStorage требует текущий запрос,
     * поэтому на время генерации подставляем запрос с сессией клиента.
     */
    private function csrfToken(string $id): string
    {
        $container = static::getContainer();
        $stack = $container->get(RequestStack::class);
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        $session = $container->get('session.factory')->createSession();
        if (null !== $cookie) {
            $session->setId($cookie->getValue());
        }
        $session->start();
        $request = Request::create('/');
        $request->setSession($session);
        $stack->push($request);
        try {
            return $container->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $session->save();
            $stack->pop();
        }
    }

    /** @param array<string, mixed> $data */
    private function post(array $data): void
    {
        $this->client->request('POST', '/cabinet/waybills/profile/edit', ['_token' => $this->token] + $data);
    }

    /** @param array<string, mixed>|null $data */
    private function createProfileWithRoute(?array $data = null): string
    {
        $data ??= $this->data();
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', ['_token' => $this->token, 'base' => $data['base']]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        foreach ($data['destinations'] as $destination) {
            $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
                ...$destination['location'],
                '_token' => $this->csrfToken('waybills_route_destination'),
                'action' => 'save_destination',
                'distance' => $destination['distance'],
            ]);
            self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=destinations');
        }

        $id = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT location_id FROM waybills_driver_destination ORDER BY id LIMIT 1');
        self::assertIsString($id);

        return $id;
    }

    /** @param array<string, string> $changes */
    private function editLocationWithoutJs(string $id, array $changes): void
    {
        $url = '/cabinet/waybill/locations/'.$id.'/edit';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $values = $crawler->filter('#location-page-form')->form()->getPhpValues();
        $values['location'] = [...$values['location'], ...$changes];
        $this->client->request('POST', $url, $values);
    }
}
