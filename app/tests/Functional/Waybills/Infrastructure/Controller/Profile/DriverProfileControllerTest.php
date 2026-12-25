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
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use App\Waybills\Application\Service\RouteSnapshotSigner;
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
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261122000000::class, Version20261130000000::class, Version20261210000000::class, Version20261212000000::class] as $migrationClass) {
            $migration = new $migrationClass($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $connection->executeQuery($sql, $query->getParameters(), $query->getTypes());
            }
        }
        $connection->executeStatement('ALTER TABLE pg_temp.waybills_location ADD COLUMN street_type TEXT');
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
        $data['destinations'][0]['distance'] = 'не число';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('select[name="base[streetType]"] option[value="street"][selected]');
        self::assertSelectorExists('input[name="base[latitude]"][value="0"]');
        self::assertSelectorExists('select[name="destinations[0][location][streetType]"] option[value="avenue"][selected]');
        self::assertSelectorExists('input[name="destinations[0][location][longitude]"][value="60.6"]');

        $data['destinations'][0]['distance'] = '10';
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $this->client->request('GET', '/cabinet/waybills/profile/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="base[streetType]"] option[value="street"][selected]');
        self::assertSelectorExists('input[name="base[house]"][value="1, корп. 2"]');
        self::assertSelectorExists('input[name="base[latitude]"][value="0"]');
        self::assertSelectorExists('input[name="base[longitude]"][value="0"]');
        self::assertSelectorExists('select[name="destinations[0][location][streetType]"] option[value="avenue"][selected]');
        self::assertSelectorExists('input[name="destinations[0][location][latitude]"][value="56.8"]');
        self::assertSelectorExists('input[name="destinations[0][location][longitude]"][value="60.6"]');
    }

    public function test_create_view_edit_and_server_side_rows_without_javascript(): void
    {
        self::assertSelectorExists('form#driver-profile-form > section#driver-details.wb-card');
        self::assertSelectorExists('#driver-details .wb-field input[name="lastName"][required]');
        self::assertSelectorExists('input[name="lastName"][required]');
        self::assertSelectorExists('input[name="firstName"][required]');
        self::assertSelectorExists('input[name="middleName"]:not([required])');
        self::assertSelectorExists('form#driver-profile-form > section#driver-route input[name="base[country]"]');
        self::assertSelectorExists('#driver-route [data-route-destination-modal-target="baseCard"][hidden]');
        self::assertSelectorExists('#driver-route [data-route-destination-modal-target="baseFields"]:not([hidden]) input[name="base[country]"]');
        self::assertSelectorExists('#routeDestinationModal [data-route-destination-modal-target="distanceField"] input[name="distance"][required]');
        self::assertSelectorExists('#routeDestinationModal select[name="cityType"] option[value="city"][selected]');
        self::assertSelectorExists('#locationCreateModal select[data-location-create-modal-target="cityType"] option[value="city"][selected]');
        self::assertSelectorExists('input[name="licenseIssuedAt"][type="date"]');
        self::assertSelectorExists('input[name="licenseNumber"][data-controller="driver-license-mask"]');
        self::assertSelectorExists('input[name="snils"][inputmode="numeric"][data-controller="snils-mask"]');
        self::assertSelectorExists('form#driver-profile-form > section#driver-destinations > .wb-sec-head button.wb-add[type="submit"][name="action"][value="add"] .bi-plus-lg');
        self::assertSelectorExists('#driver-route .wb-field input[name="base[country]"]');
        self::assertSelectorCount(1, '#driver-route .wb-field-body > input[type="hidden"][name="base[id]"][data-location-fields-target="locationId"]');
        self::assertSelectorExists('#driver-route [data-location-fields-target="selectedIndicator"][hidden]');
        self::assertSelectorExists('input[name="base[country]"][value="Россия"]');
        self::assertSelectorExists('select[name="base[cityType]"] option[value="city"][selected]');
        $data = $this->data();
        $data['base']['country'] = 'Беларусь';
        $data['destinations'][0]['location']['country'] = '';
        $data['destinations'][0]['location']['cityType'] = 'selo';
        $data['destinations'][0]['distance'] = 'не число';
        $this->post($data + ['action' => 'add']);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '#driver-destinations > .wb-subcard');
        self::assertSelectorExists('input[name="destinations[1][location][city]"]');
        self::assertSelectorExists('input[name="base[country]"][value="Беларусь"]');
        self::assertSelectorExists('input[name="destinations[0][location][country]"][value=""]');
        self::assertSelectorExists('input[name="destinations[1][location][country]"][value="Россия"]');
        self::assertSelectorExists('select[name="destinations[1][location][cityType]"] option[value="city"][selected]');
        self::assertSelectorExists('select[name="destinations[0][location][cityType]"] option[value="selo"][selected]');
        self::assertSelectorExists('input[name="destinations[1][distance]"][type="text"][inputmode="numeric"]');
        self::assertSelectorExists('input[name="destinations[1][location][enterprise]"]');
        self::assertSelectorCount(1, '#driver-destinations .wb-field-body > input[type="hidden"][name="destinations[0][location][id]"][data-location-fields-target="locationId"]');
        self::assertSelectorExists('#driver-destinations button[type="submit"][name="action"][value="remove:1"][aria-label="Удалить направление"] .bi-trash');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="не число"]');
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('select[name="destinations[0][location][cityType]"] option[value="selo"][selected]');
        $data['destinations'][0]['location']['cityType'] = '';
        $data['base']['cityType'] = '';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorNotExists('select[name="destinations[0][location][cityType]"] option[selected]');
        self::assertSelectorNotExists('select[name="base[cityType]"] option[selected]');
        $data['destinations'][1] = ['location' => ['city' => 'Вторая точка', 'enterprise' => ''], 'distance' => '1'];
        $this->post($data + ['action' => 'remove:1']);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '#driver-destinations > .wb-subcard');
        self::assertSelectorNotExists('input[name="destinations[1][location][city]"]');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="не число"]');

        $data = $this->data();
        $data['licenseNumber'] = '77 аа 123456';
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $this->client->followRedirect();
        self::assertSelectorCount(1, '.wb-vehicle-grid .wb-vehicle');
        self::assertSelectorExists('.wb-topuser[href="/cabinet/waybills/profile/details"][data-bs-toggle="modal"][data-bs-target="#driverPreview"]');
        self::assertSelectorCount(1, '#driverPreview');
        self::assertSelectorExists('.wb-vehicle a[href="/cabinet/waybills/profile/details"][data-bs-target="#driverPreview"]');
        self::assertSelectorExists('.wb-vehicle-kebab[data-bs-toggle="dropdown"] .bi-three-dots-vertical');
        self::assertSelectorCount(1, '.wb-vehicle .dropdown-menu .dropdown-item');
        self::assertSelectorExists('.wb-vehicle .dropdown-menu a[href="/cabinet/waybills/profile/edit"]');
        self::assertSelectorTextContains('.wb-vehicle-driver', 'Автомобиль не выбран');
        self::assertSelectorCount(2, '#driverPreview .wb-view-sec');
        self::assertSelectorTextContains('.wb-kv-grid', 'Иванов Иван');
        self::assertSelectorNotExists('.wb-dir');
        self::assertSelectorNotExists('.wb-view-sec .kvi');
        self::assertSelectorTextContains('body', 'Иванов Иван');
        self::assertSelectorTextNotContains('body', 'Склад');
        self::assertSelectorTextNotContains('body', 'Предприятие');
        self::assertSelectorTextContains('body', '112-233-445 95');
        self::assertSelectorTextContains('body', '77 AA 123456');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame('Иван', $connection->fetchOne("SELECT driver_details->'fullName'->>'firstName' FROM waybills_driver_profile"));
        self::assertSame('Иванович', $connection->fetchOne("SELECT driver_details->'fullName'->>'middleName' FROM waybills_driver_profile"));
        self::assertSame('11223344595', $connection->fetchOne("SELECT driver_details->>'snils' FROM waybills_driver_profile"));
        self::assertSame('77AA123456', $connection->fetchOne("SELECT driver_details->>'licenseNumber' FROM waybills_driver_profile"));
        self::assertSame('10', $connection->fetchOne("SELECT route_settings->'destinations'->0->>'distance' FROM waybills_driver_profile"));
        self::assertSame('Предприятие', $connection->fetchOne("SELECT route_settings->'destinations'->0->>'enterprise' FROM waybills_driver_profile"));
        $this->client->request('GET', '/cabinet/waybills/profile/details');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-kv-grid', 'Иванов Иван');
        self::assertSelectorExists('a[href="/cabinet/waybills/profile/edit"]');
        self::assertSelectorNotExists('.wb-dir');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $this->token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $signature = (string) $crawler->filter('input[name="snapshotSignature"]')->attr('value');
        self::assertNotSame('', $signature);
        self::assertSelectorNotExists('input[name="vehicleId"]');
        self::assertSelectorExists('input[name="snils"][value="112-233-445 95"]');
        self::assertSelectorExists('input[name="lastName"][value="Иванов"]');
        self::assertSelectorExists('input[name="firstName"][value="Иван"]');
        self::assertSelectorExists('input[name="middleName"][value="Иванович"]');
        self::assertSelectorExists('input[name="licenseNumber"][value="77 AA 123456"]');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="10"]');
        self::assertSelectorExists('input[name="destinations[0][location][enterprise]"][value="Предприятие"]');
        $data['lastName'] = 'Петров';
        $data['firstName'] = 'Пётр';
        $data['middleName'] = '';
        $data['destinations'][0]['location']['street'] = 'Клиент';
        $data['destinations'][0]['location']['enterprise'] = '';
        $this->post($data + ['snapshotSignature' => $signature]);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Петров Пётр');
        self::assertSelectorTextNotContains('body', 'Клиент');
        self::assertSelectorNotExists('.wb-dir-ent');
        self::assertSelectorTextNotContains('body', 'Предприятие');
        self::assertSame('null', $connection->fetchOne("SELECT (route_settings->'destinations'->0->'enterprise')::text FROM waybills_driver_profile"));
    }

    public function test_switching_existing_base_preserves_previous_location_and_coordinates(): void
    {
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

        $data = $this->data();
        $data['destinations'] = [];
        $data['base'] = ['id' => $locationIds[0], 'country' => 'Россия', 'city' => 'База A', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''];
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $signature = (string) $crawler->filter('input[name="snapshotSignature"]')->attr('value');
        self::assertNotSame('', $signature);

        $data['base'] = ['id' => $locationIds[1], 'title' => 'Россия, г. База B, Транспортная, 1', 'country' => 'Россия', 'city' => 'База B', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''];
        $this->post($data + ['snapshotSignature' => $signature]);
        self::assertResponseRedirects('/cabinet/waybills/profile');

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $previousLocation = $connection->fetchAssociative('SELECT city, latitude, longitude FROM waybills_location WHERE id = ?', [$locationIds[0]]);
        self::assertEquals(['city' => 'База A', 'latitude' => 56.8, 'longitude' => 60.6], $previousLocation);
        self::assertSame($locationIds[1], $connection->fetchOne("SELECT route_settings->'base'->>'id' FROM waybills_driver_profile"));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_location'));

        $this->client->request('GET', '/cabinet/waybills/profile/edit');
        self::assertSelectorExists('#driver-route [data-location-fields-target="locationId"][value="'.$locationIds[1].'"]');
        self::assertSelectorExists('#driver-route [data-location-fields-target="selectedIndicator"]:not([hidden])');
    }

    public function test_profile_coordinates_update_clear_and_legacy_form_preserves_them(): void
    {
        $data = $this->data();
        $data['base']['latitude'] = '56.8';
        $data['base']['longitude'] = '60.6';
        $this->post($data);
        self::assertResponseRedirects();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $id = $values['base']['id'];
        $values['base']['latitude'] = '0';
        $values['base']['longitude'] = '0';
        $this->post($values);
        self::assertResponseRedirects();
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne("SELECT route_settings->'base'->>'id' FROM waybills_driver_profile"));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        unset($values['base']['latitude'], $values['base']['longitude']);
        $this->post($values);
        self::assertResponseRedirects();
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['base']['latitude'] = '';
        $values['base']['longitude'] = '';
        $this->post($values);
        self::assertResponseRedirects();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne("SELECT route_settings->'base'->>'id' FROM waybills_driver_profile"));
    }

    public function test_destination_coordinates_and_legacy_submission(): void
    {
        $data = $this->data();
        $data['destinations'][0]['location']['latitude'] = '56.8';
        $data['destinations'][0]['location']['longitude'] = '60.6';
        $this->post($data);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $form = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $location = $form['destinations'][0]['location'];
        $id = $location['id'];
        $payload = [...$location, '_token' => $this->csrfToken('waybills_route_destination'), 'snapshotSignature' => $form['snapshotSignature'], 'index' => '0', 'distance' => '10'];
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        unset($payload['latitude'], $payload['longitude']);
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertEquals(56.8, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $form = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $payload = [...$form['destinations'][0]['location'], '_token' => $this->csrfToken('waybills_route_destination'), 'snapshotSignature' => $form['snapshotSignature'], 'index' => '0', 'distance' => '10', 'latitude' => '0', 'longitude' => '0'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseIsSuccessful();
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame($id, $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile"));
    }

    public function test_one_changed_duplicate_destination_updates_both_links(): void
    {
        $data = $this->data();
        $data['destinations'][] = $data['destinations'][0];
        $data['destinations'][1]['distance'] = '20';
        $this->post($data);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $id = $values['destinations'][0]['location']['id'];
        self::assertSame($id, $values['destinations'][1]['location']['id']);
        $values['destinations'][1]['location']['latitude'] = '0';
        $values['destinations'][1]['location']['longitude'] = '0';
        $this->post($values);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        foreach ($values['destinations'] as $destination) {
            self::assertSame($id, $destination['location']['id']);
            self::assertEquals(0.0, $destination['location']['latitude']);
            self::assertEquals(0.0, $destination['location']['longitude']);
        }
    }

    public function test_conflicting_duplicate_changes_do_not_update_the_location(): void
    {
        $data = $this->data();
        $data['destinations'][] = $data['destinations'][0];
        $this->post($data);
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $id = $values['destinations'][0]['location']['id'];
        $values['destinations'][0]['location']['latitude'] = '1';
        $values['destinations'][0]['location']['longitude'] = '2';
        $values['destinations'][1]['location']['latitude'] = '3';
        $values['destinations'][1]['location']['longitude'] = '4';
        $this->post($values);
        self::assertResponseStatusCodeSame(422);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_profile_rolls_back_a_point_update_when_another_proof_is_missing(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $id = $values['destinations'][0]['location']['id'];
        $values['destinations'][0]['location']['latitude'] = '1';
        $values['destinations'][0]['location']['longitude'] = '2';
        $values['base']['latitude'] = '3';
        $values['base']['longitude'] = '4';
        unset($values['base']['locationProof']);
        $this->post($values);
        self::assertResponseStatusCodeSame(422);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_catalog_edit_uses_same_proof_and_coordinate_rules(): void
    {
        $data = $this->data();
        $data['base']['latitude'] = '56.8';
        $data['base']['longitude'] = '60.6';
        $this->post($data);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $location = $crawler->filter('#driver-profile-form')->form()->getPhpValues()['base'];
        $id = $location['id'];
        $payload = [...$location, '_token' => $this->csrfToken('waybill_location_edit')];
        unset($payload['latitude'], $payload['longitude']);
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertEquals(56.8, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $location = $crawler->filter('#driver-profile-form')->form()->getPhpValues()['base'];
        $payload = [...$location, '_token' => $this->csrfToken('waybill_location_edit'), 'latitude' => '0', 'longitude' => '0'];
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseIsSuccessful();
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        $payload['latitude'] = '1';
        $payload['longitude'] = '2';
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertEquals(0.0, $connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $location = $crawler->filter('#driver-profile-form')->form()->getPhpValues()['base'];
        $payload = [...$location, '_token' => $this->csrfToken('waybill_location_edit'), 'latitude' => '', 'longitude' => ''];
        $this->client->request('POST', '/cabinet/waybill/locations/'.$id, $payload);
        self::assertResponseIsSuccessful();
        self::assertNull($connection->fetchOne('SELECT latitude FROM waybills_location WHERE id = ?', [$id]));
        self::assertNull($connection->fetchOne('SELECT longitude FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_invalid_values_are_preserved_and_domain_errors_shown(): void
    {
        $data = $this->data();
        $data['destinations'][0]['distance'] = 'не число';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Укажите целое число километров для расстояния.');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="не число"]');
        self::assertSelectorExists('input[name="destinations[0][location][enterprise]"][value="  Предприятие  "]');
        self::assertSelectorNotExists('input[name="vehicleId"]');

        $data['destinations'][0]['distance'] = '0';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="0"]');

        $data['licenseIssuedAt'] = 'ошибка';
        $this->post($data);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="licenseIssuedAt"][value="ошибка"]');
    }

    public function test_enterprise_named_zero_is_shown(): void
    {
        $data = $this->data();
        $data['destinations'][0]['location']['enterprise'] = '0';
        $this->post($data);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $this->client->request('GET', '/cabinet/waybills/profile/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="destinations[0][location][enterprise]"][value="0"]');
        self::assertSelectorExists('input[name="destinations[0][location][street]"][value="Склад"]');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="10"]');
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
        $data['destinations'][0]['distance'] = $distance;
        $this->post($data);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('form [role="alert"]');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="'.$distance.'"]');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM waybills_driver_profile'));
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
        self::assertResponseRedirects('/cabinet/waybills/profile');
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

    public function test_profile_save_requires_signed_route_and_location_snapshots(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        self::assertNotEmpty($values['snapshotSignature']);
        self::assertNotEmpty($values['base']['locationProof']);
        $values['base']['street'] = 'Новая база';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $street = $connection->fetchOne("SELECT route_settings->'base'->'location'->>'street' FROM waybills_driver_profile");

        unset($values['base']['locationProof']);
        $this->post($values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($street, $connection->fetchOne("SELECT route_settings->'base'->'location'->>'street' FROM waybills_driver_profile"));

        $values['base']['locationProof'] = 'поддельная подпись';
        $this->post($values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($street, $connection->fetchOne("SELECT route_settings->'base'->'location'->>'street' FROM waybills_driver_profile"));

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['base']['street'] = 'Ещё одна база';
        unset($values['snapshotSignature']);
        $this->post($values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($street, $connection->fetchOne("SELECT route_settings->'base'->'location'->>'street' FROM waybills_driver_profile"));
    }

    public function test_async_destination_edit_requires_route_and_location_snapshots(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $locationId = $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile");
        self::assertIsString($locationId);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('GET', '/cabinet/waybills/profile/destinations', server: $headers);
        $initial = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $signature = $initial['data']['signature'];
        $payload = [
            '_token' => $this->csrfToken('waybills_route_destination'),
            'snapshotSignature' => $signature,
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

        foreach ([null, 'поддельная подпись'] as $proof) {
            if (null !== $proof) {
                $payload['locationProof'] = $proof;
            }
            $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('Склад', $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'street' FROM waybills_driver_profile"));
            self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$locationId]));
        }

        unset($payload['locationProof']);
        $payload['snapshotSignature'] = '';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload, server: $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Склад', $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'street' FROM waybills_driver_profile"));
    }

    public function test_async_destination_responses_use_wrapped_contract_and_recovery_checks_snapshot(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects();
        $token = $this->csrfToken('waybills_route_destination');
        $deleteToken = $this->csrfToken('delete');
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];

        $this->client->request('GET', '/cabinet/waybills/profile/destinations', server: $headers);
        self::assertResponseIsSuccessful();
        $initial = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $initial['result']);
        self::assertSame(1, $initial['data']['count']);
        $snapshot = $initial['data']['signature'];

        $point = ['_token' => $token, 'snapshotSignature' => $snapshot, 'index' => '', 'distance' => '15', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Новая', 'house' => '3', 'selection' => ['0']];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseIsSuccessful();
        $added = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $added['result']);
        self::assertSame(2, $added['data']['count']);
        self::assertSame(2, $added['data']['selectedCount']);

        $this->client->request('GET', '/cabinet/waybills/profile/destinations', ['snapshotSignature' => $snapshot, 'selection' => ['0']], server: $headers);
        $stale = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $stale['data']['selectedCount']);
        $fresh = $added['data']['signature'];
        $this->client->request('GET', '/cabinet/waybills/profile/destinations', ['snapshotSignature' => $fresh, 'selection' => ['0']], server: $headers);
        $recovered = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $recovered['data']['selectedCount']);
        self::assertSame('[0]', $recovered['data']['selectionJson']);

        $point['index'] = '0';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseStatusCodeSame(422);
        $error = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('error', $error['result']);
        self::assertNotEmpty($error['message']);
        $point['snapshotSignature'] = $fresh;
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseIsSuccessful();
        $updated = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $updated['data']['selectedCount']);

        $this->client->request('POST', '/cabinet/waybills/profile/destinations/0', ['_token' => $deleteToken, 'snapshotSignature' => $updated['data']['signature'], 'selection' => ['0', '1']], server: $headers);
        self::assertResponseIsSuccessful();
        $deleted = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $deleted['data']['count']);
        self::assertSame(1, $deleted['data']['selectedCount']);

        $point['_token'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $point, server: $headers);
        self::assertResponseStatusCodeSame(403);
    }

    public function test_async_destination_edit_conflict_returns_the_current_point_and_fresh_signature(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects('/cabinet/waybills/profile');
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $form = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        self::assertNotEmpty($form['destinations'][0]['location']['locationProof']);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $locationId = (string) $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile");
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Внешнее изменение', $locationId]);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $this->csrfToken('waybills_route_destination'),
            'snapshotSignature' => $form['snapshotSignature'],
            'locationProof' => $form['destinations'][0]['location']['locationProof'],
            'index' => '0',
            'id' => $locationId,
            'distance' => '10',
            'country' => 'Россия',
            'city' => 'Москва',
            'cityType' => 'city',
            'street' => 'Склад',
            'house' => '2',
            'enterprise' => '',
        ], server: $headers);

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('error', $response['result']);
        self::assertSame('Внешнее изменение', $response['data']['current']['street']);
        self::assertNotEmpty($response['data']['current']['approvalProof']);
        self::assertNotEmpty($response['data']['signature']);
        self::assertNotSame($form['snapshotSignature'], $response['data']['signature']);
        self::assertSame('Внешнее изменение', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$locationId]));
        self::assertSame('Склад', $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'street' FROM waybills_driver_profile"));
    }

    public function test_location_page_preserves_id_input_and_requires_explicit_repeated_conflict_confirmation(): void
    {
        $this->post($this->data());
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile");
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
        self::assertSame($id, $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile"));
        $this->client->request('POST', $url, $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Исходные данные устарели');
        self::assertSame('Моя улица', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_location_page_merges_partial_input_with_each_reviewed_current_version(): void
    {
        $this->post($this->data());
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile");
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
        $this->post($this->data());
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile");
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

    public function test_destination_conflict_without_js_requires_review_and_rechecks_concurrent_changes(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $profile = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $location = $profile['destinations'][0]['location'];
        $id = $location['id'];
        $payload = [...$location, '_token' => $this->csrfToken('waybills_route_destination'), 'snapshotSignature' => $profile['snapshotSignature'], 'index' => '0', 'distance' => '25', 'streetType' => 'avenue', 'latitude' => '0', 'longitude' => '0'];
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Первая правка', $id]);

        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Первая правка');
        self::assertSelectorTextContains('body', 'Широта: 0');
        self::assertSelectorExists('input[name="selectedIndex"][value="0"]');
        self::assertSelectorNotExists('button[value="confirm_destination"]');
        self::assertSelectorNotExists('button[value="save_destination"]');
        $values = $crawler->filter('#destination-conflict-form')->form()->getPhpValues();
        self::assertSame($payload['locationProof'], $values['locationProof']);
        self::assertSame($payload['snapshotSignature'], $values['snapshotSignature']);
        $values['action'] = 'review_destination';
        $values['selectedIndex'] = '0';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/destinations', $values);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Первая правка');
        self::assertSelectorTextContains('body', 'Тип улицы: avenue');
        self::assertSelectorExists('button[value="confirm_destination"]');
        $confirmed = $crawler->filter('#destination-conflict-form')->form()->getPhpValues();
        $confirmed['action'] = 'confirm_destination';
        $tampered = $confirmed;
        $tampered['snapshotSignature'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $tampered);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Первая правка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        $tampered = $confirmed;
        $tampered['_token'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $tampered);
        self::assertResponseStatusCodeSame(403);
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Вторая правка', $id]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/destinations', $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Вторая правка');
        self::assertSelectorTextContains('body', 'Широта: 0');
        self::assertSelectorNotExists('button[value="confirm_destination"]');
        self::assertSame('Вторая правка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));

        $values = $crawler->filter('#destination-conflict-form')->form()->getPhpValues();
        $values['action'] = 'review_destination';
        $values['selectedIndex'] = '0';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/destinations', $values);
        $values = $crawler->filter('#destination-conflict-form')->form()->getPhpValues();
        $values['action'] = 'confirm_destination';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $values);
        self::assertResponseRedirects();
        self::assertSame('Склад', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_destination_review_rejects_wrong_row_and_keeps_input(): void
    {
        $data = $this->data();
        $data['destinations'][] = ['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Вторая', 'house' => '1'], 'distance' => '20'];
        $this->post($data);
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $profile = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $payload = [...$profile['destinations'][0]['location'], '_token' => $this->csrfToken('waybills_route_destination'), 'snapshotSignature' => $profile['snapshotSignature'], 'index' => '0', 'distance' => '77', 'action' => 'review_destination', 'selectedIndex' => '1'];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Выберите строку с той же точкой');
        self::assertSelectorExists('input[name="distance"][value="77"]');
        self::assertSelectorNotExists('button[value="confirm_destination"]');
    }

    public function test_deleting_a_destination_by_location_remaps_the_selected_indexes(): void
    {
        $data = $this->data();
        $data['destinations'][] = ['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Вторая', 'house' => '1'], 'distance' => '20'];
        $data['destinations'][] = ['location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Третья', 'house' => '1'], 'distance' => '30'];
        $this->post($data);
        self::assertResponseRedirects();

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne("SELECT route_settings->'destinations'->1->'location'->>'id' FROM waybills_driver_profile");
        self::assertIsString($id);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('GET', '/cabinet/waybills/profile/destinations', server: $headers);
        $initial = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$id, [
            '_token' => $this->csrfToken('delete'),
            'snapshotSignature' => $initial['data']['signature'],
            'selection' => ['2'],
        ], server: $headers);
        self::assertResponseIsSuccessful();
        $deleted = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $deleted['data']['count']);
        self::assertSame(1, $deleted['data']['selectedCount']);
        self::assertSame('include', $deleted['data']['selectionMode']);
        self::assertSame('[1]', $deleted['data']['selectionJson']);
        self::assertSame('Третья', $connection->fetchOne("SELECT route_settings->'destinations'->1->'location'->>'street' FROM waybills_driver_profile"));
    }

    public function test_deleting_a_destination_by_location_rejects_stale_or_missing_async_snapshot(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'id' FROM waybills_driver_profile");
        self::assertIsString($id);
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('GET', '/cabinet/waybills/profile/destinations', server: $headers);
        $initial = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $this->csrfToken('waybills_route_destination'),
            'snapshotSignature' => $initial['data']['signature'],
            'distance' => '15', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Новая', 'house' => '1',
        ], server: $headers);
        self::assertResponseIsSuccessful();

        foreach ([$initial['data']['signature'], ''] as $signature) {
            $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$id, [
                '_token' => $this->csrfToken('delete'),
                'snapshotSignature' => $signature,
                'selection' => ['0'],
            ], server: $headers);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(2, (int) $connection->fetchOne("SELECT jsonb_array_length(route_settings->'destinations') FROM waybills_driver_profile"));
        }
    }

    public function test_locked_profile_is_refreshed_if_it_was_already_loaded(): void
    {
        $this->post($this->data());
        self::assertResponseRedirects();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(DriverProfile::class)->findAll()[0];
        self::assertSame(10, $profile->getDestinations()[0]->distance);
        $signer = static::getContainer()->get(RouteSnapshotSigner::class);
        $signature = $signer->sign($profile->getId(), $profile->getRouteSettings());

        $em->getConnection()->executeStatement("UPDATE waybills_driver_profile SET route_settings = jsonb_set(route_settings, '{destinations,0,distance}', '99'::jsonb) WHERE id = ?", [$profile->getId()]);
        $repository = static::getContainer()->get(DriverProfileRepositoryInterface::class);
        $locked = $repository->withLockedOwner($profile->getOwnerId(), static fn (?DriverProfile $locked): ?DriverProfile => $locked);

        self::assertInstanceOf(DriverProfile::class, $locked);
        self::assertSame(99, $locked->getDestinations()[0]->distance);
        self::assertFalse($signer->verify($locked->getId(), $locked->getRouteSettings(), $signature));
    }

    public function test_adding_a_row_does_not_refresh_a_stale_profile_signature(): void
    {
        $original = $this->data();
        $this->post($original);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $signature = (string) $crawler->filter('input[name="snapshotSignature"]')->attr('value');
        self::assertNotSame('', $signature);

        $changed = $original;
        $changed['destinations'][0]['location']['street'] = 'Обновлённый склад';
        $this->post($changed + ['snapshotSignature' => $signature]);
        self::assertResponseRedirects();

        $this->post($original + ['snapshotSignature' => $signature, 'action' => 'add']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="snapshotSignature"][value="'.$signature.'"]');

        $this->post($original + ['snapshotSignature' => $signature]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Направления изменились');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('Обновлённый склад', $connection->fetchOne("SELECT route_settings->'destinations'->0->'location'->>'street' FROM waybills_driver_profile"));
    }

    public function test_profile_conflict_can_be_reviewed_and_explicitly_saved_without_losing_input(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $id = $values['destinations'][0]['location']['id'];
        $values['lastName'] = 'Петров';
        $values['destinations'][0]['location']['street'] = 'Моя улица';
        $values['destinations'][0]['distance'] = '25';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Изменено в другой вкладке', $id]);

        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Изменено в другой вкладке');
        self::assertSelectorExists('input[name="lastName"][value="Петров"]');
        self::assertSelectorExists('input[name="destinations[0][location][street]"][value="Моя улица"]');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="25"]');
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Изменено в другой вкладке', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#driver-profile-form', 'Изменено в другой вкладке');
        self::assertSelectorTextContains('#driver-profile-form', '10 км');
        self::assertSelectorExists('button[value="confirm_conflict"]');
        self::assertSelectorExists('input[name="lastName"][value="Петров"]');
        self::assertSelectorExists('input[name="destinations[0][location][street]"][value="Моя улица"]');
        self::assertSame('Изменено в другой вкладке', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));

        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        self::assertNotSame($values['snapshotSignature'], $values['reviewSignature']);
        self::assertNotEmpty($values['reviewLocationProofs']);
        $values['action'] = 'confirm_conflict';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
        self::assertSame('Моя улица', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('25', $connection->fetchOne("SELECT route_settings->'destinations'->0->>'distance' FROM waybills_driver_profile"));
    }

    public function test_profile_review_rechecks_the_snapshot_and_rejects_tampering(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $id = $values['destinations'][0]['location']['id'];
        $values['lastName'] = 'Петров';
        $values['destinations'][0]['location']['street'] = 'Моя улица';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Первое изменение', $id]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        $reviewed = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $reviewed['action'] = 'confirm_conflict';

        $changedInput = $reviewed;
        $changedInput['destinations'][0]['location']['latitude'] = '0';
        $changedInput['destinations'][0]['location']['longitude'] = '0';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $changedInput);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'изменились после просмотра');
        self::assertSelectorExists('input[name="destinations[0][location][latitude]"][value="0"]');

        $tampered = $reviewed;
        $tampered['reviewSignature'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $tampered);
        self::assertResponseStatusCodeSame(422);
        $tampered = $reviewed;
        $tampered['reviewLocationProofs'] = ['invalid'];
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $tampered);
        self::assertResponseStatusCodeSame(422);
        $tampered = $reviewed;
        unset($tampered['reviewLocationProofs']);
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $tampered);
        self::assertResponseStatusCodeSame(422);
        $tampered = $reviewed;
        $tampered['_token'] = 'invalid';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $tampered);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Первое изменение', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        self::assertSame('Иванов', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));

        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Второе изменение', $id]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $reviewed);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Второе изменение');
        self::assertSelectorExists('input[name="lastName"][value="Петров"]');
        self::assertSelectorExists('input[name="destinations[0][location][street]"][value="Моя улица"]');
        self::assertSame('Второе изменение', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertSelectorTextContains('#driver-profile-form', 'Второе изменение');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'confirm_conflict';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        self::assertSame('Моя улица', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$id]));
    }

    public function test_profile_review_preserves_a_manually_entered_address_after_a_conflict(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $baseId = $values['base']['id'];
        $values['base']['id'] = '';
        $values['base']['locationProof'] = '';
        $values['base']['street'] = 'Моя новая база';
        $values['lastName'] = 'Петров';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Актуальная база', $baseId]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('button[value="review_conflict"]');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertSelectorTextContains('#driver-profile-form', 'Актуальная база');
        self::assertSelectorExists('input[name="base[street]"][value="Моя новая база"]');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'confirm_conflict';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        self::assertSame('Актуальная база', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$baseId]));
        self::assertSame('Моя новая база', $connection->fetchOne("SELECT route_settings->'base'->>'street' FROM waybills_driver_profile"));
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_profile_review_includes_a_selected_point_not_yet_in_the_route(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $this->client->request('POST', '/cabinet/waybill/locations/quick', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            '_token' => $this->csrfToken('waybill_location_quick'),
            'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Выбранная точка', 'house' => '7',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        $values['base'] = [
            'id' => $location['id'], 'locationProof' => $location['approvalProof'], 'country' => $location['country'],
            'city' => $location['city'], 'cityType' => $location['cityType'], 'street' => $location['street'],
            'house' => $location['house'], 'enterprise' => '',
        ];
        $values['lastName'] = 'Петров';
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Новое имя выбранной точки', $location['id']]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Новое имя выбранной точки');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#driver-profile-form', 'Выбранные в форме точки');
        self::assertSelectorTextContains('#driver-profile-form', 'Новое имя выбранной точки');
        self::assertSelectorExists('input[name="base[street]"][value="Выбранная точка"]');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'confirm_conflict';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        self::assertSame($location['id'], $connection->fetchOne("SELECT route_settings->'base'->>'id' FROM waybills_driver_profile"));
        self::assertSame('Выбранная точка', $connection->fetchOne('SELECT street FROM waybills_location WHERE id = ?', [$location['id']]));
        self::assertSame('Петров', $connection->fetchOne("SELECT driver_details->'fullName'->>'lastName' FROM waybills_driver_profile"));
    }

    public function test_review_of_a_deleted_profile_never_creates_a_new_profile(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['lastName'] = 'Петров';
        $id = $values['destinations'][0]['location']['id'];
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Новое название', $id]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseStatusCodeSame(422);
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseIsSuccessful();
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $connection->executeStatement('DELETE FROM waybills_driver_profile');

        foreach (['review_conflict', 'confirm_conflict'] as $action) {
            $values['action'] = $action;
            $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('input[name="lastName"][value="Петров"]');
            self::assertSelectorTextContains('.form-alert', 'больше не найдена');
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM waybills_driver_profile'));
        }
    }

    public function test_profile_review_rejects_a_later_route_distance_change(): void
    {
        $this->post($this->data());
        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['lastName'] = 'Петров';
        $values['destinations'][0]['distance'] = '25';
        $id = $values['destinations'][0]['location']['id'];
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE waybills_location SET street = ? WHERE id = ?', ['Изменённая точка', $id]);
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $connection->executeStatement("UPDATE waybills_driver_profile SET route_settings = jsonb_set(route_settings, '{destinations,0,distance}', '99'::jsonb)");
        $values['action'] = 'confirm_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="lastName"][value="Петров"]');
        self::assertSelectorExists('input[name="destinations[0][distance]"][value="25"]');
        self::assertSame('99', $connection->fetchOne("SELECT route_settings->'destinations'->0->>'distance' FROM waybills_driver_profile"));
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'review_conflict';
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertSelectorTextContains('#driver-profile-form', '99 км');
        $values = $crawler->filter('#driver-profile-form')->form()->getPhpValues();
        $values['action'] = 'confirm_conflict';
        $this->client->request('POST', '/cabinet/waybills/profile/edit', $values);
        self::assertResponseRedirects('/cabinet/waybills/profile');
        self::assertSame('25', $connection->fetchOne("SELECT route_settings->'destinations'->0->>'distance' FROM waybills_driver_profile"));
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
}
