<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Controller;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\PartyAddress;
use App\Shared\Application\DaData\PartyStatus;
use App\Shared\Application\DaData\PartySuggestion;
use App\Shared\Application\DaData\PartySuggestionCollection;
use App\Shared\Application\DaData\PartySuggestOptions;
use App\Shared\Application\DaData\SuggestPartyResult;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Bus\CommandBus;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000001;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000002;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000003;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000004;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000005;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000006;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000007;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000008;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000009;
use App\Shared\Infrastructure\Database\Migrations\Version20261121000010;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261122000001;
use App\Shared\Infrastructure\Database\Migrations\Version20261130000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261208000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261210000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261212000000;
use App\Shared\Infrastructure\Database\Migrations\Version20261230000000;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\WaybillDestinationDTO;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillForEdit\GetWaybillForEditQuery;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Vehicle\VehicleType;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Infrastructure\Controller\Waybill\ListAction;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use App\Waybills\Infrastructure\Repository\WaybillRepository;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

final class WaybillControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $connection;
    private string $vehicleId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set(CachedAuditPolicy::class, new CachedAuditPolicy(static::getContainer()->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $em->getConnection();
        self::assertSame('test_db', $this->connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $this->connection->getParams()['dbname'] ?? null);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE user_user (ulid VARCHAR(26) PRIMARY KEY, email VARCHAR(255) NOT NULL, password VARCHAR(255), roles JSON NOT NULL, is_active BOOLEAN NOT NULL)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE user_channel (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL REFERENCES user_user(ulid), type VARCHAR(100) NOT NULL, value TEXT NOT NULL, is_verified BOOLEAN NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE notification (id UUID PRIMARY KEY, owner_id TEXT NOT NULL, is_read BOOLEAN NOT NULL)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        foreach ([Version20261121000000::class, Version20261121000001::class, Version20261121000002::class, Version20261121000003::class, Version20261121000004::class, Version20261121000005::class, Version20261121000006::class, Version20261121000007::class, Version20261121000008::class, Version20261121000009::class, Version20261121000010::class, Version20261122000000::class, Version20261122000001::class, Version20261130000000::class, Version20261208000000::class, Version20261210000000::class, Version20261212000000::class] as $migrationClass) {
            $this->applyTemporaryMigration($migrationClass);
        }
        $this->applyTemporaryMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261224000000::class);
        $this->applyTemporaryMigration(Version20261230000000::class);
        $this->applyTemporaryMigration(\App\Shared\Infrastructure\Database\Migrations\Version20261231000000::class);
        foreach (['user_user', 'user_channel', 'notification', 'audit_tracked_class', 'waybills_vehicle', 'waybills_driver_profile', 'waybills_driver_destination', 'waybills_location', 'waybills_waybill', 'waybills_route_log'] as $table) {
            self::assertNotNull($this->connection->fetchOne('SELECT to_regclass(?)', ['pg_temp.'.$table]));
        }
        $user = new User(new Email('waybill-web@example.com'));
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $this->connection->executeStatement("INSERT INTO pg_temp.user_user (ulid, email, password, roles, is_active) VALUES (?, ?, 'test', '[\"ROLE_ADMIN\"]', true)", [$user->getUlid(), 'waybill-web@example.com']);
        $base = new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1');
        $driver = new DriverProfile(Uuid::v7(), $user->getUlid(), new DriverDetails(FullName::of('Иванов', 'Иван', 'Иванович'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $em->persist($driver);
        $em->flush();
        $baseLocation = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $em->persist($baseLocation);
        $driver->changeBase($baseLocation);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $baseLocation, 100, BigDecimal::of('30.00000000000000000001'), null, FuelType::Ai95, FuelType::Ai95, FuelType::Ai92);
        $vehicle->enter($driver);
        $em->persist($vehicle);
        $em->flush();
        $this->vehicleId = $vehicle->getId();
        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->close();
        parent::tearDown();
    }

    public function test_waybill_module_is_linked_from_cabinet_and_has_its_own_active_tab(): void
    {
        $cabinet = $this->client->request('GET', '/cabinet');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $cabinet->filter('.app-sidebar a[href="/cabinet/waybill/sheets"]'));
        self::assertCount(1, $cabinet->filter('#mainMenu a[href="/cabinet/waybill/sheets"]'));
        self::assertCount(0, $cabinet->filter('.app-sidebar a.active[href="/cabinet/waybill/sheets"]'));

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.app-sidebar'));
        self::assertCount(0, $crawler->filter('.app-tabbar'));
        self::assertCount(1, $crawler->filter('.wb-top .wb-topnav-btn.is-active[href="/cabinet/waybill/sheets"]'));
        self::assertCount(1, $crawler->filter('.wb-top a[href="/cabinet"]'));
        self::assertCount(0, $crawler->filter('.wb-top a[href="/cabinet/waybill/sheets/new"]'));
        self::assertCount(1, $crawler->filter('.wb-top .wb-topuser[href="/cabinet/waybills/profile/details"][data-bs-target="#driverPreview"]'));
        self::assertCount(1, $crawler->filter('#driverPreview'));
        self::assertStringContainsString('Иванов', (string) $crawler->filter('.wb-top .wb-topuser-name')->text());
        self::assertStringNotContainsString('@', (string) $crawler->filter('.wb-top .wb-topuser-name')->text());
    }

    public function test_provider_failure_does_not_affect_local_search_save_or_approval(): void
    {
        $provider = $this->createMock(DaDataServiceInterface::class);
        $provider->expects(self::once())->method('suggestAddress')->willThrowException(new \RuntimeException('synthetic provider failure'));
        static::getContainer()->set(DaDataServiceInterface::class, $provider);
        $this->client->request('POST', '/cabinet/waybill/locations/address/suggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('waybill_address_suggest'),
        ], content: '{"query":"Тестовый адрес"}');
        self::assertResponseStatusCodeSame(503);
        self::assertStringNotContainsString('synthetic provider failure', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/cabinet/waybill/locations/suggest?q=Тест');
        self::assertResponseIsSuccessful();
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
    }

    public function test_party_suggestions_use_the_query_bus_and_do_not_create_locations(): void
    {
        $provider = $this->createMock(DaDataServiceInterface::class);
        $provider->expects(self::once())->method('suggestParty')
            ->with('Завод', 5, self::callback(static fn (PartySuggestOptions $options): bool => [PartyStatus::Active] === $options->statuses))
            ->willReturn(new SuggestPartyResult(new PartySuggestionCollection(
                new PartySuggestion('ООО Завод', address: new PartyAddress('Тестоград, Примерная, 2', data: new AddressData(
                    country: 'Россия',
                    city: new AddressPart('Тестоград', 'г'),
                    street: new AddressPart('Примерная', 'ул'),
                    house: new AddressPart('2', 'д'),
                    latitude: 0.0,
                    longitude: 0.0,
                ))),
                new PartySuggestion('Без адреса'),
            )));
        static::getContainer()->set(DaDataServiceInterface::class, $provider);
        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location');

        $this->client->request('POST', '/cabinet/waybill/locations/party/suggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('waybill_address_suggest'),
        ], content: '{"query":"Завод"}');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $body['items']);
        self::assertSame('dadata', $body['items'][0]['source']);
        self::assertSame('Тестоград, Примерная, 2', $body['items'][0]['label']);
        self::assertSame('ООО Завод', $body['items'][0]['enterprise']);
        self::assertSame('Тестоград', $body['items'][0]['city']);
        self::assertSame('city', $body['items'][0]['cityType']);
        self::assertSame('street', $body['items'][0]['streetType']);
        self::assertEquals(0.0, $body['items'][0]['latitude']);
        self::assertEquals(0.0, $body['items'][0]['longitude']);
        self::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
    }

    public function test_party_suggestion_rejects_bad_csrf_and_input_before_calling_dadata(): void
    {
        $provider = $this->createMock(DaDataServiceInterface::class);
        $provider->expects(self::never())->method('suggestParty');
        static::getContainer()->set(DaDataServiceInterface::class, $provider);
        $this->client->request('POST', '/cabinet/waybill/locations/party/suggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'invalid',
        ], content: '{"query":"Завод"}');
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->request('POST', '/cabinet/waybill/locations/party/suggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('waybill_address_suggest'),
        ], content: '{"query":" "}');
        self::assertResponseStatusCodeSame(422);
    }

    public function test_party_suggestion_encoded_path_still_receives_privacy_protection(): void
    {
        $provider = $this->createMock(DaDataServiceInterface::class);
        $provider->expects(self::never())->method('suggestParty');
        static::getContainer()->set(DaDataServiceInterface::class, $provider);

        $this->client->request('POST', '/cabinet/waybill/locations/party/%73uggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'invalid',
        ], content: '{"query":"Завод"}');

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function test_party_suggestion_rejects_unauthorized_user_before_calling_dadata(): void
    {
        $provider = $this->createMock(DaDataServiceInterface::class);
        $provider->expects(self::never())->method('suggestParty');
        static::getContainer()->set(DaDataServiceInterface::class, $provider);
        $user = new User(new Email('party-no-access@example.com'));
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $this->connection->executeStatement("INSERT INTO pg_temp.user_user (ulid, email, password, roles, is_active) VALUES (?, ?, 'test', '[\"ROLE_USER\"]', true)", [$user->getUlid(), 'party-no-access@example.com']);
        $this->client->loginUser($user);

        $this->client->request('POST', '/cabinet/waybill/locations/party/suggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('waybill_address_suggest'),
        ], content: '{"query":"Завод"}');

        self::assertResponseStatusCodeSame(403);
    }

    public function test_party_suggestion_provider_failure_is_not_an_empty_success(): void
    {
        $provider = $this->createMock(DaDataServiceInterface::class);
        $provider->expects(self::once())->method('suggestParty')
            ->willReturn(new SuggestPartyResult(new ServiceError('private provider error')));
        static::getContainer()->set(DaDataServiceInterface::class, $provider);

        $this->client->request('POST', '/cabinet/waybill/locations/party/suggest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('waybill_address_suggest'),
        ], content: '{"query":"Завод"}');

        self::assertResponseStatusCodeSame(503);
        self::assertStringNotContainsString('private provider error', (string) $this->client->getResponse()->getContent());
    }

    public function test_route_point_can_be_added_from_the_sheet(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorExists('#sec-routes button[data-action="route-destination-modal#create"]');
        $token = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');

        $payload = [
            '_token' => $token,
            'country' => 'Россия', 'cityType' => 'city', 'city' => 'Новый клиент',
            'street' => 'Мира', 'house' => '1', 'enterprise' => '', 'distance' => '25',
        ];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorTextContains('#sec-routes', 'Новый клиент');
        self::assertSelectorTextContains('#sec-routes', '25 км');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        self::assertSame(25, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_driver_destination'));

        $token = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $payload['_token'] = $token;
        $crawler = $this->client->request('POST', '/cabinet/waybills/profile/destinations', $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#destination-error[role="alert"]', 'уже есть');
        self::assertSelectorExists('#destination-conflict-form input[name="city"][value="Новый клиент"]');
        self::assertSelectorExists('#destination-conflict-form input[name="distance"][value="25"]');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        $retry = $crawler->filter('#destination-conflict-form')->form()->getPhpValues();
        self::assertSame('Новый клиент', $retry['city']);
        $retry['city'] = 'Другой клиент';
        $retry['action'] = 'save_destination';
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $retry);
        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
    }

    public function test_structured_route_destination_survives_validation_error_and_retry(): void
    {
        $sheetUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $sheetUrl);
        $payload = [
            '_token' => (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value'),
            'country' => 'Россия', 'cityType' => 'city', 'city' => 'Тестоград', 'streetType' => 'avenue',
            'street' => 'Примерный', 'house' => '2, корп. 1', 'enterprise' => 'Склад',
            'latitude' => '0', 'longitude' => '0', 'distance' => '0',
        ];
        $url = '/cabinet/waybills/profile/destinations';
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('POST', $url, $payload, server: $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));

        $payload['distance'] = '25';
        $this->client->request('POST', $url, $payload, server: $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        $location = $this->connection->fetchAssociative('SELECT l.street_type, l.house, l.latitude, l.longitude, d.distance FROM pg_temp.waybills_driver_destination d JOIN pg_temp.waybills_location l ON l.id = d.location_id');
        self::assertSame('avenue', $location['street_type']);
        self::assertSame('2, корп. 1', $location['house']);
        self::assertEquals(0.0, $location['latitude']);
        self::assertEquals(0.0, $location['longitude']);
        self::assertSame(25, (int) $location['distance']);

        $this->client->request('GET', $sheetUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#sec-routes .wb-route-row[data-route-street-type="avenue"][data-route-latitude="0"][data-route-longitude="0"]');
        self::assertSelectorTextContains('#sec-routes', 'Примерный');
    }

    public function test_catalog_point_can_be_added_to_routes_without_duplicating_it(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $token = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');

        $payload = ['country' => 'Россия', 'city' => 'Курган', 'cityType' => 'city', 'street' => 'Пичугина', 'house' => '6', 'enterprise' => 'Склад', 'latitude' => '55.44', 'longitude' => '65.34'];
        $this->quickLocation($payload);
        self::assertResponseStatusCodeSame(201);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token,
            'locationProof' => $location['approvalProof'] ?? '',
            'id' => $location['id'], 'country' => $location['country'], 'cityType' => $location['cityType'],
            'city' => $location['city'], 'street' => $location['street'], 'house' => $location['house'],
            'enterprise' => (string) $location['enterprise'], 'latitude' => (string) $location['latitude'], 'longitude' => (string) $location['longitude'],
            'distance' => '30',
        ]);
        self::assertResponseRedirects();

        $destinations = $this->connection->fetchAllAssociative('SELECT location_id, distance FROM pg_temp.waybills_driver_destination');
        self::assertCount(1, $destinations);
        self::assertSame($location['id'], $destinations[0]['location_id']);
        self::assertSame(30, (int) $destinations[0]['distance']);

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorTextContains('#sec-routes', 'Курган');
    }

    public function test_route_point_can_be_edited_from_the_sheet(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $token = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token,
            'country' => 'Россия', 'cityType' => 'city', 'city' => 'Курган',
            'street' => 'Пичугина', 'house' => '6', 'enterprise' => 'Склад', 'distance' => '25',
        ]);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorExists('#sec-routes .wb-route-row[data-route-index="0"][data-route-city="Курган"][data-route-distance="25"]');
        $routeRow = $crawler->filter('#sec-routes .wb-route-row')->first();
        self::assertSame('button', $routeRow->attr('role'));
        self::assertStringContainsString('keydown.enter->route-destination-modal#rowEdit', (string) $routeRow->attr('data-action'));
        self::assertStringContainsString('keydown.space->route-destination-modal#rowEdit', (string) $routeRow->attr('data-action'));
        self::assertSelectorTextContains('#sec-routes .wb-route-km', '25 км');
        $csrf = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $locationId = (string) $routeRow->attr('data-route-id');
        self::assertTrue(Uuid::isValid($locationId));

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $csrf,
            'index' => '0', 'id' => $locationId, 'originalLocationId' => $locationId, 'country' => 'Россия', 'cityType' => 'city', 'city' => 'Курган',
            'street' => 'Пичугина', 'house' => '6', 'enterprise' => 'Склад', 'distance' => '45',
        ]);
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        self::assertSame(45, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_driver_destination'));
        $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorTextContains('.flash-messages', 'Точка обновлена.');
        self::assertSelectorTextContains('#sec-routes .wb-route-km', '45 км');

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value'),
            'index' => '7', 'id' => $locationId, 'originalLocationId' => $locationId, 'distance' => '10',
        ]);
        self::assertResponseRedirects();
        self::assertSame(10, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_driver_destination WHERE location_id = ?', [$locationId]));
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorTextContains('#sec-routes .wb-route-km', '10 км');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value'),
            'index' => '0', 'id' => $locationId, 'originalLocationId' => (string) Uuid::v7(), 'distance' => '20',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#destination-conflict-form input[name="distance"][value="20"]');
        self::assertSame(10, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_driver_destination WHERE location_id = ?', [$locationId]));
    }

    public function test_route_point_can_be_deleted_from_the_sheet_via_shared_modal(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $token = (string) $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token,
            'country' => 'Россия', 'cityType' => 'city', 'city' => 'Курган',
            'street' => 'Пичугина', 'house' => '6', 'enterprise' => 'Склад', 'distance' => '25',
        ]);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorExists('#sec-routes .wb-route-row [data-action="route-destination-modal#edit"]');
        self::assertSelectorExists('#sec-routes .wb-route-row [data-bs-target="#deleteModal"]');
        self::assertSelectorExists('#deleteModal form[data-role="confirm-form"]');
        $url = $crawler->filter('#sec-routes .wb-route-row [data-bs-target="#deleteModal"]')->attr('data-bs-url');
        $locationId = (string) $crawler->filter('#sec-routes .wb-route-row')->attr('data-route-id');
        self::assertTrue(Uuid::isValid($locationId));
        self::assertSame('/cabinet/waybills/profile/destinations/by-location/'.$locationId, $url);
        $token = (string) $crawler->filter('#deleteModal input[name="_token"]')->attr('value');
        self::assertSame($locationId, $crawler->filter('#sec-routes .wb-route-row [data-bs-target="#deleteModal"]')->attr('data-bs-location-id'));

        $this->client->request('POST', (string) $url, ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorTextContains('.flash-messages', 'Точка удалена из «Моих адресов».');
        self::assertSelectorTextContains('#sec-routes', 'Пока нет точек');

        $token = (string) $crawler->filter('#deleteModal input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cabinet/waybills/profile/destinations/3', [
            '_token' => $token, 'locationId' => $locationId,
        ]);
        self::assertResponseRedirects();
        $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertSelectorTextContains('.flash-messages', 'Направление');
    }

    public function test_shared_point_edit_actions_follow_per_point_permission(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $destination->id, 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-11', 'distance' => '10', 'locationId' => (string) $base->id, 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-12', 'distance' => '10', 'locationId' => (string) $destination->id, 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertSelectorCount(3, '[data-role="location-edit"][data-location-id="'.(string) $destination->id.'"]');
        self::assertSelectorCount(3, '[data-location-card-id="'.(string) $destination->id.'"] [data-role="route-remove"][aria-pressed="true"] .bi-star-fill');
        self::assertSelectorExists('[data-location-card-id="'.(string) $base->id.'"] [data-role="route-add"][aria-pressed="false"] .bi-star');
        self::assertSelectorCount(3, '#trip-rows [data-location-card="departure"] [data-role="location-replace"][disabled][hidden]');
        self::assertSelectorCount(3, '#trip-rows [data-location-card="destination"] [data-role="location-replace"][hidden]');
        self::assertSelectorCount(3, '#trip-rows [data-location-fields-target="fallbackDetails"][open]');
        self::assertSelectorNotExists('#trip-rows [data-role="route-badge"]');
        self::assertSelectorExists('#sec-routes .wb-route-row[data-route-id="'.(string) $destination->id.'"][role="button"]');
        self::assertSelectorExists('#destinationSelectionModal .wb-select-row[data-destination-id="'.(string) $destination->id.'"]');
        $initial = json_decode((string) $crawler->filter('#waybill-form')->attr('data-waybill-form-initial-location-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($initial['locationProof']);
        self::assertNotEmpty($crawler->filter('[data-trip-location-id="'.(string) $destination->id.'"] input[name$="[locationProof]"]')->first()->attr('value'));

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $foreignProfile = $this->createProfile('another-owner');
        $foreign = new CatalogLocation(Uuid::v7(), $foreignProfile, $this->address('Чужая точка'), new \DateTimeImmutable());
        $em->persist($foreign);
        $em->flush();
        $profile = $em->find(Vehicle::class, $this->vehicleId)->driver();
        foreach (['base', 'destination'] as $operation) {
            try {
                if ('base' === $operation) {
                    $profile->changeBase($foreign);
                } else {
                    $profile->addDestination($foreign, new PositiveNumber(10));
                }
                self::fail('Чужой адрес не должен добавляться в '.$operation);
            } catch (AppException $exception) {
                self::assertStringContainsString('другому профилю', $exception->getMessage());
            }
        }
        self::assertSame((string) $base->id, (string) $profile->getBase()->id);
        self::assertSame((string) $destination->id, $this->connection->fetchOne('SELECT location_id FROM pg_temp.waybills_driver_destination'));
    }

    public function test_shared_list_page_still_renders_its_filter_block(): void
    {
        $twig = static::getContainer()->get('twig');
        $template = $twig->createTemplate(<<<'TWIG'
            {% embed 'components/list_page.html.twig' with {title: 'Список', create_route: null, can_edit: false, is_empty: false} %}
                {% block above_list %}<span>Фильтры списка</span>{% endblock %}
            {% endembed %}
            TWIG);

        self::assertStringContainsString('<span>Фильтры списка</span>', $template->render());
    }

    public function test_add_button_opens_creation_for_the_current_drivers_vehicle(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $otherDriver = new DriverProfile(Uuid::v7(), 'other-driver', new DriverDetails(FullName::of('Другой', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'), $this->address('База'));
        $otherBase = new CatalogLocation(Uuid::v7(), $otherDriver, $this->address('База'), new \DateTimeImmutable());
        $em->persist($otherBase);
        $otherVehicle = new Vehicle(Uuid::v7(), 'А автомобиль другого водителя', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $otherBase, 0, BigDecimal::zero());
        $otherVehicle->enter($otherDriver);
        $em->persist($otherDriver);
        $em->persist($otherVehicle);
        $otherDraft = Waybill::createDraft(Uuid::v7(), 2, $otherVehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        $em->persist($otherDraft);
        $em->flush();

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.wb-heading a.wb-btn--primary[href="/cabinet/waybill/sheets/new"]'));
        self::assertCount(0, $crawler->filter('a.btn-outline-secondary[href="/cabinet/waybill/vehicle"]'));
        self::assertSelectorExists('form.wb-filters input[name="vehicleId"]');
        self::assertCount(0, $crawler->filter('.wb-sheet-card'));
        self::assertSelectorTextContains('body', 'Пока нет путевых листов');
        self::assertSelectorTextNotContains('body', 'Путевой лист № 2');
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSelectorTextContains('body', 'Модель');
        self::assertCount(0, $crawler->filter('#waybill-form input[name="vehicleId"]'));
        $this->client->request('POST', '/cabinet/waybill/sheets/new', $this->creationInput($crawler));
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill WHERE vehicle_id = ?', [$this->vehicleId]));
        $this->client->request('GET', '/cabinet/waybill/sheets');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-list .wb-filters-card form.wb-filters');
        self::assertSelectorExists('.wb-list .wb-sheets-groups .wb-sheet-card');
        self::assertSelectorTextContains('.wb-sheet-num', '№ 1');
        self::assertSelectorTextContains('.wb-sheet-main small', 'Модель');
        self::assertSelectorTextContains('.wb-sheet-main small', 'A123BC77');
        self::assertSelectorTextContains('.wb-sheet-main small', '0 поездок');
        self::assertSelectorTextContains('.wb-sheet-card .wb-tag--draft', 'Черновик');
        self::assertSelectorTextNotContains('body', 'Путевой лист № 2');
    }

    public function test_vehicle_list_and_suggest_use_paged_vehicle_query(): void
    {
        $this->client->request('GET', '/cabinet/waybill/vehicle');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Модель', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/cabinet/waybill/vehicle/suggest?q=Модель');
        self::assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->vehicleId, $data['items'][0]['id']);
        self::assertStringContainsString('Модель', $data['items'][0]['title']);
        self::assertSame(1, $data['page']);
        self::assertFalse($data['hasMore']);
    }

    public function test_creation_uses_current_vehicle_if_driver_changes_it_before_saving(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $currentVehicle = $em->find(Vehicle::class, $this->vehicleId);
        $base = $em->find(CatalogLocation::class, (string) $currentVehicle->currentLocation()->id);
        $vehicle = new Vehicle(Uuid::v7(), 'Другой автомобиль', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $base, 100, BigDecimal::of('30.00000000000000000001'), null, FuelType::Ai95, FuelType::Ai95);
        $em->persist($vehicle);
        $em->flush();
        $driverId = $this->connection->fetchOne('SELECT driver_id FROM pg_temp.waybills_vehicle WHERE id = ?', [$this->vehicleId]);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET driver_id = NULL WHERE id = ?', [$this->vehicleId]);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET driver_id = ? WHERE id = ?', [$driverId, $vehicle->getId()]);
        $em->clear();

        $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill WHERE vehicle_id = ?', [$vehicle->getId()]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill WHERE vehicle_id = ?', [$this->vehicleId]));
    }

    public function test_creation_takes_current_initial_readings_from_server(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#waybill-form input[name="initialOdometer"], #waybill-form input[name="initialFuel"]'));
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '90';
        $input['fuelRemaining'] = '29';
        $input['initialOdometer'] = '1';
        $input['initialFuel'] = '1';
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET current_odometer = 90, fuel_remaining = 29 WHERE id = ?', [$this->vehicleId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);

        self::assertResponseRedirects();
        self::assertSame(90, (int) $this->connection->fetchOne('SELECT odometer_start FROM pg_temp.waybills_waybill'));
        self::assertSame('29', $this->connection->fetchOne('SELECT fuel_start::text FROM pg_temp.waybills_waybill'));
    }

    public function test_creation_error_preserves_entered_values_without_saving(): void
    {
        $input = $this->creationInput($this->client->request('GET', '/cabinet/waybill/sheets/new'));
        $input['number'] = 'не номер';
        $input['from'] = '2026-02-01';
        $input['to'] = '2026-02-28';

        $crawler = $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('не номер', $crawler->filter('input[name="number"]')->attr('value'));
        self::assertSame('2026-02-01', $crawler->filter('input[name="from"]')->attr('value'));
        self::assertSelectorTextContains('.form-alert', 'номер путевого листа');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_creation_expired_csrf_preserves_entered_values_without_saving(): void
    {
        $input = $this->creationInput($this->client->request('GET', '/cabinet/waybill/sheets/new'));
        $input['_token'] = 'invalid';
        $input['number'] = '123';

        $crawler = $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('123', $crawler->filter('input[name="number"]')->attr('value'));
        self::assertSelectorTextContains('.form-alert', 'Сессия устарела');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_route_destinations_render_on_creation_and_edit_from_application_dto(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->addDestination($vehicle->driver(), $this->address('Клиент'), 15);
        $em->flush();

        $routes = static::getContainer()->get(QueryBusInterface::class)->execute(new GetWaybillDriverRoutesQuery($this->vehicleId, forCreation: true));
        self::assertTrue($routes->canEditRoutes);
        self::assertInstanceOf(WaybillDestinationDTO::class, $routes->routeSettings->destinations[0]);
        self::assertSame('Клиент', $routes->routeSettings->destinations[0]->location->city);
        foreach (get_object_vars($routes->routeSettings->destinations[0]->location) as $value) {
            self::assertTrue(null === $value || is_scalar($value));
        }

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-route-row[data-route-city="Клиент"][data-route-city-type="city"][data-route-distance="15"]');
        $this->client->request('POST', '/cabinet/waybill/sheets/new', $this->creationInput($crawler));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wb-route-row[data-route-city="Клиент"][data-route-city-type="city"][data-route-distance="15"]');
    }

    public function test_creation_route_preview_returns_trip_html_without_saving(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->addDestination($vehicle->driver(), $this->address('Клиент'), 15);
        $em->flush();
        $input = $this->creationInput($this->client->request('GET', '/cabinet/waybill/sheets/new'));
        $input['odometerEnd'] = '160';
        $input['number'] = 'ещё не введён';
        $input['fuelRemaining'] = 'ещё не введён';
        $input['refuelings'] = [['date' => 'некорректно', 'quantity' => 'не заполнено']];
        $locationsBefore = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location');

        $this->client->request('POST', '/cabinet/waybill/sheets/new/route-preview', $input);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('tripsHtml', $data);
        $rows = new Crawler('<div>'.$data['tripsHtml'].'</div>');
        self::assertGreaterThan(0, $rows->filter('[data-waybill-form-target~="tripRow"]')->count());
        self::assertGreaterThan(0, $rows->filter('input[name$="[origin]"][value="automatic"]')->count());
        self::assertNotSame('', $data['fillReceipt']);
        self::assertArrayHasKey('initialLocation', $data);
        self::assertStringContainsString('Использовано:', $data['resultHtml']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame($locationsBefore, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));

        $input['trips'] = $this->postedTrips(new Crawler('<div id="trip-rows">'.$data['tripsHtml'].'</div>'));
        $firstCount = count($input['trips']);
        $this->client->request('POST', '/cabinet/waybill/sheets/new/route-preview', $input);
        self::assertResponseIsSuccessful();
        $again = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $input['trips'] = $this->postedTrips(new Crawler('<div id="trip-rows">'.$again['tripsHtml'].'</div>'));
        self::assertCount($firstCount, $input['trips']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['fuelRemaining'] = '30';
        $input['refuelings'] = [];
        $input['fillReceipt'] = $again['fillReceipt'];
        $crawler = $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(trim((new Crawler('<div>'.$again['resultHtml'].'</div>'))->text()), trim($crawler->filter('.wb-autopick-result')->text()));
        self::assertSame($again['fillReceipt'], $crawler->filter('input[name="fillReceipt"]')->attr('value'));
        self::assertCount($firstCount, $this->postedTrips($crawler));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['number'] = '';
        $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame($firstCount, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
    }

    public function test_creation_route_preview_rejects_expired_csrf_without_saving(): void
    {
        $input = $this->creationInput($this->client->request('GET', '/cabinet/waybill/sheets/new'));
        $input['_token'] = 'invalid';
        $input['odometerEnd'] = '160';

        $this->client->request('POST', '/cabinet/waybill/sheets/new/route-preview', $input);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Сессия устарела, попробуйте ещё раз.', json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_creation_route_preview_respects_selected_destinations(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $first = new CatalogLocation(Uuid::v7(), $vehicle->driver(), $this->address('Первый'), new \DateTimeImmutable());
        $second = new CatalogLocation(Uuid::v7(), $vehicle->driver(), $this->address('Второй'), new \DateTimeImmutable());
        $em->persist($first);
        $em->persist($second);
        $vehicle->driver()->addDestination($first, new PositiveNumber(10));
        $vehicle->driver()->addDestination($second, new PositiveNumber(20));
        $em->flush();
        $input = $this->creationInput($this->client->request('GET', '/cabinet/waybill/sheets/new'));
        $input['odometerEnd'] = '140';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'include';
        $input['destinationSelection'] = json_encode([$second->getId()], JSON_THROW_ON_ERROR);

        $this->client->request('POST', '/cabinet/waybill/sheets/new/route-preview', $input);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Второй', $data['tripsHtml']);
        self::assertStringNotContainsString('Первый', $data['tripsHtml']);
        self::assertStringContainsString('Использовано: 1', $data['resultHtml']);

        $input['destinationSelectionMode'] = 'all';
        $input['destinationSelection'] = '[]';
        $this->client->request('POST', '/cabinet/waybill/sheets/new/route-preview', $input);
        self::assertResponseIsSuccessful();
        $all = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($all['tripsHtml']);
        self::assertStringContainsString('Использовано:', $all['resultHtml']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
    }

    public function test_new_waybill_route_rejects_user_without_web_access(): void
    {
        $user = new User(new Email('waybill-new-no-access@example.com'));
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $this->connection->executeStatement("INSERT INTO pg_temp.user_user (ulid, email, password, roles, is_active) VALUES (?, ?, 'test', '[\"ROLE_USER\"]', true)", [$user->getUlid(), 'waybill-new-no-access@example.com']);
        $this->client->loginUser($user);

        $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString($this->vehicleId, $this->client->getResponse()->getContent());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_manual_number_is_preserved_and_drives_the_next_suggestion_and_download(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertSelectorExists('input[name="number"][type="text"][inputmode="numeric"][value=""]:not([required])');
        self::assertSelectorExists('.wb-heading--create input[name="number"][placeholder="1"]');
        self::assertSelectorExists('.wb-heading--create #period-range.wb-heading-period-input');
        self::assertSelectorExists('.wb-heading--create #from.wb-heading-period-input');
        self::assertSelectorExists('.wb-heading--create #to.wb-heading-period-input');
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 1');
        $input = $this->creationInput($crawler);
        $input['number'] = '41';
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(1, $this->waybillSequence());

        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->followRedirect();
        self::assertSame('41', $crawler->filter('#number')->attr('value'));
        self::assertSame(42, $this->waybillSequence());
        $this->client->request('GET', '/cabinet/waybill/sheets');
        self::assertSelectorTextContains('.wb-sheet-num', '№ 41');

        $this->client->request('GET', $showUrl.'/download');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('waybill-41.xlsx', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('41', $this->xlsxText((string) $this->client->getResponse()->getContent()));
        $crawler = $this->client->request('GET', $url);
        self::assertSelectorExists('input[name="number"][value=""]');
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 42');
        self::assertSame(42, $this->waybillSequence());

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $input = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'number' => '7', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'odometerEnd' => $crawler->filter('input[name="odometerEnd"]')->attr('value'), 'fuelRemaining' => '30',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [], 'refuelings' => [], 'absences' => [],
        ];
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseRedirects($showUrl);
        $crawler = $this->client->followRedirect();
        self::assertSame('7', $crawler->filter('#number')->attr('value'));
        self::assertSame(8, $this->waybillSequence());
        $crawler = $this->client->request('GET', $url);
        self::assertSelectorExists('input[name="number"][value=""]');
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 8');

        $this->client->request('GET', $showUrl.'/download');
        self::assertStringContainsString('waybill-7.xlsx', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    #[DataProvider('numberLocationModes')]
    public function test_manual_numbers_are_saved_with_new_and_existing_locations(bool $createExisting, bool $editExisting): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $knownIds = [];
        foreach (['Точка создания' => $createExisting, 'Точка правки' => $editExisting] as $city => $existing) {
            if ($existing) {
                $id = Uuid::v7();
                $profile = $em->find(Vehicle::class, $this->vehicleId)->driver();
                $em->persist(new CatalogLocation($id, $profile, $this->address($city), new \DateTimeImmutable()));
                $knownIds[$city] = (string) $id;
            }
        }
        $em->flush();
        $input['number'] = '41';
        $input['odometerEnd'] = '105';
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => $knownIds['Точка создания'] ?? '', 'country' => 'Россия', 'city' => 'Точка создания', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];

        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $createdLocationId = $this->connection->fetchOne('SELECT id FROM pg_temp.waybills_location WHERE city = ?', ['Точка создания']);
        self::assertIsString($createdLocationId);
        if ($createExisting) {
            self::assertSame($knownIds['Точка создания'], $createdLocationId);
        }
        self::assertSame($createdLocationId, $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log"));
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(42, $this->waybillSequence());

        $input = $this->editInput($this->client->request('GET', $showUrl.'/edit'));
        $input['number'] = '7';
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => $knownIds['Точка правки'] ?? '', 'country' => 'Россия', 'city' => 'Точка правки', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $this->client->request('POST', $showUrl.'/edit', $input);

        self::assertResponseRedirects($showUrl);
        $editedLocationId = $this->connection->fetchOne('SELECT id FROM pg_temp.waybills_location WHERE city = ?', ['Точка правки']);
        self::assertIsString($editedLocationId);
        if ($editExisting) {
            self::assertSame($knownIds['Точка правки'], $editedLocationId);
        }
        self::assertNotSame($createdLocationId, $editedLocationId);
        self::assertSame($editedLocationId, $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log"));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT version FROM pg_temp.waybills_waybill'));
        self::assertSame(8, $this->waybillSequence());
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function numberLocationModes(): iterable
    {
        yield 'new on create and edit' => [false, false];
        yield 'existing on create, new on edit' => [true, false];
        yield 'new on create, existing on edit' => [false, true];
        yield 'existing on create and edit' => [true, true];
    }

    public function test_invalid_number_preserves_input_and_blank_number_is_allocated_on_save(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        foreach (['0' => 'положительным', '2147483648' => 'не может быть больше 2147483647'] as $invalid => $message) {
            $invalid = (string) $invalid;
            $input['number'] = $invalid;
            $this->client->request('POST', $url, $input);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.form-alert', $message);
            self::assertSelectorExists('input[name="number"][value="'.$invalid.'"]');
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
            self::assertSame(1, $this->waybillSequence());
        }

        $input['number'] = '';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSame('1', $crawler->filter('#number')->attr('value'));
        self::assertSame(2, $this->waybillSequence());
    }

    #[DataProvider('staleNumberForms')]
    public function test_two_open_creation_forms_allocate_automatically_or_honor_a_manual_hint(?string $number, int $expected, int $next): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $first = $this->client->request('GET', $url);
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 1');
        $firstInput = $this->creationInput($first);
        $second = $this->client->request('GET', $url);
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 1');
        $secondInput = $this->creationInput($second);
        self::assertSame(1, $this->waybillSequence());

        $firstInput['number'] = '41';
        $this->client->request('POST', $url, $firstInput);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        self::assertSame(42, $this->waybillSequence());
        $this->deleteDraft($showUrl);

        if (null === $number) {
            unset($secondInput['number']);
        } else {
            $secondInput['number'] = $number;
        }
        $this->client->request('POST', $url, $secondInput);

        self::assertResponseRedirects();
        self::assertSame($expected, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame($next, $this->waybillSequence());
    }

    /** @return iterable<string, array{?string, int, int}> */
    public static function staleNumberForms(): iterable
    {
        yield 'blank means automatic' => ['', 42, 43];
        yield 'missing means automatic' => [null, 42, 43];
        yield 'original suggestion submitted directly is manual' => ['1', 1, 2];
    }

    public function test_exhausted_suggestion_and_stale_blank_form_require_a_manual_number(): void
    {
        $this->connection->executeStatement('UPDATE pg_temp.waybills_driver_profile SET next_waybill_number = ?', [Waybill::MAX_NUMBER]);
        $url = '/cabinet/waybill/sheets/new';
        $first = $this->client->request('GET', $url);
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 2147483647');
        $firstInput = $this->creationInput($first);
        $second = $this->client->request('GET', $url);
        $secondInput = $this->creationInput($second);
        $this->client->request('POST', $url, $firstInput);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        self::assertSame(Waybill::MAX_NUMBER, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(Waybill::MAX_NUMBER + 1, $this->waybillSequence());
        $this->deleteDraft($showUrl);

        $crawler = $this->client->request('GET', $url);
        self::assertSelectorTextContains('#number-hint', 'Автоматическая нумерация исчерпана. Укажите номер вручную.');
        self::assertSame('', $crawler->filter('#number')->attr('value'));
        $crawler = $this->client->request('POST', $url, $secondInput);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'нумерация путевых листов исчерпана');
        self::assertSelectorTextContains('#number-hint', 'Укажите номер вручную');
        self::assertSame('', $crawler->filter('#number')->attr('value'));
        self::assertSame(Waybill::MAX_NUMBER + 1, $this->waybillSequence());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $missingInput = $secondInput;
        unset($missingInput['number']);
        $missingInput['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $crawler = $this->client->request('POST', $url, $missingInput);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'нумерация путевых листов исчерпана');
        self::assertSame(Waybill::MAX_NUMBER + 1, $this->waybillSequence());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $secondInput['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $secondInput['number'] = '7';
        $this->client->request('POST', $url, $secondInput);
        self::assertResponseRedirects();
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(8, $this->waybillSequence());
    }

    #[DataProvider('unexpectedSaveModes')]
    public function test_manual_maximum_number_is_saved_through_the_form(bool $edit): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        if ($edit) {
            $input['number'] = '41';
            $this->client->request('POST', $url, $input);
            self::assertResponseRedirects();
            $showUrl = $this->client->getResponse()->headers->get('Location');
            self::assertNotNull($showUrl);
            $url = $showUrl.'/edit';
            $input = $this->editInput($this->client->request('GET', $url));
        }
        $input['number'] = (string) Waybill::MAX_NUMBER;

        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        self::assertSame(Waybill::MAX_NUMBER, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(Waybill::MAX_NUMBER + 1, $this->waybillSequence());
    }

    #[DataProvider('invalidNumberForms')]
    public function test_invalid_number_keeps_the_full_http_form_on_save_and_fill(bool $edit, bool $fill, string $number): void
    {
        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        $url = $createUrl;
        $input = $this->creationInput($crawler);
        if ($edit) {
            $input['number'] = '41';
            $this->client->request('POST', $createUrl, $input);
            self::assertResponseRedirects();
            $showUrl = $this->client->getResponse()->headers->get('Location');
            self::assertNotNull($showUrl);
            $url = $showUrl.'/edit';
            $crawler = $this->client->request('GET', $url);
            $input = $this->editInput($crawler);
        }
        $input['number'] = $number;
        $input['odometerEnd'] = '105';
        $input['fuelRemaining'] = '25';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Ручная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Склад']];
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-12', 'fuelType' => 'АИ-95', 'quantity' => '5']];
        $input['absences'] = [['from' => '2026-01-20', 'to' => '2026-01-21']];
        if ($fill) {
            $input['action'] = 'fill_route';
        }

        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($number, $crawler->filter('#number')->attr('value'));
        self::assertSelectorExists('#number[type="text"][inputmode="numeric"]:not([required])');
        self::assertMatchesRegularExpression('/номер путевого листа/iu', $crawler->filter('.form-alert-title + div')->text());
        if ('1e' === $number) {
            self::assertSelectorTextContains('.form-alert', 'целым числом');
        }
        self::assertSelectorExists('input[name="from"][value="2026-01-01"]');
        self::assertSelectorExists('input[name="odometerEnd"][value="105"]');
        self::assertSelectorExists('input[name="fuelRemaining"][value="25"]');
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="5"]');
        self::assertSelectorExists('input[name="absences[0][from]"][value="2026-01-20"]');
        self::assertSame($edit ? 1 : 0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame($edit ? 42 : 1, $this->waybillSequence());
        if ($edit) {
            self::assertSame($input['version'], $crawler->filter('#waybill-form input[name="version"]')->attr('value'));
            self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
            self::assertSame((int) $input['version'], (int) $this->connection->fetchOne('SELECT version FROM pg_temp.waybills_waybill'));
        }

        $input['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $input['number'] = '7';
        unset($input['action']);
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(8, $this->waybillSequence());
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function invalidNumberForms(): iterable
    {
        foreach ([false, true] as $edit) {
            foreach ([false, true] as $fill) {
                if (!$edit && $fill) {
                    continue;
                }
                foreach (['1e', '0', ' ', '2147483648', str_repeat('9', 1000)] as $number) {
                    yield ($edit ? 'edit' : 'create').($fill ? ' fill' : ' save').' '.substr($number, 0, 20) => [$edit, $fill, $number];
                }
            }
        }
    }

    public function test_creation_preview_ignores_invalid_number_without_reserving(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->addDestination($vehicle->driver(), $this->address('Клиент'), 15);
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        foreach (['1e', '0', ' ', str_repeat('9', 1000)] as $number) {
            $input['number'] = $number;
            $this->client->request('POST', $url.'/route-preview', $input);
            self::assertResponseIsSuccessful();
            $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotEmpty($preview['tripsHtml']);
            self::assertSame(1, $this->waybillSequence());
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_real_form_submits_without_javascript_and_recovers_after_invalid_number(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('#waybill-form')->form();
        $form['from'] = '2026-01-01';
        $form['to'] = '2026-01-31';
        $form['fuelRemaining'] = '30';
        $form['number'] = '1e';

        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('1e', $crawler->filter('#number')->attr('value'));
        self::assertSame('2026-01-01', $crawler->filter('input[name="from"]')->attr('value'));
        self::assertSame(1, $this->waybillSequence());

        $form = $crawler->filter('#waybill-form')->form();
        $form['number'] = '7';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(8, $this->waybillSequence());
    }

    public function test_expired_csrf_keeps_literal_number_and_returns_a_usable_token(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['_token'] = 'invalid';
        $input['number'] = ' 1e ';
        $input['odometerEnd'] = '105';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Ручная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];

        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(' 1e ', $crawler->filter('#number')->attr('value'));
        self::assertSame('Ручная', $this->postedTrips($crawler)[0]['city']);
        self::assertSame(1, $this->waybillSequence());

        $input['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $input['number'] = '7';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(8, $this->waybillSequence());
    }

    #[DataProvider('blankEditNumbers')]
    public function test_blank_or_missing_number_on_edit_keeps_the_number_and_does_not_reset_the_sequence(?string $number): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['number'] = '41';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_driver_profile SET next_waybill_number = 100');
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertSame('41', $crawler->filter('#number')->attr('value'));
        $input = $this->editInput($crawler);
        if (null === $number) {
            unset($input['number']);
        } else {
            $input['number'] = $number;
        }
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseRedirects($showUrl);
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(100, $this->waybillSequence());
    }

    /** @return iterable<string, array{?string}> */
    public static function blankEditNumbers(): iterable
    {
        yield 'blank' => [''];
        yield 'missing' => [null];
    }

    public function test_failed_edit_renders_original_header_and_version_with_the_attempted_number_and_input(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['number'] = '41';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $input = $this->editInput($crawler);
        $input['number'] = '7';
        $input['odometerEnd'] = '105';
        $input['fuelRemaining'] = '25';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Новая точка', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Склад']];
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-12', 'fuelType' => 'АИ-95', 'quantity' => '5']];
        $input['absences'] = [['from' => '2026-01-20', 'to' => '2026-01-21']];
        $locationsBefore = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location');
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.raise_edit_trip_deadlock() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'test deadlock' USING ERRCODE = '40P01';
            END;
            $$
            SQL);
        $this->connection->executeStatement('CREATE TRIGGER edit_trip_deadlock BEFORE INSERT ON pg_temp.waybills_route_log FOR EACH ROW EXECUTE FUNCTION pg_temp.raise_edit_trip_deadlock()');

        $crawler = $this->client->request('POST', $showUrl.'/edit', $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Не удалось сохранить путевой лист');
        self::assertStringContainsString('Путевой лист №41', $crawler->filter('title')->text());
        self::assertSame('7', $crawler->filter('#number')->attr('value'));
        self::assertSame($input['version'], $crawler->filter('#waybill-form input[name="version"]')->attr('value'));
        self::assertNotSame('', $crawler->filter('#waybill-form input[name="_token"]')->attr('value'));
        self::assertSelectorExists('input[name="odometerEnd"][value="105"]');
        self::assertSelectorExists('input[name="fuelRemaining"][value="25"]');
        self::assertSelectorExists('input[name="trips[0][city]"][value="Новая точка"]');
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="5"]');
        self::assertSelectorExists('input[name="absences[0][from]"][value="2026-01-20"]');
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame((int) $input['version'], (int) $this->connection->fetchOne('SELECT version FROM pg_temp.waybills_waybill'));
        self::assertSame(42, $this->waybillSequence());
        self::assertSame($locationsBefore, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
    }

    #[DataProvider('unexpectedSaveModes')]
    public function test_unexpected_database_error_after_new_location_keeps_form_and_rolls_back(bool $edit): void
    {
        $logger = static::getContainer()->get(LoggerInterface::class);
        self::assertInstanceOf(Logger::class, $logger);
        $log = new TestHandler(bubble: false);
        $log->setSkipReset(true);
        $logger->pushHandler($log);

        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        $input = $this->creationInput($crawler);
        $url = $createUrl;
        if ($edit) {
            $input['number'] = '41';
            $input['odometerEnd'] = '105';
            $input['trips'] = [['id' => '', 'date' => '2026-01-09', 'distance' => '5', 'country' => 'Россия', 'city' => 'Сохранённая точка', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
            $this->client->request('POST', $createUrl, $input);
            self::assertResponseRedirects();
            $showUrl = $this->client->getResponse()->headers->get('Location');
            self::assertNotNull($showUrl);
            $url = $showUrl.'/edit';
            $crawler = $this->client->request('GET', $url);
            $input = $this->editInput($crawler);
        }
        $input['number'] = '0007';
        $input['odometerEnd'] = '105';
        $input['fuelRemaining'] = '25';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Точка сбоя', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Склад']];
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-12', 'fuelType' => 'АИ-95', 'quantity' => '5']];
        $input['absences'] = [['from' => '2026-01-20', 'to' => '2026-01-21']];
        $draftsBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_waybill ORDER BY id');
        $tripsBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_route_log ORDER BY id');
        $fuelBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_fuel_operation ORDER BY id');
        $locationsBefore = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location');
        $sequenceBefore = $this->waybillSequence();
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.raise_unexpected_trip_error() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_temp.waybills_location WHERE city = 'Точка сбоя') THEN
                    RAISE EXCEPTION 'TEST_LOCATION_WAS_NOT_CREATED';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_temp.waybills_waybill WHERE number = 7) THEN
                    RAISE EXCEPTION 'TEST_NUMBER_WAS_NOT_WRITTEN';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_temp.waybills_driver_profile WHERE next_waybill_number = 8) THEN
                    RAISE EXCEPTION 'TEST_COUNTER_WAS_NOT_WRITTEN';
                END IF;
                RAISE EXCEPTION 'TEST_SECRET_DB_ERROR_AFTER_LOCATION' USING ERRCODE = 'P0001';
            END;
            $$
            SQL);
        $this->connection->executeStatement('CREATE TRIGGER unexpected_trip_error BEFORE INSERT ON pg_temp.waybills_route_log FOR EACH ROW EXECUTE FUNCTION pg_temp.raise_unexpected_trip_error()');

        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(500);
        self::assertSelectorTextContains('.form-alert', 'Не удалось обработать путевой лист. Попробуйте ещё раз.');
        self::assertSame('0007', $crawler->filter('#number')->attr('value'));
        self::assertSelectorExists('input[name="odometerEnd"][value="105"]');
        self::assertSelectorExists('input[name="fuelRemaining"][value="25"]');
        self::assertSelectorExists('input[name="trips[0][city]"][value="Точка сбоя"]');
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="5"]');
        self::assertSelectorExists('input[name="absences[0][from]"][value="2026-01-20"]');
        if ($edit) {
            self::assertStringContainsString('Путевой лист №41', $crawler->filter('title')->text());
            self::assertSame($input['version'], $crawler->filter('#waybill-form input[name="version"]')->attr('value'));
        } else {
            self::assertStringContainsString('Новый путевой лист', $crawler->filter('title')->text());
            self::assertSelectorTextContains('#number-hint', 'Следующий номер: 1');
        }
        $response = $this->client->getResponse();
        self::assertStringNotContainsString('TEST_SECRET_DB_ERROR_AFTER_LOCATION', (string) $response->getContent());
        foreach ($response->headers->all() as $values) {
            self::assertStringNotContainsString('TEST_SECRET_DB_ERROR_AFTER_LOCATION', implode(' ', $values));
        }
        self::assertSame($draftsBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_waybill ORDER BY id'));
        self::assertSame($locationsBefore, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame($tripsBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_route_log ORDER BY id'));
        self::assertSame($fuelBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_fuel_operation ORDER BY id'));
        self::assertSame($sequenceBefore, $this->waybillSequence());

        $records = array_values(array_filter($log->getRecords(), static fn ($record): bool => 'Не удалось обработать форму путевого листа.' === $record->message));
        self::assertCount(1, $records);
        $exception = $records[0]->context['exception'] ?? null;
        self::assertInstanceOf(DriverException::class, $exception);
        self::assertStringContainsString('TEST_SECRET_DB_ERROR_AFTER_LOCATION', $exception->getMessage());

        $this->connection->executeStatement('DROP TRIGGER unexpected_trip_error ON pg_temp.waybills_route_log');
        $input['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(8, $this->waybillSequence());
    }

    private static function saveErrorException(int $status, string $message): \Throwable
    {
        return match ($status) {
            403 => new ForbiddenException($message),
            404 => new AppException($message, 404),
            503 => new HttpException(503, 'TEST_SECRET_HTTP_ERROR'),
            default => throw new \LogicException('Неподдерживаемый статус теста.'),
        };
    }

    /** @return iterable<string, array{bool}> */
    public static function unexpectedSaveModes(): iterable
    {
        yield 'create' => [false];
        yield 'edit' => [true];
    }

    #[DataProvider('saveErrorStatuses')]
    public function test_save_errors_keep_their_status_and_safe_message(bool $edit, int $status): void
    {
        $url = '/cabinet/waybill/sheets/new';
        if ($edit) {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $vehicle = $em->find(Vehicle::class, $this->vehicleId);
            self::assertInstanceOf(Vehicle::class, $vehicle);
            $draft = Waybill::createDraft(Uuid::v7(), 41, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
            $draft->setTrips();
            $em->persist($draft);
            $em->flush();
            $em->clear();
            $url = '/cabinet/waybill/sheets/'.$draft->getId().'/edit';
        }

        $messages = [
            403 => 'Недостаточно прав для этого действия.',
            404 => 'Путевой лист не найден.',
            503 => 'Не удалось обработать путевой лист. Попробуйте ещё раз.',
        ];
        $message = $messages[$status] ?? throw new \LogicException('Неподдерживаемый статус теста.');
        $exception = self::saveErrorException($status, $message);
        if ($exception instanceof HttpException) {
            $logger = static::getContainer()->get(LoggerInterface::class);
            self::assertInstanceOf(Logger::class, $logger);
            $log = new TestHandler(bubble: false);
            $log->setSkipReset(true);
            $logger->pushHandler($log);
        }
        $commands = $this->createMock(CommandBusInterface::class);
        $commands->expects($this->once())->method('execute')->willThrowException($exception);
        static::getContainer()->set(CommandBus::class, $commands);

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $edit ? $this->editInput($crawler) : $this->creationInput($crawler);
        $input['number'] = '0007';
        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame($status);
        self::assertSelectorTextContains('.form-alert', $message);
        self::assertSame('0007', $crawler->filter('#number')->attr('value'));
        self::assertStringNotContainsString('TEST_SECRET_HTTP_ERROR', (string) $this->client->getResponse()->getContent());
        if ($edit) {
            self::assertStringContainsString('Путевой лист №41', $crawler->filter('title')->text());
            self::assertSame($input['version'], $crawler->filter('#waybill-form input[name="version"]')->attr('value'));
        }
    }

    /** @return iterable<string, array{bool, int}> */
    public static function saveErrorStatuses(): iterable
    {
        yield 'create forbidden' => [false, 403];
        yield 'create not found' => [false, 404];
        yield 'create unavailable' => [false, 503];
        yield 'edit forbidden' => [true, 403];
        yield 'edit not found' => [true, 404];
        yield 'edit unavailable' => [true, 503];
    }

    public function test_stale_edit_keeps_the_submitted_number_and_version_under_the_current_header(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['number'] = '41';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        $first = $this->editInput($this->client->request('GET', $showUrl.'/edit'));
        $second = $this->editInput($this->client->request('GET', $showUrl.'/edit'));
        $first['number'] = '42';
        $this->client->request('POST', $showUrl.'/edit', $first);
        self::assertResponseRedirects($showUrl);
        self::assertSame(43, $this->waybillSequence());

        $second['number'] = '7';
        $second['fuelRemaining'] = '25';
        $crawler = $this->client->request('POST', $showUrl.'/edit', $second);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Путевой лист изменился');
        self::assertSame('7', $crawler->filter('#number')->attr('value'));
        self::assertSame('25', $crawler->filter('input[name="fuelRemaining"]')->attr('value'));
        self::assertSame($second['version'], $crawler->filter('#waybill-form input[name="version"]')->attr('value'));
        self::assertSame(42, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
        self::assertSame(43, $this->waybillSequence());
    }

    public function test_deleted_draft_returns_only_submitted_values_without_a_save_form(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $this->connection->executeStatement('DELETE FROM pg_temp.waybills_waybill WHERE id = ?', [$id]);

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 404, $id);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_missing_vehicle_on_create_returns_only_submitted_values(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input = $this->recoverySubmissionData($input);
        $this->connection->executeStatement('DELETE FROM pg_temp.waybills_vehicle WHERE id = ?', [$this->vehicleId]);

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 404);
    }

    public function test_unexpected_error_during_draft_load_returns_only_submitted_values(): void
    {
        $log = $this->captureRecoveryErrors();
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $listener = new class {
            public function postLoad(PostLoadEventArgs $event): void
            {
                if ($event->getObject() instanceof Waybill) {
                    throw new \RuntimeException('SECRET-LOAD-FAILURE');
                }
            }
        };
        $events = $em->getEventManager();
        $events->addEventListener(Events::postLoad, $listener);
        try {
            $crawler = $this->client->request('POST', $url, $input);
        } finally {
            $events->removeEventListener(Events::postLoad, $listener);
        }

        $this->assertSubmittedRecovery($crawler, $input, 500, $id);
        self::assertStringNotContainsString('SECRET-LOAD-FAILURE', (string) $this->client->getResponse()->getContent());
        self::assertTrue($log->hasErrorThatContains('Не удалось проверить доступ к путевому листу.'));
    }

    public function test_recovery_checks_csrf_even_when_the_draft_is_gone(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $input['_token'] = 'INVALID-CSRF-SENTINEL';
        $this->connection->executeStatement('DELETE FROM pg_temp.waybills_waybill WHERE id = ?', [$id]);

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 403, $id);
        self::assertSelectorTextContains('.alert.alert-warning', 'сессия устарела');
    }

    #[DataProvider('unexpectedSaveModes')]
    public function test_malformed_form_returns_only_submitted_values(bool $edit): void
    {
        $id = $edit ? $this->recoveryDraft() : null;
        $url = $edit ? '/cabinet/waybill/sheets/'.$id.'/edit' : '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $edit ? $this->recoverySubmission($crawler) : $this->recoverySubmissionData($this->creationInput($crawler));
        $input['from'] = ['2026-01-01'];

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 400, $id);
        self::assertSame($edit ? 1 : 0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    #[DataProvider('unexpectedSaveModes')]
    public function test_http_error_returns_submitted_values_and_preserves_headers(bool $edit): void
    {
        $id = $edit ? $this->recoveryDraft() : null;
        $url = $edit ? '/cabinet/waybill/sheets/'.$id.'/edit' : '/cabinet/waybill/sheets/new';
        $commands = $this->createMock(CommandBusInterface::class);
        $commands->expects($this->once())->method('execute')->willThrowException(new HttpException(429, 'SECRET-HTTP-FAILURE', headers: ['Retry-After' => '123']));
        static::getContainer()->set(CommandBus::class, $commands);
        $crawler = $this->client->request('GET', $url);
        $input = $edit ? $this->recoverySubmission($crawler) : $this->recoverySubmissionData($this->creationInput($crawler));
        if (!$edit) {
            $input['initialOdometer'] = '123456789';
            $input['initialFuel'] = '987654321';
        }

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 429, $id);
        self::assertSame('123', $this->client->getResponse()->headers->get('Retry-After'));
        self::assertStringNotContainsString('SECRET-HTTP-FAILURE', (string) $this->client->getResponse()->getContent());
        self::assertSame($edit ? 1 : 0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_revoked_access_before_loading_returns_only_submitted_values(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $other = new User(new Email('recovery-other@example.com'));
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = static function (ControllerEvent $event) use ($other): void {
            if ($event->getRequest()->isMethod('POST')) {
                static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($other, 'main', $other->getRoles()));
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
        try {
            $crawler = $this->client->request('POST', $url, $input);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
        }

        $this->assertSubmittedRecovery($crawler, $input, 403, $id);
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    #[DataProvider('webAccessLossModes')]
    public function test_revoked_web_access_before_edit_returns_only_submitted_values(bool $reauthenticated): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $this->revokeWebAccess($reauthenticated);

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 403, $id);
        self::assertSame($reauthenticated, static::getContainer()->get(AuthUserFetcherInterface::class)->isAuthenticated());
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT version FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    /** @return iterable<string, array{bool}> */
    public static function webAccessLossModes(): iterable
    {
        yield 'session invalidated after role change' => [false];
        yield 'user authenticated without admin role' => [true];
    }

    #[DataProvider('webAccessLossModes')]
    public function test_revoked_web_access_before_create_returns_only_submitted_values(bool $reauthenticated): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->recoverySubmissionData($this->creationInput($this->client->request('GET', $url)));
        $this->revokeWebAccess($reauthenticated);

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 403);
        self::assertSame($reauthenticated, static::getContainer()->get(AuthUserFetcherInterface::class)->isAuthenticated());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(1, $this->waybillSequence());
    }

    public function test_revoked_web_access_with_invalid_csrf_returns_only_submitted_values(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $input['_token'] = 'invalid';
        $this->revokeWebAccess(true);

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 403, $id);
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_json_access_denial_does_not_render_the_recovery_page(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $this->revokeWebAccess(true);

        $this->client->request('POST', $url, $input, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_access_denial_on_another_route_does_not_render_the_recovery_page(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $this->revokeWebAccess(true);

        $crawler = $this->client->request('POST', '/cabinet/waybill/sheets/'.$id.'/delete', $input);

        self::assertTrue($this->client->getResponse()->isRedirect() || 403 === $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-waybill-input-recovery]'));
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_revoked_web_access_does_not_grant_get_access(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $this->client->request('GET', $url);
        $this->revokeWebAccess(true);

        $crawler = $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $crawler->filter('[data-waybill-input-recovery], #waybill-form'));
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_save_after_creation_access_is_revoked_returns_only_submitted_values(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->recoverySubmissionData($this->creationInput($this->client->request('GET', $url)));
        $other = new User(new Email('recovery-other@example.com'));
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = static function (ControllerEvent $event) use ($other): void {
            if ($event->getRequest()->isMethod('POST')) {
                static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($other, 'main', $other->getRoles()));
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
        try {
            $crawler = $this->client->request('POST', $url, $input);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
        }

        $this->assertSubmittedRecovery($crawler, $input, 404);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_draft_deleted_after_initial_load_returns_only_submitted_values(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $commands = $this->createMock(CommandBusInterface::class);
        $commands->expects($this->once())->method('execute')->willReturnCallback(function () use ($id): never {
            $this->connection->executeStatement('DELETE FROM pg_temp.waybills_waybill WHERE id = ?', [$id]);
            throw new AppException('Путевой лист не найден.', 404);
        });
        static::getContainer()->set(CommandBus::class, $commands);
        $input = $this->recoverySubmission($this->client->request('GET', $url));

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 404, $id);
    }

    public function test_revoked_access_after_initial_load_refreshes_vehicle_before_redisplay(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $user = null;
        $commands = $this->createMock(CommandBusInterface::class);
        $commands->expects($this->once())->method('execute')->willReturnCallback(function () use (&$user): never {
            self::assertInstanceOf(User::class, $user);
            $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET driver_id = NULL WHERE id = ?', [$this->vehicleId]);
            (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
            static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
            throw new ForbiddenException();
        });
        static::getContainer()->set(CommandBus::class, $commands);
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 403, $id);
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_failed_access_recheck_does_not_render_previously_loaded_data(): void
    {
        $log = $this->captureRecoveryErrors();
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $events = static::getContainer()->get(EntityManagerInterface::class)->getEventManager();
        $listener = new class {
            public function postLoad(PostLoadEventArgs $event): void
            {
                if ($event->getObject() instanceof Vehicle) {
                    throw new \RuntimeException('SECRET-RECHECK-FAILURE');
                }
            }
        };
        $commands = $this->createMock(CommandBusInterface::class);
        $commands->expects($this->once())->method('execute')->willReturnCallback(static function () use ($events, $listener): never {
            $events->addEventListener(Events::postLoad, $listener);
            throw new AppException('Ошибка сохранения.');
        });
        static::getContainer()->set(CommandBus::class, $commands);
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        try {
            $crawler = $this->client->request('POST', $url, $input);
        } finally {
            $events->removeEventListener(Events::postLoad, $listener);
        }

        $this->assertSubmittedRecovery($crawler, $input, 500, $id);
        self::assertStringNotContainsString('SECRET-RECHECK-FAILURE', (string) $this->client->getResponse()->getContent());
        self::assertTrue($log->hasErrorThatContains('Не удалось проверить доступ к путевому листу.'));
    }

    public function test_driver_can_use_foreign_location_in_accessible_draft(): void
    {
        $id = $this->recoveryDraft();
        $locationId = Uuid::v7();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $foreignProfile = new DriverProfile(Uuid::v7(), 'another-owner', new DriverDetails(FullName::of('Другой', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $em->persist($foreignProfile);
        $em->flush();
        $em->persist(new CatalogLocation($locationId, $foreignProfile, $this->address('Чужая'), new \DateTimeImmutable()));
        $em->flush();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->editInput($this->client->request('GET', $url));
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        $input['number'] = '0007';
        $input['odometerEnd'] = '105';
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => (string) $locationId, 'country' => 'Россия', 'city' => 'Чужая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = static function (ControllerEvent $event) use ($user): void {
            if ($event->getRequest()->isMethod('POST')) {
                (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
                static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
        try {
            $this->client->request('POST', $url, $input);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
        }

        self::assertResponseRedirects('/cabinet/waybill/sheets/'.$id);
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
        self::assertSame((string) $locationId, $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log WHERE draft_waybill_id = ?", [$id]));
        self::assertSame($foreignProfile->getId(), $this->connection->fetchOne('SELECT profile_id FROM pg_temp.waybills_location WHERE id = ?', [(string) $locationId]));
    }

    public function test_failed_post_does_not_disclose_unlinked_foreign_location(): void
    {
        $id = $this->recoveryDraft();
        $foreignId = Uuid::v7();
        $ownId = Uuid::v7();
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $foreignProfile = $this->createProfile('another-owner');
        $profile = $em->find(Vehicle::class, $this->vehicleId)->driver();
        $em->persist(new CatalogLocation($foreignId, $foreignProfile, $this->address('СЕКРЕТНЫЙ АДРЕС'), new \DateTimeImmutable()));
        $em->persist(new CatalogLocation($ownId, $profile, $this->address('Своя актуальная точка'), new \DateTimeImmutable()));
        $em->flush();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->editInput($crawler);
        $input['_token'] = 'invalid';
        $input['number'] = '0007';
        $input['trips'] = [
            ['id' => (string) Uuid::v7(), 'date' => '2026-01-10', 'distance' => '15', 'linked' => '1', 'locationId' => (string) $foreignId, 'country' => 'Россия', 'city' => 'Введённый адрес', 'seenAddress' => 'Россия|Введённый адрес|||||'],
            ['date' => '2026-01-11', 'distance' => '16', 'linked' => '1', 'locationId' => (string) $ownId, 'country' => 'Россия', 'city' => 'Старая точка', 'seenAddress' => 'Россия|Старая точка|||||'],
            ['date' => '2026-01-12', 'distance' => '17', 'linked' => '1', 'locationId' => 'not-a-uuid', 'country' => 'Россия', 'city' => 'Ручной адрес'],
        ];

        $crawler = $this->postAsWaybillDriver($url, $input);

        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('СЕКРЕТНЫЙ АДРЕС', (string) $this->client->getResponse()->getContent());
        self::assertSame('Введённый адрес', $crawler->filter('input[name="trips[0][city]"]')->attr('value'));
        self::assertSame('15', $crawler->filter('input[name="trips[0][distance]"]')->attr('value'));
        self::assertSame('Старая точка', $crawler->filter('input[name="trips[1][city]"]')->attr('value'));
        self::assertSame('', $crawler->filter('input[name="trips[1][locationProof]"]')->attr('value'));
        self::assertSame('Ручной адрес', $crawler->filter('input[name="trips[2][city]"]')->attr('value'));
        self::assertSame('0007', $crawler->filter('#number')->attr('value'));
    }

    public function test_edit_query_checks_access_before_returning_requested_locations(): void
    {
        $id = $this->recoveryDraft();
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        $ownId = Uuid::v7();
        $foreignId = Uuid::v7();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $foreignProfile = $this->createProfile('another-owner');
        $profile = $em->find(Vehicle::class, $this->vehicleId)->driver();
        $em->persist(new CatalogLocation($ownId, $profile, $this->address('Своя'), new \DateTimeImmutable()));
        $em->persist(new CatalogLocation($foreignId, $foreignProfile, $this->address('Чужая'), new \DateTimeImmutable()));
        $em->flush();
        $em->clear();
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $queries = static::getContainer()->get(QueryBusInterface::class);
        $query = new GetWaybillForEditQuery($id, locationIds: [(string) $ownId, (string) $foreignId, 'invalid']);

        $result = $queries->execute($query);
        self::assertTrue($result->isSuccess());
        self::assertNull($result->getError());
        $result = $result->getBody();

        $assertNoDomainObjects = static function (mixed $value) use (&$assertNoDomainObjects): void {
            if (is_object($value)) {
                self::assertStringNotContainsString('\\Domain\\', $value::class);
                $value = get_object_vars($value);
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    $assertNoDomainObjects($item);
                }
            }
        };
        $assertNoDomainObjects($result);
        self::assertEqualsCanonicalizing([(string) $ownId, (string) $foreignId], array_keys($result->locations));
        self::assertSame('Своя', $result->locations[(string) $ownId]->city);
        self::assertSame('Чужая', $result->locations[(string) $foreignId]->city);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET driver_id = NULL WHERE id = ?', [$this->vehicleId]);
        $em->clear();
        $denied = $queries->execute($query);
        self::assertFalse($denied->isSuccess());
        self::assertNull($denied->getBody());
        self::assertSame(403, $denied->getError()->code);
        $missing = $queries->execute(new GetWaybillForEditQuery((string) Uuid::v7()));
        self::assertFalse($missing->isSuccess());
        self::assertNull($missing->getBody());
        self::assertSame(404, $missing->getError()->code);
    }

    public function test_failed_post_preserves_previously_linked_foreign_location_and_manual_address(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $locationId = Uuid::v7();
        $oldAddress = $this->address('Старая точка', id: $locationId);
        $catalog = new CatalogLocation($locationId, $this->createProfile('previous-driver'), $oldAddress, new \DateTimeImmutable());
        $em->persist($catalog);
        $draft = Waybill::createDraft(Uuid::v7(), 41, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($oldAddress, 15), RouteLogOrigin::Manual);
        $draft->setTrips($trip);
        $this->connection->transactional(fn () => (new WaybillRepository($em, $this->connection))->add($draft));
        $em->clear();
        $url = '/cabinet/waybill/sheets/'.$draft->getId().'/edit';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->editInput($crawler);
        $input['_token'] = 'invalid';
        $input['trips'] = [
            ['id' => (string) $trip->id, 'date' => '2026-01-10', 'distance' => '19', 'linked' => '1', 'locationId' => (string) $locationId, 'country' => 'Россия', 'city' => 'Старая точка', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'seenAddress' => 'Россия|Старая точка|city||Транспортная|1|'],
            ['date' => '2026-01-11', 'distance' => '21', 'linked' => '1', 'locationId' => (string) $locationId, 'country' => 'Россия', 'city' => 'Изменено вручную', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'seenAddress' => 'Россия|Старая точка|city||Транспортная|1|'],
        ];
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->find(CatalogLocation::class, $locationId)->change($this->address('Новая точка'), new \DateTimeImmutable());
        $em->flush();
        $em->clear();

        $crawler = $this->postAsWaybillDriver($url, $input);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Старая точка', $crawler->filter('input[name="trips[0][city]"]')->attr('value'));
        self::assertSame('', $crawler->filter('input[name="trips[0][locationProof]"]')->attr('value'));
        self::assertSame('19', $crawler->filter('input[name="trips[0][distance]"]')->attr('value'));
        self::assertSame('Изменено вручную', $crawler->filter('input[name="trips[1][city]"]')->attr('value'));
        self::assertSame('21', $crawler->filter('input[name="trips[1][distance]"]')->attr('value'));
        self::assertSame((string) $locationId, $crawler->filter('input[name="trips[1][locationId]"]')->attr('value'));

        $retry = $crawler->filter('#waybill-form')->form()->getPhpValues();
        $retry['odometerEnd'] = '';
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        $this->client->loginUser($user);
        $this->postAsWaybillDriver($url, $retry);

        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE draft_waybill_id = ? AND location->'city'->>'name' = 'Изменено вручную'", [$draft->getId()]));
    }

    public function test_failed_post_preserves_stale_settings_and_foreign_predecessor_location(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $foreignProfile = $this->createProfile('previous-driver');
        $ids = [Uuid::v7(), Uuid::v7(), Uuid::v7()];
        $locations = [];
        foreach (['Актуальная база', 'Актуальное направление', 'Актуальное отправление'] as $index => $city) {
            $locations[] = new CatalogLocation($ids[$index], 2 === $index ? $foreignProfile : $vehicle->driver(), $this->address($city), new \DateTimeImmutable());
            $em->persist($locations[$index]);
        }
        $vehicle->driver()->changeBase($locations[0]);
        $vehicle->driver()->addDestination($locations[1], new PositiveNumber(15));
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2025-12-31'), new Destination($this->address('Старое отправление', id: $ids[2]), 5), RouteLogOrigin::Manual);
        $em->persist($previous);
        $draft = Waybill::createDraft(Uuid::v7(), 41, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        $em->persist($draft);
        $em->flush();
        $em->clear();
        $url = '/cabinet/waybill/sheets/'.$draft->getId().'/edit';
        $input = $this->editInput($this->client->request('GET', $url));
        $input['_token'] = 'invalid';
        foreach (['Старая база', 'Старое направление', 'Старое отправление'] as $index => $city) {
            $input['trips'][] = ['date' => '2026-01-10', 'distance' => '15', 'linked' => '1', 'locationId' => (string) $ids[$index], 'country' => 'Россия', 'city' => $city, 'seenAddress' => 'Россия|'.$city.'|||||'];
        }

        $crawler = $this->postAsWaybillDriver($url, $input);

        self::assertResponseStatusCodeSame(403);
        foreach (['Старая база', 'Старое направление', 'Старое отправление'] as $index => $city) {
            self::assertSame($city, $crawler->filter('input[name="trips['.$index.'][city]"]')->attr('value'));
            self::assertSame('', $crawler->filter('input[name="trips['.$index.'][locationProof]"]')->attr('value'));
        }
    }

    public function test_anonymous_post_cannot_save_or_read_the_draft(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $this->client->restart();

        $crawler = $this->client->request('POST', $url, $input);

        $this->assertSubmittedRecovery($crawler, $input, 403, $id);
        self::assertFalse(static::getContainer()->get(AuthUserFetcherInterface::class)->isAuthenticated());
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_anonymous_post_with_malformed_csrf_still_returns_only_submitted_values(): void
    {
        $id = $this->recoveryDraft();
        $url = '/cabinet/waybill/sheets/'.$id.'/edit';
        $input = $this->recoverySubmission($this->client->request('GET', $url));
        $input['_token'] = ['INVALID-CSRF-ARRAY'];
        $this->client->restart();

        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, $crawler->filter('main [data-waybill-input-recovery]'));
        self::assertContains('0007', $crawler->filter('main pre')->each(static fn (Crawler $node): string => $node->text(null, false)));
        self::assertCount(0, $crawler->filter('form'));
        self::assertStringNotContainsString('INVALID-CSRF-ARRAY', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('DBONLY-VEHICLE', (string) $this->client->getResponse()->getContent());
        self::assertSame(41, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill WHERE id = ?', [$id]));
    }

    public function test_list_shows_real_statistics_and_working_filters(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-11', 'distance' => '20', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();

        $query = ['vehicleId' => $this->vehicleId, 'status' => 'draft', 'from' => '2026-01-15', 'to' => '2026-01-31'];
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets?'.http_build_query($query));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.wb-sheet-card'));
        self::assertSelectorTextContains('.wb-sheet-main small', 'Модель');
        self::assertSelectorTextContains('.wb-sheet-main small', 'A123BC77');
        self::assertSelectorTextContains('.wb-sheet-main small', '2 поездок');
        self::assertSelectorTextContains('.wb-sheet-main small', '30 км');
        self::assertSelectorTextContains('.wb-sheet-card .wb-tag--draft', 'Черновик');
        self::assertSame($this->vehicleId, $crawler->filter('input[name="vehicleId"]')->attr('value'));
        self::assertSame($this->vehicleId, json_decode($crawler->filter('#waybill-vehicle-filter')->attr('data-typeahead-existing-value'), true, flags: JSON_THROW_ON_ERROR)['id']);
        self::assertSame('2026-01-15', $crawler->filter('input[name="from"]')->attr('value'));
        self::assertSame('2026-01-31', $crawler->filter('input[name="to"]')->attr('value'));
        self::assertSelectorExists('#waybill-period-filter[data-date-range-target="display"]');
        self::assertStringContainsString('status=draft', $crawler->filter('.wb-tab.is-active')->attr('href'));

        foreach ([
            ['status' => 'done'],
            ['status' => 'draft', 'from' => '2026-02-01'],
            ['from' => '2026-02-30'],
            ['vehicleId' => (string) Uuid::v7()],
        ] as $filters) {
            $crawler = $this->client->request('GET', '/cabinet/waybill/sheets?'.http_build_query($filters));
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('.wb-sheet-card'));
            self::assertSelectorTextContains('.wb-empty--lg', 'Путевые листы не найдены');
        }
    }

    public function test_list_action_passes_scalar_filters_and_throws_on_query_access_error(): void
    {
        $queries = $this->createMock(QueryBusInterface::class);
        $queries->expects(self::once())->method('execute')->willReturnCallback(function (GetPagedWaybillsQuery $query): never {
            self::assertSame($this->vehicleId, $query->vehicleId);
            self::assertSame(2, $query->page);
            self::assertSame(10, $query->limit);
            self::assertTrue($query->locked);
            self::assertSame('2026-01-01', $query->from);
            self::assertSame('2026-01-31', $query->to);

            throw new ForbiddenException();
        });
        $request = Request::create('/cabinet/waybill/sheets', 'GET', [
            'vehicleId' => $this->vehicleId, 'page' => '2', 'status' => 'done', 'from' => '2026-01-01', 'to' => '2026-01-31',
        ]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage('Недостаточно прав для этого действия.');
        (new ListAction($queries))($request);
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('unsupportedCreateFormActions')]
    public function test_creation_does_not_save_legacy_or_unknown_form_actions(array $extra): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = array_replace($this->creationInput($this->client->request('GET', $url)), $extra);
        $beforeCounter = $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile WHERE id = (SELECT driver_id FROM pg_temp.waybills_vehicle WHERE id = ?)', [$this->vehicleId]);
        $beforeLocations = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location');

        $this->client->request('POST', $url, $input);

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame($beforeLocations, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame($beforeCounter, $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile WHERE id = (SELECT driver_id FROM pg_temp.waybills_vehicle WHERE id = ?)', [$this->vehicleId]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unsupportedCreateFormActions(): iterable
    {
        yield 'автоподбор' => [['action' => 'fill_route']];
        yield 'обновление показаний' => [['action' => 'refresh_readings']];
        yield 'ручной ввод' => [['manualTrip' => '0']];
        yield 'ручной ввод важнее action' => [['manualTrip' => '0', 'action' => 'fill_route']];
        yield 'неизвестное действие' => [['action' => 'unknown']];
        yield 'некорректная структура action' => [['action' => ['fill_route']]];
    }

    public function test_add_without_an_occupied_vehicle_explains_how_to_choose_one(): void
    {
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET driver_id = NULL WHERE id = ?', [$this->vehicleId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-messages', 'сначала сядьте в автомобиль');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_fill_button_preserves_edited_automatic_pair_without_saving(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $locationId = Uuid::fromString(($response['data'] ?? $response)['id']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент', latitude: 56.8, longitude: 60.6, id: $locationId), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '160';
        $input['number'] = '00041';
        self::assertSelectorTextContains('#number-hint', 'Следующий номер: 1');
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(4, $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(1, $this->waybillSequence());

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $input['trips'][1]['date'] = $input['trips'][2]['date'];
        self::assertSame((string) $locationId, $input['trips'][2]['locationId']);
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(4, $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]'));
        $output = $this->postedTrips($crawler);
        $outputById = [];
        foreach ($output as $trip) {
            $outputById[$trip['id']] = $trip;
        }
        $editedIds = [];
        foreach ([0, 1] as $index) {
            $id = $input['trips'][$index]['id'];
            $editedIds[$id] = true;
            self::assertSame('manual', $outputById[$id]['origin']);
        }
        self::assertSame($input['trips'][1]['date'], $outputById[$input['trips'][1]['id']]['date']);
        foreach ($output as $trip) {
            if (!isset($editedIds[$trip['id']])) {
                self::assertSame('automatic', $trip['origin']);
            }
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url, $input);

        self::assertSame(302, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $origins = $this->connection->fetchAllKeyValue('SELECT id, origin FROM pg_temp.waybills_route_log');
        self::assertCount(4, $origins);
        self::assertEqualsCanonicalizing(array_column($input['trips'], 'id'), array_keys($origins));
        foreach ($origins as $id => $origin) {
            self::assertSame(isset($editedIds[$id]) ? 'manual' : 'automatic', $origin);
        }
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'id' = ? AND location->>'latitude' = '56.8' AND location->>'longitude' = '60.6'", [(string) $locationId]));
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->client->getCrawler()->filter('#trip-rows details summary .wb-badge--manual'));
        self::assertCount(2, $this->client->getCrawler()->filter('#trip-rows details summary .wb-badge--auto'));
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['trips'] = $this->postedTrips($crawler);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET latitude = 55.7, longitude = 37.6 WHERE id = ?', [(string) $locationId]);
        $em->clear();
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseRedirects($showUrl);
        $updatedOrigins = $this->connection->fetchAllKeyValue('SELECT id, origin FROM pg_temp.waybills_route_log');
        ksort($origins);
        ksort($updatedOrigins);
        self::assertSame($origins, $updatedOrigins);
        // Черновик читает актуальные координаты связанной точки, но остаётся автоматическим.
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'id' = ? AND location->>'latitude' = '55.7' AND location->>'longitude' = '37.6'", [(string) $locationId]));
        $this->connection->executeStatement("UPDATE pg_temp.waybills_route_log SET location = jsonb_set(jsonb_set(location, '{latitude}', 'null'::jsonb), '{longitude}', 'null'::jsonb) WHERE location->>'id' = ?", [(string) $locationId]);
        $em->clear();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['trips'] = $this->postedTrips($crawler);
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseRedirects($showUrl);
        // Даже если в снимке поездки координаты очищены, черновик показывает данные справочника.
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'id' = ? AND location->>'latitude' = '55.7'", [(string) $locationId]));
        $crawler = $this->client->request('GET', $showUrl);
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['trips'] = $this->postedTrips($crawler);
        $input['action'] = 'fill_route';
        $input['number'] = '00041';
        self::assertSame($showUrl.'/edit', $crawler->filter('#waybill-form')->attr('action'));
        $crawler = $this->client->request('POST', $crawler->filter('#waybill-form')->attr('action'), $input);
        self::assertResponseIsSuccessful();
        self::assertSame('00041', $crawler->filter('#number')->attr('value'));
        self::assertCount(2, $crawler->filter('#trip-rows input[name$="[origin]"][value="automatic"]'));
        unset($input['action']);
        $input['trips'] = $this->postedTrips($crawler);
        $automaticIds = array_column(array_filter($input['trips'], static fn (array $trip): bool => 'automatic' === $trip['origin']), 'id');
        self::assertCount(2, array_diff($automaticIds, array_keys($updatedOrigins)));
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseRedirects($showUrl);
        self::assertEqualsCanonicalizing(array_column($input['trips'], 'id'), $this->connection->fetchFirstColumn('SELECT id FROM pg_temp.waybills_route_log'));
        self::assertGreaterThanOrEqual(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'id' = ? AND location->>'latitude' = '55.7'", [(string) $locationId]));
    }

    #[DataProvider('foreignTripRequests')]
    public function test_foreign_trip_id_is_rejected_without_changing_saved_data(bool $edit, bool $fill, string $origin): void
    {
        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        self::assertResponseIsSuccessful();

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Плановый клиент'), 15));
        $otherDriver = new DriverProfile(Uuid::v7(), 'other-driver', new DriverDetails(FullName::of('Другой', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'), $this->address('Чужая база'));
        $otherBase = new CatalogLocation(Uuid::v7(), $otherDriver, $this->address('Чужая база'), new \DateTimeImmutable());
        $em->persist($otherBase);
        $otherVehicle = new Vehicle(Uuid::v7(), 'Секретная модель', new RegistrationNumber('B124CC77'), new \DateTimeImmutable('2025-01-01'), $otherBase, 0, BigDecimal::zero());
        $otherVehicle->enter($otherDriver);
        $em->persist($otherDriver);
        $em->persist($otherVehicle);
        $em->flush();

        $foreignDraft = Waybill::createDraft(Uuid::v7(), 2, $otherVehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31 23:59:59')));
        $foreignTrip = new RouteLog(Uuid::v7(), $otherVehicle, null, new \DateTimeImmutable('2026-01-09'), new Destination($this->address('Секретный склад'), 37), RouteLogOrigin::Manual);
        $foreignDraft->setTrips($foreignTrip);
        $this->connection->transactional(fn () => (new WaybillRepository($em, $this->connection))->add($foreignDraft));
        $foreignId = (string) $foreignTrip->id;
        self::assertSame($foreignDraft->getId(), $this->connection->fetchOne('SELECT draft_waybill_id FROM pg_temp.waybills_route_log WHERE id = ?', [$foreignId]));
        $em->clear();

        $input = $this->creationInput($crawler);
        $url = $createUrl;
        $fillRoute = function (array $values) use (&$url, $edit): Crawler {
            if ($edit) {
                $values['action'] = 'fill_route';

                return $this->client->request('POST', $url, $values);
            }
            unset($values['action']);
            $this->client->request('POST', $url.'/route-preview', $values);
            self::assertResponseIsSuccessful();
            $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

            return new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        };
        if ($edit) {
            $input['odometerEnd'] = '130';
            $input['trips'] = [
                ['id' => '', 'date' => '2026-01-06', 'distance' => '15', 'country' => 'Россия', 'city' => 'Свой клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
                ['id' => '', 'date' => '2026-01-07', 'distance' => '15', 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ];
            $this->client->request('POST', $createUrl, $input);
            self::assertResponseRedirects();
            $showUrl = $this->client->getResponse()->headers->get('Location');
            self::assertNotNull($showUrl);
            $url = $showUrl.'/edit';
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $input = [
                '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
                'version' => $crawler->filter('input[name="version"]')->attr('value'),
                'from' => '2026-01-01', 'to' => '2026-01-31', 'odometerEnd' => '130', 'fuelRemaining' => '30',
                'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
                'trips' => $this->postedTrips($crawler), 'refuelings' => [], 'absences' => [],
            ];
        }

        if ('automatic' === $origin) {
            $input['action'] = 'fill_route';
            $input['odometerEnd'] = $edit ? '160' : '130';
            $crawler = $fillRoute($input);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('.form-alert'));
            $trips = $this->postedTrips($crawler);
            $automaticIndexes = array_keys(array_filter($trips, static fn (array $trip): bool => 'automatic' === $trip['origin']));
            self::assertCount(2, $automaticIndexes);
            [$first, $second] = $automaticIndexes;
            self::assertSame($trips[$first]['pairId'], $trips[$second]['pairId']);
            foreach ($automaticIndexes as $index) {
                self::assertTrue(Uuid::isValid($trips[$index]['id']));
                self::assertSame([$trips[$index]['date'], $trips[$index]['distance'], $trips[$index]['country'], $trips[$index]['city']],
                    [$trips[$index]['originalDate'], $trips[$index]['originalDistance'], $trips[$index]['originalCountry'], $trips[$index]['originalCity']]);
            }

            // Неподменённая пара полностью заменяется при повторном заполнении.
            $input['trips'] = $trips;
            $crawler = $fillRoute($input);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('.form-alert'));
            self::assertSame([], array_values(array_intersect([$trips[$first]['id'], $trips[$second]['id']], array_column($this->postedTrips($crawler), 'id'))));
            $trips[$first]['id'] = $foreignId;
            $input['trips'] = $trips;
        } else {
            $input['odometerEnd'] = $edit ? '145' : '115';
            $input['trips'][] = [
                'id' => $foreignId, 'date' => '2026-01-20', 'distance' => '15', 'country' => 'Россия', 'city' => 'Подставленная точка', 'cityType' => 'city',
                'street' => 'Тестовая', 'house' => '1', 'enterprise' => 'Подставленное предприятие', 'origin' => 'manual',
                'originalDate' => '2026-01-20', 'originalDistance' => '15', 'originalCountry' => 'Россия', 'originalCity' => 'Подставленная точка', 'originalCityType' => 'city',
                'originalStreet' => 'Тестовая', 'originalHouse' => '1', 'originalEnterprise' => 'Подставленное предприятие',
            ];
            $control = $input;
            $control['action'] = 'fill_route';
            $controlId = (string) Uuid::v7();
            $control['trips'][array_key_last($control['trips'])]['id'] = $controlId;
            $crawler = $fillRoute($control);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('.form-alert'));
            self::assertContains($controlId, array_column($this->postedTrips($crawler), 'id'));
        }
        if ($fill && $edit) {
            $input['action'] = 'fill_route';
        } else {
            unset($input['action']);
        }

        $tripsBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_route_log ORDER BY id');
        $draftsBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_waybill ORDER BY id');
        $vehiclesBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_vehicle ORDER BY id');
        $driversBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_driver_profile ORDER BY id');
        self::assertCount($edit ? 3 : 1, $tripsBefore);
        self::assertCount($edit ? 2 : 1, $draftsBefore);

        $crawler = $this->client->request('POST', $fill && !$edit ? $url.'/route-preview' : $url, $input);

        self::assertResponseStatusCodeSame(422);
        $message = $fill && !$edit
            ? json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['message']
            : trim($crawler->filter('.form-alert-title + div')->text());
        self::assertSame('Поездка не принадлежит этому черновику.', $message);
        foreach (['Секретная модель', 'B124CC77', 'Другой водитель', 'Чужая база', 'Секретный склад'] as $foreignData) {
            self::assertStringNotContainsString($foreignData, (string) $this->client->getResponse()->getContent());
        }
        self::assertSame($tripsBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_route_log ORDER BY id'));
        self::assertSame($draftsBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_waybill ORDER BY id'));
        self::assertSame($vehiclesBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_vehicle ORDER BY id'));
        self::assertSame($driversBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_driver_profile ORDER BY id'));
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function foreignTripRequests(): iterable
    {
        yield 'create manual' => [false, false, 'manual'];
        yield 'create automatic' => [false, false, 'automatic'];
        yield 'update manual' => [true, false, 'manual'];
        yield 'update automatic' => [true, false, 'automatic'];
        yield 'fill create manual' => [false, true, 'manual'];
        yield 'fill create removable automatic pair' => [false, true, 'automatic'];
        yield 'fill edit manual' => [true, true, 'manual'];
        yield 'fill edit removable automatic pair' => [true, true, 'automatic'];
    }

    public function test_deadlock_during_save_is_shown_without_persisting_the_waybill(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '105';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $locationsBefore = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location');
        $numberBefore = $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile');
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.raise_trip_deadlock() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'test deadlock' USING ERRCODE = '40P01';
            END;
            $$
            SQL);
        $this->connection->executeStatement('CREATE TRIGGER trip_deadlock BEFORE INSERT ON pg_temp.waybills_route_log FOR EACH ROW EXECUTE FUNCTION pg_temp.raise_trip_deadlock()');

        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Не удалось сохранить путевой лист из-за одновременного изменения. Попробуйте ещё раз.', trim($crawler->filter('.form-alert-title + div')->text()));
        self::assertSelectorExists('input[name="odometerEnd"][value="105"]');
        self::assertSelectorExists('input[name="trips[0][distance]"][value="5"]');
        self::assertSelectorExists('input[name="trips[0][city]"][value="Клиент"]');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame($locationsBefore, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame($numberBefore, $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile'));
    }

    public function test_new_manual_trip_ids_with_original_snapshots_are_saved_on_create_and_edit(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);
        $firstId = (string) Uuid::v7();
        $input['odometerEnd'] = '115';
        $input['trips'] = [[
            'id' => $firstId, 'date' => '2026-01-10', 'distance' => '15', 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'origin' => 'manual',
            'originalDate' => '2026-01-10', 'originalDistance' => '15', 'originalCountry' => 'Россия', 'originalCity' => 'Клиент',
        ]];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame($firstId, $this->connection->fetchOne('SELECT id FROM pg_temp.waybills_route_log'));
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['odometerEnd'] = '130';
        $input['trips'] = $this->postedTrips($crawler);
        $secondId = (string) Uuid::v7();
        $input['trips'][] = [
            'id' => $secondId, 'date' => '2026-01-11', 'distance' => '15', 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'origin' => 'manual',
            'originalDate' => '2026-01-11', 'originalDistance' => '15', 'originalCountry' => 'Россия', 'originalCity' => 'База',
        ];
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseRedirects($showUrl);
        self::assertSame([$firstId, $secondId], $this->connection->fetchFirstColumn('SELECT id FROM pg_temp.waybills_route_log ORDER BY occurred_at'));
    }

    public function test_new_manual_trips_survive_repeated_fill_and_save_on_create_and_edit(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '140';
        $input['trips'] = [['id' => '', 'date' => '2026-01-13', 'distance' => '10', 'country' => 'Россия', 'city' => 'Ручная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(3, $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]'));
        $manual = array_values(array_filter($this->postedTrips($crawler), static fn (array $trip): bool => 'manual' === $trip['origin']));
        self::assertCount(1, $manual);
        self::assertSame('', $manual[0]['id']);

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(3, $this->postedTrips($crawler));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'manual'"));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $trips = $this->postedTrips($crawler);
        $last = $trips[array_key_last($trips)];
        $trips[] = ['id' => '', 'date' => $last['date'], 'distance' => '5', 'country' => 'Россия', 'city' => 'Дополнительная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'];
        $edit = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31', 'odometerEnd' => '145', 'fuelRemaining' => '30',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => $trips, 'refuelings' => [], 'absences' => [], 'action' => 'fill_route',
        ];
        $crawler = $this->client->request('POST', $showUrl.'/edit', $edit);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.form-alert'));
        self::assertCount(4, $this->postedTrips($crawler));
        $manual = array_values(array_filter($this->postedTrips($crawler), static fn (array $trip): bool => 'manual' === $trip['origin']));
        self::assertCount(2, $manual);
        self::assertSame(1, count(array_filter($manual, static fn (array $trip): bool => '' === $trip['id'])));

        $edit['trips'] = $this->postedTrips($crawler);
        $crawler = $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseIsSuccessful();
        self::assertCount(4, $this->postedTrips($crawler));
        unset($edit['action']);
        $edit['trips'] = $this->postedTrips($crawler);
        $this->client->request('POST', $showUrl.'/edit', $edit);

        self::assertResponseRedirects($showUrl);
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'manual'"));
        self::assertSame(145, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
    }

    public function test_insert_between_same_day_trips_saves_only_calendar_dates(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '120';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10T10:00:00', 'distance' => '10', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-10T18:00:00', 'distance' => '10', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $trips = $this->postedTrips($crawler);
        $firstId = $trips[0]['id'];
        $nextId = $trips[1]['id'];
        array_splice($trips, 1, 0, [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Вставленная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']]);
        $edit = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31', 'odometerEnd' => '125', 'fuelRemaining' => '30',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => $trips, 'refuelings' => [], 'absences' => [],
        ];
        $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseRedirects($showUrl);

        $saved = $this->connection->fetchAllAssociative('SELECT id, previous_id, occurred_at FROM pg_temp.waybills_route_log');
        $byId = array_column($saved, null, 'id');
        self::assertArrayHasKey($firstId, $byId);
        self::assertArrayHasKey($nextId, $byId);
        $insertedRows = array_values(array_filter($saved, static fn (array $row): bool => $row['previous_id'] === $firstId && $row['id'] !== $nextId));
        self::assertCount(1, $insertedRows);
        $insertedId = $insertedRows[0]['id'];
        self::assertSame($insertedId, $byId[$nextId]['previous_id']);
        self::assertSame(['2026-01-10'], array_values(array_unique(array_column($saved, 'occurred_at'))));
        self::assertSame(125, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
    }

    public function test_fill_replaces_outdated_automatic_pairs_after_a_later_manual_trip_is_inserted(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '10', 'enterprise' => 'ООО База', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        self::assertResponseStatusCodeSame(201);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $baseId = Uuid::fromString(($response['data'] ?? $response)['id']);
        $base = new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '10', 'ООО База', 56.8, 60.6, $baseId);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->setVehicleLocation($vehicle, $base);
        $this->setBase($vehicle->driver(), $base);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '160';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $input['fillReceipt'] = $preview['fillReceipt'];
        $trips = $this->postedTrips($crawler);
        self::assertCount(4, $trips);
        self::assertSame(['automatic', 'automatic', 'automatic', 'automatic'], array_column($trips, 'origin'));
        self::assertSame($trips[0]['pairId'], $trips[1]['pairId']);
        self::assertSame($trips[2]['pairId'], $trips[3]['pairId']);
        self::assertNotSame($trips[0]['pairId'], $trips[2]['pairId']);
        self::assertSame($trips[0]['date'], $trips[1]['date']);
        self::assertSame($trips[2]['date'], $trips[3]['date']);
        self::assertNotSame($trips[0]['date'], $trips[2]['date']);

        $departureFields = array_flip(['locationId', 'country', 'city', 'cityType', 'street', 'house', 'enterprise', 'originalLatitude', 'originalLongitude']);
        $departure = array_intersect_key($trips[1], $departureFields);
        self::assertSame([
            'locationId' => (string) $baseId, 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная',
            'house' => '10', 'enterprise' => 'ООО База', 'originalLatitude' => '56.8', 'originalLongitude' => '60.6',
        ], $departure);
        // Первая генерация ограничена январём, поэтому ручная поездка всегда позже обеих пар.
        $manual = [
            'id' => '', 'date' => '2026-02-01', 'distance' => '10', 'country' => 'Россия', 'city' => 'Ручная', 'cityType' => 'city',
            'street' => 'Тестовая', 'house' => '1', 'enterprise' => 'ООО Получатель', 'origin' => 'manual',
        ];
        self::assertLessThan($manual['date'], $trips[2]['date']);
        array_splice($trips, 2, 0, [$manual]);
        $input['to'] = '2026-02-28';
        $input['odometerEnd'] = '170';
        $input['trips'] = $trips;

        for ($fill = 0; $fill < 2; ++$fill) {
            $this->client->request('POST', $url.'/route-preview', $input);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
            $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
            $input['fillReceipt'] = $preview['fillReceipt'];
            $trips = $this->postedTrips($crawler);
            self::assertCount(5, $trips);
            self::assertSame(['automatic', 'automatic', 'automatic', 'automatic', 'manual'], array_column($trips, 'origin'));
            self::assertSame($trips[0]['date'], $trips[1]['date']);
            self::assertSame($trips[2]['date'], $trips[3]['date']);
            self::assertNotSame($trips[0]['date'], $trips[2]['date']);
            self::assertSame($manual, array_intersect_key($trips[4], $manual));
            self::assertSame($departure, array_intersect_key($trips[3], $departureFields));
            $dates = array_column($trips, 'date');
            $sortedDates = $dates;
            sort($sortedDates);
            self::assertSame($sortedDates, $dates);
            self::assertSame(70, array_sum(array_column($trips, 'distance')));
            $input['trips'] = $trips;
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(4, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'automatic'"));
        $saved = $this->connection->fetchAssociative("SELECT trip.id, trip.occurred_at, trip.distance, trip.location, predecessor.location AS departure FROM pg_temp.waybills_route_log trip JOIN pg_temp.waybills_route_log predecessor ON predecessor.id = trip.previous_id WHERE trip.origin = 'manual'");
        self::assertNotFalse($saved);
        self::assertSame($manual['date'], $saved['occurred_at']);
        self::assertSame((int) $manual['distance'], (int) $saved['distance']);
        $location = json_decode($saved['location'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($manual['country'], $location['country']);
        self::assertSame($manual['city'], $location['city']['name']);
        self::assertSame($manual['cityType'], $location['city']['type']);
        self::assertSame($manual['street'], $location['street']);
        self::assertSame($manual['house'], $location['house']);
        self::assertSame($manual['enterprise'], $location['enterprise']);
        self::assertJsonStringEqualsJsonString(json_encode($base, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $saved['departure']);
        self::assertSame(170, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $trips = $this->postedTrips($crawler);
        self::assertSame((string) $saved['id'], $trips[4]['id']);
        self::assertLessThan('2026-01-31', $trips[2]['date']);
        $detour = ['id' => '', 'date' => '2026-01-31', 'distance' => '5', 'country' => 'Россия', 'city' => 'Промежуточная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'origin' => 'manual'];
        $return = ['id' => '', 'date' => '2026-01-31', 'distance' => '5', 'locationId' => (string) $baseId, 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '10', 'enterprise' => 'ООО База', 'origin' => 'manual'];
        array_splice($trips, 2, 0, [$detour, $return]);
        $edit = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-02-28', 'odometerEnd' => '180', 'fuelRemaining' => '30',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => $trips, 'refuelings' => [], 'absences' => [], 'action' => 'fill_route',
        ];
        for ($fill = 0; $fill < 2; ++$fill) {
            $crawler = $this->client->request('POST', $showUrl.'/edit', $edit);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
            self::assertCount(0, $crawler->filter('.form-alert'));
            $trips = $this->postedTrips($crawler);
            self::assertCount(7, $trips);
            self::assertCount(3, array_filter($trips, static fn (array $trip): bool => 'manual' === $trip['origin']));
            self::assertCount(1, array_filter($trips, static fn (array $trip): bool => $trip['id'] === $saved['id']));
            $dates = array_column($trips, 'date');
            $sortedDates = $dates;
            sort($sortedDates);
            self::assertSame($sortedDates, $dates);
            self::assertSame(80, array_sum(array_column($trips, 'distance')));
            $edit['trips'] = $trips;
        }
        unset($edit['action']);
        $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseRedirects($showUrl);
        $departure = $this->connection->fetchOne('SELECT predecessor.location FROM pg_temp.waybills_route_log trip JOIN pg_temp.waybills_route_log predecessor ON predecessor.id = trip.previous_id WHERE trip.id = ?', [$saved['id']]);
        self::assertIsString($departure);
        self::assertJsonStringEqualsJsonString(json_encode($base, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $departure);
        self::assertSame(180, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
    }

    public function test_fill_does_not_treat_manually_changed_address_as_base_with_stale_catalog_id(): void
    {
        [$base] = $this->prepareCatalogRoute();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->setVehicleLocation($vehicle, $this->address('Стартовая'));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $input['trips'] = [[
            'id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $base->id,
            'country' => 'Россия', 'city' => 'Изменённый вручную адрес', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '',
        ]];

        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Нет доступных участков нахождения на базе', $response['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame(56.8, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $base->id]));
    }

    public function test_destination_can_be_removed_from_my_routes_by_location(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $token = (string) $crawler->filter('#deleteModal input[name="_token"]')->attr('value');
        self::assertNotSame('', $token);

        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$destination->id, ['_token' => $token], server: ['HTTP_REFERER' => $url]);

        self::assertResponseRedirects($url);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
    }

    public function test_fill_with_only_occupied_working_day_preserves_form_without_saving(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['from'] = '2026-01-12';
        $input['to'] = '2026-01-12';
        $input['odometerEnd'] = '140';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-12', 'distance' => '10', 'locationId' => (string) $destination->id, 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
            ['id' => '', 'date' => '2026-01-12', 'distance' => '10', 'locationId' => (string) $base->id, 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
        ];

        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Нет доступных рабочих дат для автоматических поездок', $response['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
    }

    public function test_selected_locations_keep_coordinates_through_preview_and_save(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '140';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $destination->id, 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $base->id, 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
        ];

        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(4, $this->postedTrips($crawler));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));

        $input['odometerEnd'] = '120';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        foreach ([$base, $destination] as $selected) {
            $saved = json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log WHERE location->>\'id\' = ?', [(string) $selected->id]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame((string) $selected->id, $saved['id']);
            self::assertSame(56.8, $saved['latitude']);
            self::assertSame(60.6, $saved['longitude']);
        }
    }

    public function test_new_manual_point_coordinates_survive_preview_and_are_saved(): void
    {
        [$base] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['odometerEnd'] = '140';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => '', 'linked' => '0', 'country' => 'Россия', 'city' => 'Новая точка', 'cityType' => 'city', 'street' => 'Ручная', 'house' => '7', 'enterprise' => '', 'latitude' => '0', 'longitude' => '0'],
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $base->id, 'linked' => '1', 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
        ];
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $rows = $this->postedTrips($crawler);
        self::assertSame('Новая точка', $rows[0]['city']);
        self::assertSame('0', $rows[0]['latitude']);
        self::assertSame('0', $rows[0]['longitude']);
        $input['trips'] = $rows;
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $saved = $this->connection->fetchAssociative("SELECT id, latitude, longitude FROM pg_temp.waybills_location WHERE city = 'Новая точка'");
        self::assertIsArray($saved);
        self::assertEquals(0.0, $saved['latitude']);
        self::assertEquals(0.0, $saved['longitude']);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'id' = ? AND location->>'latitude' = '0' AND location->>'longitude' = '0'", [$saved['id']]));
    }

    public function test_preview_after_concurrent_point_change_keeps_input_without_writing_catalog(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['odometerEnd'] = '140';
        $input['trips'] = [];
        foreach ([$destination, $base] as $location) {
            $input['trips'][] = [
                'id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $location->id,
                'linked' => '1',
                'country' => $location->country, 'city' => $location->city->name, 'cityType' => $location->city->type->value,
                'street' => $location->street, 'house' => $location->house, 'enterprise' => '',
                'latitude' => (string) $location->latitude, 'longitude' => (string) $location->longitude,
            ];
        }
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET latitude = 1, longitude = 2 WHERE id = ?', [(string) $destination->id]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $rows = $this->postedTrips($crawler);
        self::assertGreaterThanOrEqual(2, count($rows));
        self::assertSame('2026-01-10', $rows[0]['date']);
        self::assertSame('10', $rows[0]['distance']);
        self::assertSame((string) $destination->id, $rows[0]['locationId']);
        self::assertSame(1.0, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
        self::assertSame(2.0, (float) $this->connection->fetchOne('SELECT longitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_approval_uses_coordinates_saved_by_separate_point_edit(): void
    {
        $url = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $pointId = $values['trips'][0]['locationId'];
        $this->client->request('POST', '/cabinet/waybill/locations/'.$pointId, [
            '_token' => (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value'),
            'locationProof' => (string) $crawler->filter('[data-role="location-edit"][data-location-id="'.$pointId.'"]')->first()->attr('data-location-proof'),
            'location' => ['country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Старая улица', 'house' => '1', 'enterprise' => '', 'latitude' => '0', 'longitude' => '0'],
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertEquals(0.0, $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$pointId]));
        $values['action'] = 'approve';

        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects($url);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame(0.0, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$pointId]));
        $snapshot = json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log WHERE location->>\'id\' = ?', [$pointId]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $snapshot['latitude']);
        self::assertSame(0, $snapshot['longitude']);
    }

    public function test_validation_error_preserves_pending_coordinates_and_original_proof(): void
    {
        $url = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $proof = $values['trips'][0]['locationProof'];
        self::assertNotSame('', $proof);
        $values['trips'][0]['latitude'] = '0';
        $values['trips'][0]['longitude'] = '0';
        $values['trips'][0]['distance'] = '0';

        $crawler = $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseStatusCodeSame(422);
        $trip = $this->postedTrips($crawler)[0];
        self::assertSame('0', $trip['latitude']);
        self::assertSame('0', $trip['longitude']);
        self::assertSame($proof, $trip['locationProof']);
        self::assertNull($this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$trip['locationId']]));
    }

    public function test_manual_return_preserves_current_location_coordinates(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $current = $em->find(CatalogLocation::class, (string) $vehicle->currentLocation()->id);
        $current->change(Location::fromArray(['country' => 'Россия', 'city' => ['name' => 'База', 'type' => 'city'], 'street' => 'Транспортная', 'house' => '1', 'latitude' => 56.8, 'longitude' => 60.6]), new \DateTimeImmutable());
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10', 'distance' => '15', 'country' => 'Россия', 'city' => 'Завод', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-10', 'distance' => '15', 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
        ];
        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'latitude' = '56.8' AND location->>'longitude' = '60.6'"));
    }

    public function test_driver_can_use_foreign_vehicle_snapshot_and_foreign_point(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $baseId = Uuid::v7();
        $base = $this->address('База', latitude: 56.8, longitude: 60.6, id: $baseId);
        $foreignId = Uuid::v7();
        $foreignProfile = $this->createProfile('other-owner');
        $foreignBase = new CatalogLocation($baseId, $foreignProfile, $base, new \DateTimeImmutable());
        $em->persist($foreignBase);
        $em->persist(new CatalogLocation($foreignId, $foreignProfile, $this->address('Чужая'), new \DateTimeImmutable()));
        (new \ReflectionProperty($vehicle, 'currentLocation'))->setValue($vehicle, $foreignBase);
        $em->flush();
        $this->client->request('GET', '/cabinet/waybill/sheets');
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31 23:59:59')));
        $catalog = static::getContainer()->get(LocationCatalog::class);
        $date = new \DateTimeImmutable('2026-01-10');
        $known = $catalog->resolveTrips($waybill, null, new TripInput(null, $date, new Destination($this->address('База', id: $baseId), 15)));
        self::assertSame(56.8, $known[0]->destination->location->latitude);
        self::assertSame((string) $baseId, (string) $known[0]->destination->location->id);

        $foreign = $catalog->resolveTrips($waybill, null, new TripInput(null, $date, new Destination($this->address('Чужая', id: $foreignId), 15)));
        self::assertSame((string) $foreignId, (string) $foreign[0]->destination->location->id);
        self::assertSame('Чужая', $foreign[0]->destination->location->city?->name);
        self::assertSame($foreignProfile->getId(), $this->connection->fetchOne('SELECT profile_id FROM pg_temp.waybills_location WHERE id = ?', [(string) $foreignId]));
    }

    public function test_legacy_client_omitted_coordinates_survive_fill_and_save(): void
    {
        $this->quickLocation(['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'latitude' => '56.8', 'longitude' => '60.6']);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $locationId = Uuid::fromString(($response['data'] ?? $response)['id']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент', latitude: 56.8, longitude: 60.6, id: $locationId), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['odometerEnd'] = '160';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');

        $trip = $this->postedTrips($crawler)[0];
        self::assertSame((string) $locationId, $trip['locationId']);
        $trip['id'] = '';
        $trip['origin'] = 'manual';
        unset($trip['latitude'], $trip['longitude']);
        $input['trips'] = [$trip];
        $input['fillReceipt'] = $preview['fillReceipt'];
        $input['odometerEnd'] = '115';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $trips = $this->postedTrips($crawler);
        $manual = array_values(array_filter($trips, static fn (array $row): bool => 'manual' === $row['origin'] && (string) $locationId === $row['locationId']));
        self::assertCount(1, $manual);
        self::assertEquals(56.8, $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $locationId]));
        self::assertEquals(60.6, $this->connection->fetchOne('SELECT longitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $locationId]));
        $input['trips'] = $trips;
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $stored = $this->connection->fetchAssociative('SELECT latitude, longitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $locationId]);
        self::assertEquals(56.8, $stored['latitude']);
        self::assertEquals(60.6, $stored['longitude']);
        $snapshot = json_decode((string) $this->connection->fetchOne("SELECT location FROM pg_temp.waybills_route_log WHERE location->>'id' = ?", [(string) $locationId]), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals(56.8, $snapshot['latitude']);
        self::assertEquals(60.6, $snapshot['longitude']);
    }

    public function test_repeated_fill_and_save_preserve_structured_address_and_zero_coordinates(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $address = Location::fromArray([
            'country' => 'Россия', 'city' => ['name' => 'Клиент', 'type' => 'city'],
            'streetType' => 'avenue', 'street' => 'Примерный', 'house' => '2, корп. 1',
            'latitude' => 0.0, 'longitude' => 0.0,
        ]);
        $this->replaceDestinations($vehicle->driver(), new Destination($address, 15));
        $em->flush();

        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['odometerEnd'] = '160';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $trips = $this->postedTrips($crawler);
        $destinations = array_values(array_filter($trips, static fn (array $trip): bool => 'Клиент' === $trip['city']));
        self::assertCount(2, $destinations);
        foreach ($destinations as $destination) {
            self::assertSame('avenue', $destination['streetType']);
            self::assertSame('2, корп. 1', $destination['house']);
            self::assertSame('0', $destination['latitude']);
            self::assertSame('0', $destination['longitude']);
        }

        $input['trips'] = $trips;
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'streetType' = 'avenue' AND location->>'latitude' = '0' AND location->>'longitude' = '0'"));
    }

    public function test_repeated_fill_preserves_coordinates_of_legacy_points_without_ids(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент', latitude: 56.8, longitude: 60.6), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '160';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(4, $crawler->filter('#trip-rows input[name$="[origin]"][value="automatic"]'));

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(4, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'automatic'"));
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE location->>'latitude' = '56.8' AND location->>'longitude' = '60.6'"));
    }

    public function test_monthly_catalog_route_survives_repeated_fill_and_save_with_44_trips(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $locationId = Uuid::fromString(($response['data'] ?? $response)['id']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент', latitude: 56.8, longitude: 60.6, id: $locationId), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        $input = array_merge($this->creationInput($crawler), [
            'from' => '2026-04-01', 'to' => '2026-04-30', 'odometerEnd' => '760',
        ]);
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(44, $this->postedTrips($crawler));

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(44, $this->postedTrips($crawler));

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        self::assertSame(44, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(760, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
    }

    public function test_unchanged_automatic_return_uses_settings_snapshot_instead_of_predecessor_coordinates(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $baseId = Uuid::fromString(($response['data'] ?? $response)['id']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $settlement = new Settlement('База', SettlementType::City);
        $previousBase = new Location('Россия', $settlement, 'Транспортная', '1', id: $baseId);
        $configuredBase = new Location('Россия', $settlement, 'Транспортная', '1', latitude: 56.8, longitude: 60.6, id: $baseId);
        $this->setVehicleLocation($vehicle, $this->address('Начальная точка'));
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2025-12-31'), new Destination($previousBase, 5), RouteLogOrigin::Manual);
        $em->persist($previous);
        $this->setBase($vehicle->driver(), $configuredBase);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $trips = $this->postedTrips($crawler);
        self::assertCount(2, $trips);
        self::assertSame((string) $baseId, $trips[1]['locationId']);
        self::assertSame('56.8', $trips[1]['originalLatitude']);

        $input['fillReceipt'] = $preview['fillReceipt'];
        $input['trips'] = $trips;
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(2, $crawler->filter('#trip-rows input[name$="[origin]"][value="automatic"]'));

        $input['fillReceipt'] = $preview['fillReceipt'];
        $input['trips'] = $this->postedTrips($crawler);
        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'automatic'"));
        $saved = json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log WHERE location->>\'id\' = ? AND draft_waybill_id IS NOT NULL', [(string) $baseId]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(56.8, $saved['latitude']);
        self::assertSame(60.6, $saved['longitude']);
    }

    public function test_editing_shared_location_coordinates_keeps_pair_automatic(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент', latitude: 56.8, longitude: 60.6), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');

        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame(['automatic', 'automatic'], array_column($input['trips'], 'origin'));
        $this->client->request('POST', '/cabinet/waybill/locations/'.$input['trips'][0]['locationId'], [
            '_token' => $this->csrfToken('waybill_location_edit'),
            'locationProof' => $input['trips'][0]['locationProof'],
            'location' => ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'latitude' => '1.1', 'longitude' => '2.2'],
        ]);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        $saved = json_decode((string) $this->connection->fetchOne("SELECT location FROM pg_temp.waybills_route_log WHERE location->'city'->>'name' = 'Клиент'"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1.1, $saved['latitude']);
        self::assertSame(2.2, $saved['longitude']);
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'automatic'"));
    }

    public function test_converted_unsaved_pair_preserves_explicit_coordinate_changes(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент', latitude: 56.8, longitude: 60.6), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');

        $input['odometerEnd'] = '131';
        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        $input['trips'][0]['distance'] = '16';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame(['manual', 'manual'], array_column($input['trips'], 'origin'));
        $this->client->request('POST', '/cabinet/waybill/locations/'.$input['trips'][0]['locationId'], [
            '_token' => $this->csrfToken('waybill_location_edit'),
            'locationProof' => $input['trips'][0]['locationProof'],
            'location' => ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'latitude' => '1.1', 'longitude' => '2.2'],
        ]);
        self::assertResponseIsSuccessful();

        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE origin = 'manual'"));
        $saved = json_decode((string) $this->connection->fetchOne("SELECT location FROM pg_temp.waybills_route_log WHERE location->'city'->>'name' = 'Клиент'"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1.1, $saved['latitude']);
        self::assertSame(2.2, $saved['longitude']);
    }

    public function test_return_reuses_predecessor_snapshot_after_driver_change(): void
    {
        self::markTestSkipped('Сценарий одинаковых баз разных водителей отложен по согласованию.');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $baseId = Uuid::v7();
        $foreignId = Uuid::v7();
        $base = $this->address('Фактическая база', latitude: 56.8, longitude: 60.6, id: $baseId);
        $previousDriver = $this->createProfile('previous-driver');
        $em->persist(new CatalogLocation($baseId, $previousDriver, $base, new \DateTimeImmutable()));
        $em->persist(new CatalogLocation($foreignId, $previousDriver, $this->address('Чужая'), new \DateTimeImmutable()));
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2025-12-31'), new Destination($base, 5), RouteLogOrigin::Manual);
        $em->persist($previous);
        $this->setBase($vehicle->driver(), $this->address('Фактическая база', latitude: 56.8, longitude: 60.6));
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $input['trips'] = $this->postedTrips($crawler);
        $input['fillReceipt'] = $preview['fillReceipt'];
        self::assertSame((string) $baseId, $input['trips'][1]['locationId']);
        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects();
        $saved = json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log WHERE location->>\'id\' = ? AND draft_waybill_id IS NOT NULL', [(string) $baseId]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(56.8, $saved['latitude']);
        self::assertSame(60.6, $saved['longitude']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location WHERE id = ?', [(string) $baseId]));

        $this->client->request('GET', '/cabinet/waybill/sheets');
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $draft = Waybill::createDraft(Uuid::v7(), 2, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-02-28')));
        $catalog = static::getContainer()->get(LocationCatalog::class);
        $known = $catalog->resolveTrips(
            $draft,
            $previous,
            new TripInput(null, new \DateTimeImmutable('2026-02-10'), new Destination($this->address('Фактическая база', id: $baseId), 15)),
        );
        self::assertSame(56.8, $known[0]->destination->location->latitude);

        $foreign = $catalog->resolveTrips(
            $draft,
            $previous,
            new TripInput(null, new \DateTimeImmutable('2026-02-10'), new Destination($this->address('Чужая', id: $foreignId), 15)),
        );
        self::assertSame((string) $foreignId, (string) $foreign[0]->destination->location->id);
    }

    public function test_fill_button_skips_dates_before_vehicle_history(): void
    {
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET initial_at = ? WHERE id = ?', ['2026-01-20 15:00:00', $this->vehicleId]);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $trips = $this->postedTrips($crawler);
        self::assertCount(2, $trips);
        self::assertCount(1, array_unique(array_column($trips, 'date')));
        self::assertGreaterThanOrEqual('2026-01-20', $trips[0]['date']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_quick_location_api_keeps_explicit_coordinate_values_distinct(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'Екатеринбург', 'cityType' => 'city', 'street' => 'Ирбитская', 'house' => '8', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        $first = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $first = $first['data'] ?? $first;
        $payload['latitude'] = '';
        $payload['longitude'] = '';
        $this->quickLocation($payload);
        $second = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $second = $second['data'] ?? $second;

        self::assertNotSame($first['id'], $second['id']);
        self::assertSame(56.8, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$first['id']]));
        self::assertNull($this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$second['id']]));
    }

    public function test_explicit_trip_coordinate_changes_are_not_replaced_with_old_values(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $locationId = Uuid::fromString(($response['data'] ?? $response)['id']);
        $vehicle = static::getContainer()->get(EntityManagerInterface::class)->find(Vehicle::class, $this->vehicleId);
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31 23:59:59')));
        $city = 'Клиент';
        $date = new \DateTimeImmutable('2026-01-10');
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, $date, new Destination($this->address($city, latitude: 56.8, longitude: 60.6, id: $locationId), 15), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $catalog = static::getContainer()->get(LocationCatalog::class);

        $changed = $catalog->resolveTrips($waybill, null, new TripInput($trip->id, $date, new Destination($this->address($city, latitude: 57.0, longitude: 61.0, id: $locationId), 15)));
        self::assertSame(57.0, $changed[0]->destination->location->latitude);
        $cleared = $catalog->resolveTrips($waybill, null, new TripInput($trip->id, $date, new Destination($this->address($city, id: $locationId), 15)));
        // Незаполненные в форме координаты берутся из справочника, а не теряются.
        self::assertSame(56.8, $cleared[0]->destination->location->latitude);
    }

    public function test_vehicle_creation_links_initial_location_to_catalog(): void
    {
        $payload = ['country' => 'Россия', 'city' => 'Екатеринбург', 'cityType' => 'city', 'street' => 'Ирбитская', 'house' => '8', 'enterprise' => '', 'latitude' => '56.8', 'longitude' => '60.6'];
        $this->quickLocation($payload);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        $url = '/cabinet/waybill/vehicle/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->assertOrdinaryLocationFields($crawler, 'initial', nested: false);
        self::assertSelectorExists('select[name="initialCityType"] option[value="city"][selected]');
        self::assertSelectorExists('#locationCreateModal select[data-location-create-modal-target="cityType"] option[value="city"][selected]');
        self::assertSelectorExists('input[name="initialLatitude"]');
        self::assertSelectorExists('input[name="initialLongitude"]');
        self::assertSelectorExists('[data-location-create-modal-target="latitude"]');
        self::assertSelectorExists('[data-location-create-modal-target="longitude"]');

        $input = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'model' => 'Новый автомобиль', 'registrationNumber' => 'B123CC77', 'vehicleType' => 'Легковой', 'fuelTypes' => ['АИ-95'], 'defaultFuelType' => 'АИ-95', 'consumptionRate' => '',
            'initialAt' => '2026-01-02T10:30', 'initialLocationId' => $location['id'], 'initialCountry' => 'Россия', 'initialCity' => 'Екатеринбург', 'initialCityType' => 'city',
            'initialStreet' => 'Ирбитская', 'initialHouse' => '8', 'initialEnterprise' => '',
            'initialOdometer' => '0', 'initialFuelRemaining' => '10',
        ];
        $invalidInput = $input;
        $invalidInput['registrationNumber'] = 'А123';
        $invalidInput['initialLocationId'] = '';
        $invalidInput['initialCityType'] = 'selo';
        $this->client->request('POST', $url, $invalidInput);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('select[name="initialCityType"] option[value="selo"][selected]');
        $invalidInput['initialCityType'] = '';
        $this->client->request('POST', $url, $invalidInput);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorNotExists('select[name="initialCityType"] option[selected]');
        $invalidInput['initialCityType'] = 'selo';
        $invalidInput['registrationNumber'] = 'B125CC77';
        $this->client->request('POST', $url, $invalidInput);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $manualLocation = $this->vehicleLocation('b125cc77');
        self::assertSame(['name' => 'Екатеринбург', 'type' => 'selo'], $manualLocation['city']);
        $this->client->request('POST', $url, $input);

        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $initialLocation = $this->vehicleLocation('b123cc77');
        self::assertSame($location['id'], $initialLocation['id']);
        self::assertSame(['name' => 'Екатеринбург', 'type' => 'city'], $initialLocation['city']);
        self::assertSame(56.8, $initialLocation['latitude']);
        self::assertSame(60.6, $initialLocation['longitude']);
        $input['registrationNumber'] = 'B124CC77';
        $input['initialLocationId'] = '';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $typedLocation = $this->vehicleLocation('b124cc77');
        self::assertSame($location['id'], $typedLocation['id']);
        self::assertSame(56.8, $typedLocation['latitude']);
    }

    public function test_saving_driver_details_preserves_base_and_coordinates(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->setBase($vehicle->driver(), $this->address('База', latitude: 56.8, longitude: 60.6));
        $em->flush();
        $url = '/cabinet/waybills/profile/edit';
        $crawler = $this->client->request('GET', $url);
        $this->client->request('POST', $url, [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'lastName' => 'Водитель', 'firstName' => 'Иван', 'middleName' => '', 'licenseNumber' => '1234567890', 'licenseIssuedAt' => '2020-01-01', 'snils' => '11223344595',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=driver');
        $base = $this->connection->fetchAssociative('SELECT l.id, l.latitude, l.longitude FROM pg_temp.waybills_driver_profile p JOIN pg_temp.waybills_location l ON l.id = p.base_location_id');
        self::assertTrue(Uuid::isValid($base['id']));
        self::assertSame(56.8, (float) $base['latitude']);
        self::assertSame(60.6, (float) $base['longitude']);
    }

    public function test_profile_uses_separately_corrected_catalog_location(): void
    {
        $url = '/cabinet/waybills/profile/edit?tab=base';
        $crawler = $this->client->request('GET', $url.'&change=1');
        self::assertResponseIsSuccessful();
        $input = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'base' => [
                'id' => '', 'country' => 'Россия', 'city' => 'Екаетринбург', 'cityType' => 'city', 'street' => 'Ирбитская', 'house' => '8',
                'enterprise' => '', 'latitude' => '56.8', 'longitude' => '60.6',
            ],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects($url);
        $locationId = $this->connection->fetchOne('SELECT base_location_id FROM pg_temp.waybills_driver_profile');
        self::assertTrue(Uuid::isValid($locationId));
        self::assertSame('Екаетринбург', $this->connection->fetchOne('SELECT city FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        $crawler = $this->client->request('GET', $url);
        self::assertSelectorTextContains('#driver-route', 'Екаетринбург');
        $proof = (string) $crawler->filter('#driver-route .wb-route-row')->attr('data-route-proof');
        self::assertNotSame('', $proof);

        $this->client->request('POST', '/cabinet/waybill/locations/'.$locationId, [
            '_token' => $this->csrfToken('waybill_location_edit'),
            'locationProof' => $proof,
            'location' => ['country' => 'Россия', 'city' => 'Екатеринбург', 'cityType' => 'selo', 'street' => 'Ирбитская', 'house' => '8', 'enterprise' => '', 'latitude' => '56.8', 'longitude' => '60.6'],
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame($locationId, $this->connection->fetchOne('SELECT base_location_id FROM pg_temp.waybills_driver_profile'));
        self::assertSame('Екатеринбург', $this->connection->fetchOne('SELECT city FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        self::assertSame('selo', $this->connection->fetchOne('SELECT city_type FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        self::assertSame(56.8, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        self::assertSame(60.6, (float) $this->connection->fetchOne('SELECT longitude FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        $this->client->request('GET', $url);
        self::assertSelectorTextContains('#driver-route', 'Екатеринбург');
    }

    public function test_driver_destination_keeps_ordinary_editable_fields_without_javascript(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $locationId = (string) $this->connection->fetchOne('SELECT location_id FROM pg_temp.waybills_driver_destination');
        $crawler = $this->client->request('GET', '/cabinet/waybill/locations/'.$locationId.'/edit');
        self::assertResponseIsSuccessful();
        $this->assertOrdinaryLocationFields($crawler, 'location', nested: true);

        $form = $crawler->filter('#location-page-form')->form();
        $form['location[city]'] = 'Мытищи';
        $form['location[cityType]'] = 'city';
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertSame('Мытищи', $this->connection->fetchOne('SELECT city FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        self::assertSame('city', $this->connection->fetchOne('SELECT city_type FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        self::assertSame(15, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_driver_destination WHERE location_id = ?', [$locationId]));
    }

    public function test_fill_uses_location_identity_after_address_correction(): void
    {
        $locationId = Uuid::v7();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->setBase($vehicle->driver(), $this->address('Екаетринбург', id: $locationId));
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Клиент'), 15));
        $em->flush();
        $this->connection->update('pg_temp.waybills_vehicle', ['current_location_id' => (string) $locationId], ['id' => $this->vehicleId]);
        $this->connection->update('pg_temp.waybills_location', ['city' => 'Екатеринбург'], ['id' => (string) $locationId]);
        $em->clear();
        self::assertSame('Екатеринбург', $em->find(Vehicle::class, $this->vehicleId)->currentLocation()->city?->name);
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(2, $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]'));
        self::assertSame((string) $locationId, $this->postedTrips($crawler)[1]['locationId']);
    }

    public function test_location_edit_endpoint_saves_the_point_without_a_sheet_receipt(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        $locationId = (string) $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log");
        $token = (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value');
        $proof = (string) $crawler->filter('[data-role="location-edit"][data-location-id="'.$locationId.'"]')->first()->attr('data-location-proof');
        self::assertNotSame('', $token);
        self::assertCount(0, $crawler->filter('[name="locationsReceipt"]'));
        self::assertNotSame('', $proof);

        $this->client->request('POST', '/cabinet/waybill/locations/'.$locationId, [
            '_token' => $token,
            'locationProof' => $proof,
            'returnUrl' => $showUrl.'/edit',
            'waybillId' => basename($showUrl),
            'location' => ['country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Новая улица', 'house' => '9', 'enterprise' => ''],
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $data = $payload['data'];
        self::assertSame('Новая улица', $data['street']);
        self::assertSame('9', $data['house']);
        self::assertSame('Новая улица', $this->connection->fetchOne('SELECT street FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="trips[0][street]"][value="Новая улица"]');
        self::assertSelectorTextContains('[data-role="destination"]', 'Новая улица');
    }

    public function test_structured_location_edit_can_be_retried_after_validation_error(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $id = (string) $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log");
        $payload = [
            '_token' => (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value'),
            'locationProof' => (string) $crawler->filter('[data-role="location-edit"][data-location-id="'.$id.'"]')->first()->attr('data-location-proof'),
            'location' => [
                'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'streetType' => 'avenue',
                'street' => 'Примерный', 'house' => str_repeat('1', 26), 'enterprise' => 'Склад', 'latitude' => '0', 'longitude' => '0',
            ],
        ];
        $url = '/cabinet/waybill/locations/'.$id;
        $this->client->request('POST', $url, $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Старая улица', $this->connection->fetchOne('SELECT street FROM pg_temp.waybills_location WHERE id = ?', [$id]));

        $payload['location']['house'] = '2, корп. 1';
        $this->client->request('POST', $url, $payload);
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        self::assertSame($id, $location['id']);
        self::assertSame('avenue', $location['streetType']);
        self::assertSame('2, корп. 1', $location['house']);
        self::assertEquals(0.0, $location['latitude']);
        self::assertEquals(0.0, $location['longitude']);
        self::assertNotSame($payload['locationProof'], $location['approvalProof']);

        $items = $this->locationSuggestions('Примерный')['items'];
        self::assertCount(1, $items);
        self::assertSame($id, $items[0]['id']);
        self::assertSame('avenue', $items[0]['streetType']);
        self::assertSame('Склад', $items[0]['enterprise']);
        self::assertEquals(0.0, $items[0]['latitude']);
        self::assertEquals(0.0, $items[0]['longitude']);
    }

    public function test_location_edit_review_merges_intent_and_rechecks_both_proofs(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $token = (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value');
        $this->quickLocation(['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1', 'enterprise' => 'Склад', 'latitude' => '55', 'longitude' => '37']);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $original = $response['data'] ?? $response;
        $id = $original['id'];
        $payload = [
            '_token' => $token, 'locationProof' => $original['approvalProof'],
            'originalLocation' => json_encode($original, JSON_THROW_ON_ERROR),
            'location' => ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1', 'enterprise' => 'Моё', 'latitude' => '55', 'longitude' => '37'],
        ];
        $url = '/cabinet/waybill/locations/'.$id;
        $headers = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET latitude = 0, longitude = 0 WHERE id = ?', [$id]);
        $this->client->request('POST', $url, $payload, server: $headers);
        self::assertResponseStatusCodeSame(422);
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $review = $result['data'] ?? $result;
        self::assertEquals(0, $review['proposed']['latitude']);
        self::assertEquals(0, $review['proposed']['longitude']);
        self::assertSame('Моё', $review['proposed']['enterprise']);
        $payload['reviewProof'] = $review['current']['approvalProof'];
        $payload['reviewResultProof'] = $review['reviewResultProof'];
        $tampered = $payload;
        $tampered['location']['enterprise'] = 'Подмена';
        $this->client->request('POST', $url, $tampered, server: $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Склад', $this->connection->fetchOne('SELECT enterprise FROM pg_temp.waybills_location WHERE id = ?', [$id]));
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET latitude = 1, longitude = 2 WHERE id = ?', [$id]);
        $this->client->request('POST', $url, $payload, server: $headers);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $review = $response['data'] ?? $response;
        self::assertEquals(1, $review['proposed']['latitude']);
        self::assertEquals(2, $review['proposed']['longitude']);
        $payload['reviewProof'] = $review['current']['approvalProof'];
        $payload['reviewResultProof'] = $review['reviewResultProof'];
        $this->client->request('POST', $url, $payload, server: $headers);
        self::assertResponseIsSuccessful();
        self::assertEquals(1, $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [$id]));
        self::assertSame('Моё', $this->connection->fetchOne('SELECT enterprise FROM pg_temp.waybills_location WHERE id = ?', [$id]));
    }

    public function test_location_edit_endpoint_requires_a_signed_snapshot(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $locationId = (string) $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log");
        $token = (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value');
        $street = $this->connection->fetchOne('SELECT street FROM pg_temp.waybills_location WHERE id = ?', [$locationId]);

        foreach ([null, 'поддельная подпись'] as $proof) {
            $payload = [
                '_token' => $token,
                'location' => ['country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Чужой адрес', 'house' => '77', 'enterprise' => ''],
            ];
            if (null !== $proof) {
                $payload['locationProof'] = $proof;
            }
            $this->client->request('POST', '/cabinet/waybill/locations/'.$locationId, $payload, server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($street, $this->connection->fetchOne('SELECT street FROM pg_temp.waybills_location WHERE id = ?', [$locationId]));
        }
    }

    public function test_a_location_edited_in_the_open_sheet_can_be_approved_without_an_extra_confirmation(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $locationId = (string) $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log");
        $this->client->request('POST', '/cabinet/waybill/locations/'.$locationId, [
            '_token' => (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value'),
            'locationProof' => (string) $crawler->filter('[data-role="location-edit"][data-location-id="'.$locationId.'"]')->first()->attr('data-location-proof'),
            'waybillId' => basename($showUrl),
            'location' => ['country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Новая улица', 'house' => '9', 'enterprise' => ''],
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'];
        $values['trips'][0] = array_replace($values['trips'][0], [
            'street' => 'Новая улица', 'house' => '9', 'seenAddress' => 'Россия|Первая|city|Новая улица|9|',
            'locationProof' => $location['approvalProof'], 'linked' => '1',
        ]);
        $values['action'] = 'approve';

        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects($showUrl);
        self::assertSame('Новая улица', $this->connection->fetchOne("SELECT location->>'street' FROM pg_temp.waybills_route_log"));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
    }

    public function test_route_point_edit_allows_atomic_approval_without_receipt(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $destination->id, 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-11', 'distance' => '10', 'locationId' => (string) $base->id, 'country' => 'Россия', 'city' => 'База', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-12', 'distance' => '10', 'locationId' => (string) $destination->id, 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        self::assertArrayNotHasKey('locationsReceipt', $values);
        $routeRow = $crawler->filter('#sec-routes .wb-route-row[data-route-id="'.(string) $destination->id.'"]');
        $payload = [
            '_token' => (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value'),
            'location' => ['country' => 'Россия', 'cityType' => 'city', 'city' => 'Клиент', 'street' => 'Новая улица', 'house' => '1', 'enterprise' => '', 'latitude' => '', 'longitude' => ''],
            'locationProof' => (string) $routeRow->attr('data-route-proof'),
            'waybillId' => basename($showUrl),
        ];
        $this->client->request('POST', '/cabinet/waybill/locations/'.(string) $destination->id, $payload, server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $response['result']);
        $data = $response['data'];
        self::assertSame('Новая улица', $data['street']);
        self::assertNotEmpty($data['approvalProof']);
        self::assertSame('Новая улица', $this->connection->fetchOne('SELECT street FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));

        foreach ($values['trips'] as $index => $trip) {
            if ((string) ($trip['locationId'] ?? '') !== (string) $destination->id) {
                continue;
            }
            $values['trips'][$index] = array_replace($trip, [
                'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Новая улица', 'house' => '1', 'enterprise' => '',
                'seenAddress' => 'Россия|Клиент|city|Новая улица|1|',
                'locationProof' => $data['approvalProof'], 'linked' => '1',
            ]);
        }
        $values['action'] = 'approve';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
    }

    public function test_concurrent_location_change_does_not_block_approval_or_lose_input(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [[
            'id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $destination->id,
            'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '',
        ]];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');

        $crawler = $this->client->request('GET', $showUrl);
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['odometerEnd'] = '110';
        $values['action'] = 'approve';
        $this->connection->executeStatement("UPDATE pg_temp.waybills_location SET street = 'Конкурентная' WHERE id = ?", [(string) $destination->id]);

        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        $this->connection->executeStatement("UPDATE pg_temp.waybills_location SET street = 'После утверждения' WHERE id = ?", [(string) $destination->id]);
        self::assertSame('Конкурентная', $this->connection->fetchOne("SELECT location->>'street' FROM pg_temp.waybills_route_log"));
    }

    public function test_invalid_sheet_preserves_input_and_a_separately_saved_point(): void
    {
        [, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['trips'] = [[
            'id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $destination->id,
            'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '',
        ]];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['trips'][0]['distance'] = 'not-a-number';
        $this->client->request('POST', '/cabinet/waybill/locations/'.$destination->id, [
            '_token' => (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value'),
            'locationProof' => (string) $crawler->filter('[data-role="location-edit"][data-location-id="'.(string) $destination->id.'"]')->first()->attr('data-location-proof'),
            'location' => ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '', 'latitude' => '1', 'longitude' => '2'],
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(422);
        $retry = $crawler->filter('#waybill-form')->form()->getPhpValues();
        self::assertSame('not-a-number', $retry['trips'][0]['distance']);
        self::assertSame((string) $destination->id, $retry['trips'][0]['locationId']);
        self::assertSame(1.0, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
        self::assertSame(2.0, (float) $this->connection->fetchOne('SELECT longitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
        $retry['trips'][0]['distance'] = '10';
        $this->client->request('POST', $form->getUri(), $retry);
        self::assertResponseRedirects($showUrl);
        self::assertSame(1.0, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
    }

    public function test_legacy_client_without_coordinate_fields_does_not_clear_existing_point(): void
    {
        [, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['odometerEnd'] = '110';
        $input['trips'] = [[
            'id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $destination->id,
            'linked' => '1', 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city',
            'street' => 'Транспортная', 'house' => '1', 'enterprise' => '',
        ]];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $legacy = $form->getPhpValues();
        unset($legacy['trips'][0]['latitude'], $legacy['trips'][0]['longitude']);
        $legacy['odometerEnd'] = 'invalid';

        $crawler = $this->client->request('POST', $form->getUri(), $legacy);
        self::assertResponseStatusCodeSame(422);
        $retry = $crawler->filter('#waybill-form')->form()->getPhpValues();
        self::assertSame('invalid', $retry['odometerEnd']);
        self::assertSame((string) $destination->id, $retry['trips'][0]['locationId']);
        $retry['odometerEnd'] = '110';
        unset($retry['trips'][0]['latitude'], $retry['trips'][0]['longitude']);
        $this->client->request('POST', $form->getUri(), $retry);
        self::assertResponseRedirects($showUrl);
        self::assertSame(56.8, (float) $this->connection->fetchOne('SELECT latitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
        self::assertSame(60.6, (float) $this->connection->fetchOne('SELECT longitude FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));

        $snapshot = json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log WHERE location->>\'id\' = ?', [(string) $destination->id]), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals(56.8, $snapshot['latitude']);
        self::assertEquals(60.6, $snapshot['longitude']);
    }

    public function test_large_route_can_be_saved_and_reopened_without_a_trip_limit(): void
    {
        $ids = [];
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->find(Vehicle::class, $this->vehicleId)->driver();
        for ($index = 0; $index < 120; ++$index) {
            $id = Uuid::v7();
            $ids[] = (string) $id;
            $em->persist(new CatalogLocation($id, $profile, $this->address('Точка '.$index), new \DateTimeImmutable()));
        }
        $em->flush();
        $em->clear();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '220';
        $input['trips'] = [];
        for ($index = 0; $index < 120; ++$index) {
            $input['trips'][] = [
                'id' => '', 'date' => '2026-01-10', 'distance' => '1',
                'locationId' => $ids[$index], 'linked' => '1', 'seenAddress' => '',
                'country' => 'Россия', 'city' => 'Точка '.$index,
                'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '',
            ];
        }

        $started = hrtime(true);
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $saveSeconds = (hrtime(true) - $started) / 1_000_000_000;
        self::assertSame(120, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(120, (int) $this->connection->fetchOne("SELECT COUNT(DISTINCT location->>'id') FROM pg_temp.waybills_route_log"));
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $started = hrtime(true);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $readSeconds = (hrtime(true) - $started) / 1_000_000_000;
        fwrite(STDERR, sprintf("\n120 уникальных точек: сохранение %.3f с, повторное чтение %.3f с\n", $saveSeconds, $readSeconds));
        self::assertResponseIsSuccessful();
        self::assertCount(120, $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]'));
        $rows = $this->postedTrips($crawler);
        self::assertSame($ids[0], $rows[0]['locationId']);
        self::assertSame($ids[119], $rows[119]['locationId']);
    }

    public function test_fill_uses_current_point_for_duplicate_references_without_writing_catalog(): void
    {
        [$base, $destination] = $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $input['trips'] = [];
        foreach ([$destination, $base, $destination] as $location) {
            $input['trips'][] = [
                'id' => '', 'date' => '2026-01-10', 'distance' => '10', 'locationId' => (string) $location->id,
                'linked' => '1', 'seenAddress' => '', 'country' => $location->country,
                'city' => $location->city->name, 'cityType' => $location->city->type->value,
                'street' => $location->street, 'house' => $location->house, 'enterprise' => $location->enterprise ?? '',
            ];
        }
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $this->client->request('POST', '/cabinet/waybill/locations/'.$destination->id, [
            '_token' => (string) $crawler->filter('#locationEditModal input[name="_token"]')->attr('value'),
            'locationProof' => (string) $crawler->filter('[data-role="location-edit"][data-location-id="'.(string) $destination->id.'"]')->first()->attr('data-location-proof'),
            'location' => ['country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Обновлённая', 'house' => '1', 'enterprise' => '', 'latitude' => '0', 'longitude' => '0'],
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $before = $this->connection->fetchAssociative('SELECT street, latitude, longitude, updated_at FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]);
        $values['action'] = 'fill_route';

        $crawler = $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsSuccessful();
        $rows = $this->postedTrips($crawler);
        self::assertCount(3, $rows);
        foreach ([0, 2] as $index) {
            self::assertSame((string) $destination->id, $rows[$index]['locationId']);
            self::assertSame('Обновлённая', $rows[$index]['street']);
            self::assertEquals(0.0, $rows[$index]['latitude']);
            self::assertEquals(0.0, $rows[$index]['longitude']);
        }
        self::assertSame($before, $this->connection->fetchAssociative('SELECT street, latitude, longitude, updated_at FROM pg_temp.waybills_location WHERE id = ?', [(string) $destination->id]));
    }

    public function test_approval_accepts_a_point_selected_after_the_form_was_opened(): void
    {
        [$showUrl, $formUrl, $values, $locationId] = $this->approvalWithNewSelectedLocation();
        $this->client->request('POST', $formUrl, $values);

        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame($locationId, $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log"));
    }

    public function test_approval_endpoint_checks_token_and_version_and_accepts_changed_point(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $values = $crawler->filter('#waybill-form')->form()->getPhpValues();
        $container = static::getContainer();
        $requestStack = $container->get(RequestStack::class);
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        $session = $container->get('session.factory')->createSession();
        if (null !== $cookie) {
            $session->setId($cookie->getValue());
        }
        $session->start();
        $request = Request::create('/');
        $request->setSession($session);
        $requestStack->push($request);
        try {
            $token = $container->get('security.csrf.token_manager')->getToken('waybill_approve_'.basename($showUrl))->getValue();
        } finally {
            $session->save();
            $requestStack->pop();
        }

        foreach ([
            [['_token' => 'invalid', 'version' => $values['version']], 'Сессия устарела, попробуйте ещё раз.'],
            [['_token' => $token], 'Версия путевого листа не указана. Обновите страницу.'],
            [['_token' => $token, 'version' => '999'], 'Путевой лист изменился. Обновите данные и повторите операцию.'],
        ] as [$posted, $message]) {
            $this->client->request('POST', $showUrl.'/approve', $posted);
            self::assertResponseRedirects($showUrl);
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
            $this->client->followRedirect();
            self::assertStringContainsString($message, (string) $this->client->getResponse()->getContent());
        }

        $locationId = (string) $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log");
        $this->connection->executeStatement("UPDATE pg_temp.waybills_location SET street = 'Обновлённая' WHERE id = ?", [$locationId]);
        $this->client->request('POST', $showUrl.'/approve', ['_token' => $token, 'version' => $values['version']]);
        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        $this->connection->executeStatement("UPDATE pg_temp.waybills_location SET street = 'После утверждения' WHERE id = ?", [$locationId]);
        self::assertSame('Обновлённая', $this->connection->fetchOne("SELECT location->>'street' FROM pg_temp.waybills_route_log"));
    }

    public function test_approval_uses_the_current_version_of_a_newly_selected_point(): void
    {
        [$showUrl, $formUrl, $values, $locationId] = $this->approvalWithNewSelectedLocation();
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET street = ? WHERE id = ?', ['Изменённая улица', $locationId]);

        $this->client->request('POST', $formUrl, $values);
        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame('Изменённая улица', $this->connection->fetchOne("SELECT location->>'street' FROM pg_temp.waybills_route_log"));
    }

    public function test_approval_does_not_require_proof_for_a_selected_point(): void
    {
        [$showUrl, $formUrl, $values, $locationId] = $this->approvalWithNewSelectedLocation();
        $values['trips'][0]['locationProof'] = '';
        $this->client->request('POST', $formUrl, $values);
        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame($locationId, $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log"));
    }

    public function test_approval_accepts_a_manually_entered_new_location(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['trips'][0] = array_replace($values['trips'][0], [
            'locationId' => '', 'locationProof' => '', 'linked' => '0', 'seenAddress' => '',
            'country' => 'Россия', 'city' => 'Введённый клиент', 'cityType' => 'city', 'street' => 'Ручная улица', 'house' => '7', 'enterprise' => '',
        ]);
        $values['action'] = 'approve';

        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects($showUrl);
        self::assertSame('Ручная улица', $this->connection->fetchOne("SELECT location->>'street' FROM pg_temp.waybills_route_log"));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
    }

    public function test_invalid_approval_preserves_input_without_creating_a_location(): void
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['odometerEnd'] = 'invalid';
        $values['trips'][0] = array_replace($values['trips'][0], [
            'locationId' => '', 'locationProof' => '', 'linked' => '0', 'seenAddress' => '',
            'country' => 'Россия', 'city' => 'Новая точка для отката', 'cityType' => 'city', 'street' => 'Ручная улица', 'house' => '7', 'enterprise' => '',
        ]);
        $values['action'] = 'approve';

        $crawler = $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseStatusCodeSame(422);
        $retry = $crawler->filter('#waybill-form')->form()->getPhpValues();
        self::assertSame('invalid', $retry['odometerEnd']);
        self::assertSame('Новая точка для отката', $retry['trips'][0]['city']);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_location WHERE city = 'Новая точка для отката'"));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame('Первая', $this->connection->fetchOne("SELECT location->'city'->>'name' FROM pg_temp.waybills_route_log"));
    }

    /** @return array{string, string, array<string, mixed>, string} */
    private function approvalWithNewSelectedLocation(): array
    {
        $showUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $this->quickLocation([
            'country' => 'Россия', 'city' => 'Новый клиент', 'cityType' => 'city', 'street' => 'Новая улица', 'house' => '5',
        ]);
        self::assertResponseStatusCodeSame(201);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        self::assertNotEmpty($location['approvalProof']);
        $values['trips'][0] = array_replace($values['trips'][0], [
            'locationId' => $location['id'], 'locationProof' => $location['approvalProof'], 'linked' => '1', 'seenAddress' => '',
            'country' => 'Россия', 'city' => 'Новый клиент', 'cityType' => 'city', 'street' => 'Новая улица', 'house' => '5', 'enterprise' => '',
            'latitude' => '', 'longitude' => '',
            'coordinateOriginal' => json_encode(['id' => $location['id'], 'country' => 'Россия', 'city' => ['name' => 'Новый клиент', 'type' => 'city'], 'street' => 'Новая улица', 'house' => '5', 'enterprise' => null, 'latitude' => null, 'longitude' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $values['action'] = 'approve';

        return [$showUrl, $form->getUri(), $values, $location['id']];
    }

    private function draftWithSingleTrip(): string
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Старая улица', 'house' => '1', 'enterprise' => '']];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        return (string) $showUrl;
    }

    public function test_location_catalog_quick_create_and_suggest(): void
    {
        $payload = [
            'country' => 'Россия', 'city' => 'Березовский', 'cityType' => 'city', 'street' => 'Транспортников', 'house' => '46',
            'enterprise' => 'ООО ЗМК Наста', 'latitude' => 56.8, 'longitude' => 60.6,
        ];
        $this->quickLocation($payload);

        self::assertSame(201, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $created = $response['data'] ?? $response;
        self::assertTrue(Uuid::isValid($created['id']));
        self::assertTrue($created['canEdit']);
        self::assertSame('Березовский', $created['city']);
        self::assertSame('city', $created['cityType']);
        self::assertSame('ООО ЗМК Наста', $created['enterprise']);
        self::assertSame(56.8, $created['latitude']);
        self::assertSame(60.6, $created['longitude']);
        self::assertSame('Россия, г. Березовский, Транспортников, 46, ООО ЗМК Наста', $created['title']);
        $stored = $this->connection->fetchAssociative('SELECT l.profile_id, p.owner_id, l.created_at, l.updated_at FROM pg_temp.waybills_location l JOIN pg_temp.waybills_driver_profile p ON p.id = l.profile_id WHERE l.id = ?', [$created['id']]);
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        self::assertSame($user->getUlid(), $stored['owner_id']);
        self::assertNotEmpty($stored['profile_id']);
        self::assertNotNull($stored['created_at']);
        self::assertNotNull($stored['updated_at']);

        $this->client->request('GET', '/cabinet/waybill/locations/suggest?q=Берез');
        self::assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $items = ($response['data'] ?? $response)['items'];
        self::assertCount(1, $items);
        self::assertSame($created['id'], $items[0]['id']);
        self::assertSame($created['title'], $items[0]['title']);
        self::assertTrue($items[0]['canEdit']);
        self::assertNotEmpty($items[0]['approvalProof']);
        self::assertSame($created['approvalProof'], $items[0]['approvalProof']);

        foreach ([['city' => 'Без типа'], ['country' => 'Россия', 'city' => 'Тип не указан', 'cityType' => '']] as $withoutTypePayload) {
            $withoutTypePayload += ['street' => 'Транспортная', 'house' => '1'];
            $this->quickLocation($withoutTypePayload);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location WHERE city = ?', [$withoutTypePayload['city']]));
        }
        $invalidType = ['country' => 'Россия', 'city' => 'Некорректная точка', 'cityType' => 'unknown'];
        $this->quickLocation($invalidType);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location WHERE city = ?', [$invalidType['city']]));

        $other = new User(new Email('location-other@example.com'));
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        $this->connection->executeStatement("INSERT INTO pg_temp.user_user (ulid, email, password, roles, is_active) VALUES (?, ?, 'test', '[\"ROLE_USER\"]', true)", [$other->getUlid(), 'location-other@example.com']);
        $this->client->loginUser($other);
        $this->client->request('GET', '/cabinet/waybill/locations/suggest?q=Берез');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->quickLocation(['id' => $created['id'], ...$payload]);
        self::assertResponseStatusCodeSame(403);
    }

    public function test_quick_create_structured_location_can_be_retried_after_validation_error(): void
    {
        $payload = [
            'country' => 'Россия', 'city' => 'Тестоград', 'cityType' => 'city', 'streetType' => 'street',
            'street' => 'Примерная', 'house' => '', 'enterprise' => 'Склад', 'latitude' => '0', 'longitude' => '0',
        ];
        $this->quickLocation($payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location WHERE city = ?', [$payload['city']]));

        $payload['house'] = '2, корп. 1';
        $this->quickLocation($payload);
        self::assertResponseStatusCodeSame(201);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $location = $response['data'] ?? $response;
        self::assertTrue(Uuid::isValid($location['id']));
        self::assertSame('street', $location['streetType']);
        self::assertSame('2, корп. 1', $location['house']);
        self::assertEquals(0.0, $location['latitude']);
        self::assertEquals(0.0, $location['longitude']);
        self::assertNotEmpty($location['approvalProof']);

        $items = $this->locationSuggestions('Тестоград')['items'];
        self::assertCount(1, $items);
        self::assertSame($location['id'], $items[0]['id']);
        self::assertSame('street', $items[0]['streetType']);
        self::assertSame('Склад', $items[0]['enterprise']);
        self::assertEquals(0.0, $items[0]['latitude']);
        self::assertEquals(0.0, $items[0]['longitude']);
    }

    public function test_quick_location_requires_json_and_csrf_token(): void
    {
        $validToken = $this->csrfToken('waybill_location_quick');
        $requests = [null, 'поддельный токен'];
        foreach ($requests as $index => $token) {
            $city = 'Без токена '.$index;
            $payload = ['country' => 'Россия', 'city' => $city];
            if (null !== $token) {
                $payload['_token'] = $token;
            }
            $this->client->request('POST', '/cabinet/waybill/locations/quick', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            self::assertResponseStatusCodeSame(403);
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location WHERE city = ?', [$city]));
        }
        $textPayload = ['_token' => $validToken, 'country' => 'Россия', 'city' => 'Текстовый запрос'];
        $this->client->request('POST', '/cabinet/waybill/locations/quick', [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($textPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertResponseStatusCodeSame(415);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_location WHERE city = 'Текстовый запрос'"));
    }

    public function test_location_suggest_searches_all_fields_and_loads_five_items_per_page(): void
    {
        for ($house = 1; $house <= 11; ++$house) {
            $payload = [
                'country' => 'Россия', 'city' => 'Екатеринбург', 'cityType' => 'city', 'street' => 'Ирбитская', 'house' => (string) $house,
                'enterprise' => 'ООО Наста', 'latitude' => 56.8, 'longitude' => 60.6,
            ];
            $this->quickLocation($payload);
            self::assertSame(201, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        }

        $firstPage = $this->locationSuggestions('еКаТеР');
        self::assertCount(5, $firstPage['items']);
        self::assertSame(1, $firstPage['page']);
        self::assertTrue($firstPage['hasMore']);

        $secondPage = $this->locationSuggestions('еКаТеР', 2);
        self::assertCount(5, $secondPage['items']);
        self::assertSame(2, $secondPage['page']);
        self::assertTrue($secondPage['hasMore']);
        $thirdPage = $this->locationSuggestions('еКаТеР', 3);
        self::assertCount(1, $thirdPage['items']);
        self::assertSame(3, $thirdPage['page']);
        self::assertFalse($thirdPage['hasMore']);
        $ids = array_merge(array_column($firstPage['items'], 'id'), array_column($secondPage['items'], 'id'), array_column($thirdPage['items'], 'id'));
        self::assertCount(11, array_unique($ids));

        foreach (['рОсСи', 'иРбИтСк', 'НаСтА', 'city', '56.8', '60.6'] as $query) {
            $result = $this->locationSuggestions($query);
            self::assertCount(5, $result['items'], $query);
            self::assertTrue($result['hasMore'], $query);
        }

        $house = $this->locationSuggestions('11');
        self::assertCount(1, $house['items']);
        self::assertSame('11', $house['items'][0]['house']);
        self::assertFalse($house['hasMore']);
    }

    public function test_structured_trip_survives_validation_error_and_retry_without_javascript(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['odometerEnd'] = '115';
        $input['trips'] = [[
            'date' => '2026-01-10', 'distance' => '15', 'country' => 'Россия', 'city' => 'Тестоград',
            'cityType' => 'city', 'streetType' => 'street', 'street' => 'Примерная', 'house' => '',
            'enterprise' => 'Склад', 'latitude' => '0', 'longitude' => '0',
        ]];
        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $trip = $this->postedTrips($crawler)[0];
        self::assertSame('street', $trip['streetType']);
        self::assertSame('Склад', $trip['enterprise']);
        self::assertSame('0', $trip['latitude']);
        self::assertSame('0', $trip['longitude']);

        $form = $crawler->filter('#waybill-form')->form();
        $form['trips[0][house]'] = '2, корп. 1';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $trip = $this->postedTrips($this->client->request('GET', $showUrl.'/edit'))[0];
        self::assertSame('street', $trip['streetType']);
        self::assertSame('2, корп. 1', $trip['house']);
        self::assertSame('Склад', $trip['enterprise']);
        self::assertSame('0', $trip['latitude']);
        self::assertSame('0', $trip['longitude']);
    }

    public function test_trip_with_date_and_distance_but_no_location_is_rejected_without_writes_and_can_be_corrected_without_javascript(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '115';
        $tripId = (string) Uuid::v7();
        $input['trips'] = [[
            'id' => '', 'date' => '2026-01-10', 'distance' => '15', 'locationId' => '',
            'country' => '', 'city' => '', 'cityType' => '', 'street' => '', 'house' => '', 'enterprise' => '',
        ]];
        $tables = ['waybills_waybill', 'waybills_route_log', 'waybills_location', 'waybills_fuel_operation', 'waybills_vehicle', 'waybills_driver_profile'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.'.$table.' ORDER BY id');
        }

        foreach ([$tripId, ''] as $id) {
            $input['trips'][0]['id'] = $id;
            $crawler = $this->client->request('POST', $url, $input);

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.form-alert', 'Укажите страну точки маршрута.');
            self::assertSelectorExists('input[name="trips[0][id]"][value="'.$id.'"]');
            self::assertSelectorExists('input[name="trips[0][date]"][value="2026-01-10"]');
            self::assertSelectorExists('input[name="trips[0][distance]"][value="15"]');
            $this->assertSearchableTripLocationFields($crawler, '0');
            foreach ($tables as $table) {
                self::assertSame($before[$table], $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.'.$table.' ORDER BY id'), $table);
            }
        }

        $partialLocationId = (string) Uuid::v7();
        $input['trips'][0]['id'] = '';
        $input['trips'][0]['locationId'] = $partialLocationId;
        $input['trips'][0]['cityType'] = 'city';
        $input['trips'][0]['enterprise'] = 'Черновик предприятия';
        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Точка маршрута не найдена.');
        self::assertSelectorExists('input[name="trips[0][locationId]"][value="'.$partialLocationId.'"]');
        self::assertSelectorExists('select[name="trips[0][cityType]"] option[value="city"][selected]');
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Черновик предприятия"]');
        $this->assertSearchableTripLocationFields($crawler, '0');
        foreach ($tables as $table) {
            self::assertSame($before[$table], $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.'.$table.' ORDER BY id'), $table);
        }

        $form = $crawler->filter('#waybill-form')->form();
        $form['trips[0][locationId]'] = '';
        $form['trips[0][country]'] = 'Россия';
        $form['trips[0][city]'] = 'Екатеринбург';
        $form['trips[0][cityType]'] = 'city';
        $form['trips[0][street]'] = 'Лесная';
        $form['trips[0][house]'] = '8';
        $form['trips[0][enterprise]'] = 'Склад';
        $this->client->submit($form);

        self::assertResponseRedirects();
        $saved = $this->connection->fetchAssociative('SELECT id, location FROM pg_temp.waybills_route_log');
        self::assertNotFalse($saved);
        self::assertTrue(Uuid::isValid($saved['id']));
        $location = json_decode($saved['location'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Россия', $location['country']);
        self::assertSame(['name' => 'Екатеринбург', 'type' => 'city'], $location['city']);
        self::assertSame('Лесная', $location['street']);
        self::assertSame('8', $location['house']);
        self::assertSame('Склад', $location['enterprise']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_country_only_location_cannot_be_created(): void
    {
        $this->quickLocation(['country' => 'Россия']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_location'));
    }

    public function test_clearing_the_location_on_an_existing_trip_is_rejected_without_writes(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '15', 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $trips = $this->postedTrips($crawler);
        foreach (['locationId', 'country', 'city', 'cityType', 'street', 'house', 'enterprise'] as $field) {
            $trips[0][$field] = '';
        }
        $edit = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31', 'odometerEnd' => '115', 'fuelRemaining' => '30',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => $trips, 'refuelings' => [], 'absences' => [],
        ];
        $tables = ['waybills_waybill', 'waybills_route_log', 'waybills_location', 'waybills_fuel_operation', 'waybills_vehicle', 'waybills_driver_profile'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.'.$table.' ORDER BY id');
        }

        $crawler = $this->client->request('POST', $showUrl.'/edit', $edit);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Укажите страну точки маршрута.');
        self::assertSame($trips, $this->postedTrips($crawler));
        $this->assertSearchableTripLocationFields($crawler, '0');
        foreach ($tables as $table) {
            self::assertSame($before[$table], $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.'.$table.' ORDER BY id'), $table);
        }
    }

    public function test_existing_country_only_trip_without_catalog_id_remains_valid_on_edit(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31 23:59:59')));
        $address = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($address, 15), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $this->connection->transactional(fn () => (new WaybillRepository($em, $this->connection))->add($waybill));
        $historicalAddress = Location::fromArray(['country' => 'Россия', 'city' => null, 'street' => '', 'house' => '']);
        $this->connection->update('pg_temp.waybills_route_log', ['location' => json_encode($historicalAddress, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], ['id' => (string) $trip->id]);
        $em->clear();
        $showUrl = '/cabinet/waybill/sheets/'.$waybill->getId();

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        $this->assertSearchableTripLocationFields($crawler, '0');
        $row = $this->postedTrips($crawler)[0];
        self::assertSame((string) $trip->id, $row['id']);
        self::assertSame('', $row['locationId']);
        self::assertSame('Россия', $row['country']);
        self::assertSame('', $row['city']);
        $form = $crawler->filter('#waybill-form')->form();
        $form['fuelRemaining'] = '30';
        $this->client->submit($form);

        self::assertResponseRedirects($showUrl);
        $saved = json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log WHERE id = ?', [(string) $trip->id]), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($saved['id']);
        self::assertSame('Россия', $saved['country']);
        self::assertNull($saved['city']);
        self::assertSame('', $saved['street']);
        self::assertSame('', $saved['house']);
        self::assertNull($saved['enterprise']);
    }

    public function test_user_creates_and_edits_draft_without_a_planner(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), substr(strip_tags($this->client->getResponse()->getContent()), 0, 500));
        $this->client->request('POST', $url, $this->creationInput($crawler));
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $editUrl = $showUrl.'/edit';
        $crawler = $this->client->request('GET', $editUrl);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $this->assertCompactWaybillForm($crawler);
        self::assertSelectorExists('input[name="version"]');
        self::assertSelectorNotExists('input[name="initialOdometer"]');
        self::assertSelectorNotExists('input[name="initialFuel"]');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $input = [
            '_token' => $token, 'version' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'odometerEnd' => '', 'fuelRemaining' => '30', 'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'refuelings' => [['id' => '', 'date' => '2026-01-10T12:00', 'fuelType' => 'АИ-95', 'quantity' => '12.5']],
            'trips' => [['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '5', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Склад']],
        ];
        $this->client->request('POST', $editUrl, $input);
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $this->client->followRedirect();
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
        self::assertSelectorTextContains('body', '12.5');
        self::assertSame('30.00000000000000000001', $this->connection->fetchOne('SELECT fuel_start::text FROM pg_temp.waybills_waybill'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log WHERE draft_waybill_id IS NOT NULL'));
        self::assertSame('30.0', $this->connection->fetchOne("SELECT fuel->>'remaining' FROM pg_temp.waybills_waybill"));

        $input['refuelings'][0]['quantity'] = '88';
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'изменился');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="88"]');
        self::assertEquals('12.5', $this->connection->fetchOne('SELECT amount::text FROM pg_temp.waybills_fuel_operation'));

        $crawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#trip-rows details:not([open]) summary [data-role="trip-date"]');
        self::assertSelectorNotExists('#trip-rows .bi-circle-fill, #trip-rows [data-role="route-line"]');
        self::assertSelectorTextContains('#trip-rows details summary [data-role="destination"]', 'Москва');
        self::assertCount(2, $crawler->filter('#trip-rows details summary .wb-trip-points .wb-trip-point'));
        self::assertSelectorTextNotContains('#trip-rows details summary', 'Откуда:');
        self::assertSelectorTextNotContains('#trip-rows details summary', 'Куда:');
        self::assertSelectorExists('#trip-rows details > summary.wb-trip-summary > span.wb-trip-date[data-role="trip-date"]');
        self::assertSelectorExists('#trip-rows details summary > span.wb-trip-points > span.wb-trip-point > span.from[data-role="departure"]');
        self::assertSelectorExists('#trip-rows details summary > span.wb-trip-points > span.wb-trip-point--to > b[data-role="destination"]');
        self::assertCount(2, $crawler->filter('#trip-rows details summary .wb-trip-points [data-role="departure"], #trip-rows details summary .wb-trip-points [data-role="destination"]'));
        self::assertSelectorExists('#trip-rows details summary > span.wb-trip-dist[data-role="trip-distance"]');
        self::assertCount(1, $crawler->filter('#trip-rows details.wb-trip > summary.wb-trip-summary'));
        self::assertSelectorExists('#trip-rows details input[name="trips[0][distance]"]');
        self::assertSelectorExists('#trip-rows details + div.dropdown.wb-trip-menu > button[data-bs-toggle="dropdown"][aria-label="Действия с поездкой"] i.bi-three-dots-vertical');
        self::assertSelectorExists('#trip-rows div.dropdown > ul.dropdown-menu.dropdown-menu-end');
        self::assertSelectorNotExists('#trip-rows summary button');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] details:not([open]) input[name="trips[__i__][city]"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] select[name="trips[__i__][cityType]"] option[value="city"][selected]');
        self::assertSelectorExists('select[name="trips[0][cityType]"] option[value="city"][selected]');
        self::assertSelectorExists('#trip-rows [data-role="trip-insertion"][hidden] button.dropdown-item[data-action="click->waybill-form#insert"]');
        self::assertSelectorTextContains('#trip-rows [data-role="trip-insertion"] button', 'Добавить поездку ниже');
        self::assertSelectorExists('#trip-rows details .wb-trip-footer button.btn.btn-sm.btn-outline-danger[data-bs-toggle="modal"][data-bs-target="#deleteModal"][data-bs-title="поездку"][data-waybill-delete-trip]');
        self::assertSelectorExists('#trip-rows details .wb-trip-from [data-role="departure"].wb-meta-v');
        self::assertSelectorExists('#trip-rows details .bi-arrow-down');
        self::assertSelectorExists('#trip-rows [data-location-fields-card-value="true"] [data-location-fields-target="searchInput"][data-controller="typeahead"]');
        self::assertSelectorExists('#trip-rows input[name="trips[0][city]"][value="Москва"]');
        self::assertSelectorNotExists('#trip-rows [data-action="click->location-fields#toggleManual"]');
        self::assertSelectorExists('#trip-rows [data-location-fields-card-value="true"] button[data-action="click->location-fields#clear"]');
        self::assertSelectorNotExists('#trip-rows [data-location-fields-card-value="true"] button[data-action="click->location-fields#create"]');
        $this->assertSearchableTripLocationFields($crawler, '0');
        self::assertSelectorExists('#locationCreateModal.modal.fade .modal-dialog .modal-content [data-location-create-modal-target="searchPanel"] input[data-controller="typeahead"]');
        self::assertSelectorExists('#locationCreateModal [data-location-create-modal-target="createButton"][data-action="click->location-create-modal#showCreate"]');
        self::assertSelectorExists('#locationCreateModal [data-location-create-modal-target="submitButton"][data-action="click->location-create-modal#submit"]');
        self::assertSelectorExists('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]');
        self::assertSelectorExists('.wb-autopick button[name="action"][value="fill_route"].wb-primary i.bi-magic');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['trips'][0]['id'] = $crawler->filter('input[name="trips[0][id]"]')->attr('value');
        $input['refuelings'][0]['id'] = $crawler->filter('input[name="refuelings[0][id]"]')->attr('value');
        $input['trips'][0]['distance'] = 'not-a-number';
        $input['trips'][0]['cityType'] = 'selo';
        $input['refuelings'][0]['quantity'] = '77';
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'целое расстояние');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="77"]');
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
        self::assertSelectorExists('select[name="trips[0][cityType]"] option[value="selo"][selected]');
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_route_log'));

        $input['trips'][0]['distance'] = '6';
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseRedirects();
        self::assertSame($input['trips'][0]['id'], $this->connection->fetchOne('SELECT id FROM pg_temp.waybills_route_log'));
        self::assertSame(6, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_route_log'));
        self::assertSame('selo', $this->connection->fetchOne("SELECT location->'city'->>'type' FROM pg_temp.waybills_route_log"));
        self::assertEquals('77', $this->connection->fetchOne('SELECT amount::text FROM pg_temp.waybills_fuel_operation'));

        unset($input['tripsSubmitted']);
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Список поездок не был передан');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));

        $input['tripsSubmitted'] = '1';
        $input['_token'] = 'invalid';
        $input['refuelings'][0]['quantity'] = '99';
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="99"]');
        self::assertEquals('77', $this->connection->fetchOne('SELECT amount::text FROM pg_temp.waybills_fuel_operation'));
    }

    public function test_create_and_empty_edit_forms_use_the_actual_predecessor_location(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2025-12-31'), new Destination($this->address('Фактическая'), 5), RouteLogOrigin::Manual);
        $em->persist($previous);
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';

        $crawler = $this->client->request('GET', $url);
        $location = json_decode($crawler->filter('#waybill-form')->attr('data-waybill-form-initial-location-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Фактическая', $location['city']);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '100';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $location = json_decode($crawler->filter('#waybill-form')->attr('data-waybill-form-initial-location-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Фактическая', $location['city']);
    }

    public function test_another_administrator_cannot_create_a_draft_for_the_current_driver(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2025-12-31'), new Destination($this->address('Скрытая'), 5), RouteLogOrigin::Manual);
        $em->persist($previous);
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $other = new User(new Email('other-waybill-web@example.com'));
        (new \ReflectionProperty($other, 'roles'))->setValue($other, ['ROLE_ADMIN']);
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        $this->connection->executeStatement("INSERT INTO pg_temp.user_user (ulid, email, password, roles, is_active) VALUES (?, ?, 'test', '[\"ROLE_ADMIN\"]', true)", [$other->getUlid(), 'other-waybill-web@example.com']);
        $this->client->loginUser($other);
        $this->client->request('GET', $url);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        self::assertStringNotContainsString('Скрытая', (string) $this->client->getResponse()->getContent());
        $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile'));
    }

    public function test_create_form_keeps_all_data_and_saves_trips_atomically(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->addDestination($vehicle->driver(), $this->address('Направление'), 15);
        $em->flush();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->assertCompactWaybillForm($crawler);
        self::assertSelectorExists('#odometer-control input[name="odometerEnd"][value=""]');
        self::assertSelectorNotExists('input[name="initialOdometer"]');
        self::assertSelectorNotExists('input[name="initialFuel"]');
        self::assertSelectorNotExists('input[name="version"]');
        self::assertSelectorNotExists('#sec-refuel input[name="refueled"]');
        $input = $this->creationInput($crawler);
        $emptyTarget = $input;
        $this->client->request('POST', $url.'/route-preview', $emptyTarget);
        self::assertResponseStatusCodeSame(422);
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Для автоматического заполнения укажите конечный одометр.', $preview['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-10', 'fuelType' => 'АИ-95', 'quantity' => '12.5']];
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '15', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Склад'],
        ];
        $input['trips'][] = ['id' => '', 'date' => '2026-01-11T12:00', 'distance' => '200', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'];

        $missing = $input;
        unset($missing['tripsSubmitted']);
        $this->client->request('POST', $url, $missing);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Список поездок не был передан');
        self::assertSelectorExists('input[name="from"][value="2026-01-01"]');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="12.5"]');
        self::assertSelectorExists('input[name="trips[1][distance]"][value="200"]');

        $token = $input['_token'];
        $input['_token'] = 'invalid';
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="12.5"]');
        self::assertSelectorExists('input[name="trips[1][distance]"][value="200"]');
        $input['_token'] = $token;
        foreach (['314', '316', '0'] as $incorrect) {
            $input['odometerEnd'] = $incorrect;
            $this->client->request('POST', $url, $input);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('input[name="odometerEnd"][value="'.$incorrect.'"]');
            self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
            self::assertSelectorExists('input[name="trips[1][distance]"][value="200"]');
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile'));
        }
        $input['odometerEnd'] = '';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Склад"]');
        self::assertSame(315, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame('30.00000000000000000001', $this->connection->fetchOne('SELECT fuel_start::text FROM pg_temp.waybills_waybill'));
        self::assertSame('30.0', $this->connection->fetchOne("SELECT fuel->>'remaining' FROM pg_temp.waybills_waybill"));
    }

    public function test_final_fuel_remaining_is_required_on_create_and_edit_but_zero_is_accepted(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '';

        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Укажите остаток топлива на конец периода.');
        self::assertSelectorExists('input[name="from"][value="2026-01-01"]');
        self::assertSelectorExists('input[name="fuelRemaining"][value=""]');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['fuelRemaining'] = '0';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        self::assertSame('0.0', $this->connection->fetchOne("SELECT fuel->>'remaining' FROM pg_temp.waybills_waybill"));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $edit = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31', 'odometerEnd' => '100', 'fuelRemaining' => '',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [], 'refuelings' => [], 'absences' => [],
        ];
        $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Укажите остаток топлива на конец периода.');
        self::assertSelectorExists('input[name="fuelRemaining"][value=""]');
        self::assertSame('0.0', $this->connection->fetchOne("SELECT fuel->>'remaining' FROM pg_temp.waybills_waybill"));

        $edit['fuelRemaining'] = '0';
        $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseRedirects($showUrl);
        self::assertSame('0.0', $this->connection->fetchOne("SELECT fuel->>'remaining' FROM pg_temp.waybills_waybill"));
    }

    public function test_period_dates_use_compact_fields_on_create_and_edit(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $assertPeriod = static function (Crawler $crawler): void {
            self::assertSelectorTextContains('#sec-period label[for="from"]', 'Начало');
            self::assertSelectorTextContains('#sec-period label[for="to"]', 'Окончание');
            self::assertCount(2, $crawler->filter('#sec-period input[type="date"]'));
            self::assertCount(0, $crawler->filter('#sec-period .input-group'));
            self::assertSelectorExists('#sec-period input#from[name="from"]');
            self::assertSelectorExists('#sec-period input#to[name="to"]');
            self::assertCount(1, $crawler->filter('#sec-period input[name="from"]'));
            self::assertCount(1, $crawler->filter('#sec-period input[name="to"]'));
            self::assertSelectorExists('#sec-period[data-controller~="date-range"] [data-date-range-target="fallback"]:not([hidden])');
            self::assertSelectorExists('#sec-period [data-date-range-target="enhanced"][hidden] input#period-range:not([name])[readonly][aria-haspopup="dialog"]');
            self::assertSelectorTextContains('#sec-period label[for="period-range"]', 'Даты путевого листа');
            self::assertSelectorExists('#sec-period #period-range-calendar[hidden][role="dialog"] [data-date-range-target="calendar"]');
        };
        $assertPeriod($crawler);

        $this->client->request('POST', $url, $this->creationInput($crawler));
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $assertPeriod($crawler);
    }

    public function test_dynamic_rows_use_shared_action_buttons(): void
    {
        $this->client->request('GET', '/cabinet/waybill/sheets/new');

        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] input[name="trips[__i__][country]"][value=""]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] input[name="trips[__i__][city]"][data-action="input->waybill-form#refreshTripLocations"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] [data-role="trip-insertion"][hidden] button[data-action="click->waybill-form#insert"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] .wb-trip-footer button.btn.btn-sm.btn-outline-danger[data-bs-toggle="modal"][data-bs-target="#deleteModal"][data-bs-title="поездку"][data-waybill-delete-trip]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] [data-location-fields-card-value="true"] input[data-controller="typeahead"][data-location-fields-target="searchInput"]');
        self::assertSelectorNotExists('template[data-waybill-form-target="tripTemplate"] [data-action="click->location-fields#toggleManual"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] [data-location-fields-card-value="true"] [data-location-fields-target="clearButton"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] [data-controller="date-picker"] input[name="trips[__i__][date]"][data-date-picker-target="input"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] #trip-date-display-__i__[data-date-picker-target="display"][aria-controls="trip-date-calendar-__i__"]');
        self::assertSelectorExists('template[data-waybill-form-target="refuelingTemplate"] [data-controller="date-picker"] input[type="date"][name="refuelings[__i__][date]"][data-date-picker-target="input"]');
        self::assertSelectorNotExists('template[data-waybill-form-target="refuelingTemplate"] input[type="time"]');
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] .wb-absence-range[data-controller="date-range"] #absence-range-__i__[data-date-range-target="display"][aria-controls="absence-range-calendar-__i__"]');
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] #absence-range-calendar-__i__[data-date-range-target="popup"] [data-date-range-target="calendar"]');
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] input[type="date"][name="absences[__i__][from]"][data-date-range-target="from"]');
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] input[type="date"][name="absences[__i__][to]"][data-date-range-target="to"]');
        self::assertSelectorNotExists('template[data-waybill-form-target="absenceTemplate"] [data-controller="date-picker"]');
        $crawler = $this->client->getCrawler();
        $this->assertSearchableTripLocationFields($crawler, '__i__', template: true);
        self::assertCount(1, $crawler->filter('#sec-trips button.wb-add[data-action="click->waybill-form#add"][data-waybill-form-kind-param="trip"]'));
        self::assertSelectorNotExists('#sec-trips > .wb-sec-head button.wb-add[data-waybill-form-kind-param="trip"]');
        self::assertSelectorExists('#trip-journal > button.wb-add.mt-2[data-action="click->waybill-form#add"][data-waybill-form-kind-param="trip"]');
        foreach (['refueling' => 'заправку', 'absence' => 'период'] as $kind => $label) {
            self::assertSelectorExists(sprintf('template[data-waybill-form-target="%sTemplate"] button.btn.btn-sm.btn-link.text-danger[data-action="click->waybill-form#remove"][title="Удалить %s"][aria-label="Удалить %s"] i.bi.bi-trash', $kind, $label, $label));
        }
        foreach (['trip', 'refueling', 'absence'] as $kind) {
            self::assertSelectorExists(sprintf('button.wb-add[data-action="click->waybill-form#add"][data-waybill-form-kind-param="%s"] i.bi.bi-plus-lg', $kind));
        }
    }

    public function test_several_refuelings_are_saved_edited_and_summed(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        self::assertSelectorNotExists('select[name="fuelType"]');
        self::assertSelectorExists('template[data-waybill-form-target="refuelingTemplate"] select[name="refuelings[__i__][fuelType]"] option[value="АИ-95"][selected]');
        self::assertSelectorExists('button[type="button"][data-waybill-form-kind-param="refueling"]');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['refuelings'] = [
            ['id' => '', 'date' => '2026-01-10', 'fuelType' => 'АИ-95', 'quantity' => '0.1'],
            ['id' => '', 'date' => '2026-01-11', 'fuelType' => 'АИ-92', 'quantity' => '0.20000000000000000001'],
        ];
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '1', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
            ['id' => '', 'date' => '2026-01-11T12:00', 'distance' => '1', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
        ];
        $input['odometerEnd'] = '';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="0.1"]');
        self::assertSelectorExists('input[name="refuelings[1][quantity]"][value="0.20000000000000000001"]');
        self::assertSelectorExists('select[name="refuelings[0][fuelType]"] option[value="АИ-95"][selected]');
        self::assertSelectorExists('select[name="refuelings[1][fuelType]"] option[value="АИ-92"][selected]');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_fuel_operation'));

        $editUrl = $showUrl.'/edit';
        $crawler = $this->client->request('GET', $editUrl);
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        foreach ([0, 1] as $index) {
            $input['refuelings'][$index]['id'] = $crawler->filter('input[name="refuelings['.$index.'][id]"]')->attr('value');
        }
        unset($input['initialOdometer'], $input['initialFuel']);
        $missing = $input;
        unset($missing['refuelingsSubmitted']);
        $this->client->request('POST', $editUrl, $missing);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Список заправок не был передан');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_fuel_operation'));
        $input['refuelings'][1]['quantity'] = '0.3';
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="0.1"]');
        self::assertSelectorExists('input[name="refuelings[1][quantity]"][value="0.3"]');
        self::assertSame($input['refuelings'][1]['id'], $this->connection->fetchOne('SELECT id FROM pg_temp.waybills_fuel_operation WHERE position = 1'));
    }

    public function test_removed_refueling_type_preserves_the_form_and_can_be_corrected(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-10', 'fuelType' => 'АИ-92', 'quantity' => '12.5']];
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $editUrl = $this->client->getResponse()->headers->get('Location').'/edit';

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $vehicle->changeFuelTypes(FuelType::Ai95, FuelType::Ai95);
        $em->flush();
        $em->clear();

        $crawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="refuelings[0][fuelType]"] option[value="АИ-92"][selected]');
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['refuelings'][0]['id'] = $crawler->filter('input[name="refuelings[0][id]"]')->attr('value');
        $input['trips'][0]['id'] = $crawler->filter('input[name="trips[0][id]"]')->attr('value');
        unset($input['initialOdometer'], $input['initialFuel']);
        $input['refuelings'][0]['quantity'] = '88';

        $crawler = $this->client->request('POST', $editUrl, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Марка топлива «АИ-92» удалена из карточки автомобиля. Добавьте её обратно или исправьте заправку.');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="88"]');
        self::assertSelectorExists('select[name="refuelings[0][fuelType]"] option[value="АИ-92"][selected]');
        self::assertSame('12.5', $this->connection->fetchOne('SELECT amount::text FROM pg_temp.waybills_fuel_operation'));
        self::assertSame('АИ-92', $this->connection->fetchOne('SELECT fuel_type FROM pg_temp.waybills_fuel_operation'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT version FROM pg_temp.waybills_waybill'));

        $input['refuelings'][0]['fuelType'] = 'АИ-95';
        $this->client->request('POST', $editUrl, $input);

        self::assertResponseRedirects();
        self::assertSame('88', $this->connection->fetchOne('SELECT amount::text FROM pg_temp.waybills_fuel_operation'));
        self::assertSame('АИ-95', $this->connection->fetchOne('SELECT fuel_type FROM pg_temp.waybills_fuel_operation'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT version FROM pg_temp.waybills_waybill'));
    }

    public function test_create_uses_current_initial_readings_and_preserves_input_on_validation_error(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '115';
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-10T12:00', 'fuelType' => 'АИ-95', 'quantity' => '2']];
        $input['trips'] = [['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '15', 'country' => 'Россия', 'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET current_odometer = 110, fuel_remaining = 31, consumption_rate = \'12\'::jsonb WHERE id = ?', [$this->vehicleId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.form-alert');
        self::assertSelectorExists('input[name="odometerEnd"][value="115"]');
        self::assertSelectorExists('input[name="refuelings[0][quantity]"][value="2"]');
        self::assertSelectorExists('input[name="trips[0][city]"][value="Клиент"]');
        self::assertSelectorNotExists('button[name="action"][value="refresh_readings"]');
        self::assertSame('12', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertSame('110', $crawler->filter('#waybill-form')->attr('data-waybill-form-norm-start-value'));
        self::assertSame('31', $crawler->filter('#waybill-form')->attr('data-waybill-form-initial-fuel-value'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $input['odometerEnd'] = '';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        self::assertSame(125, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
        self::assertSame('31', $this->connection->fetchOne('SELECT fuel_start::text FROM pg_temp.waybills_waybill'));
    }

    public function test_creation_rechecks_current_driver_after_the_form_was_opened(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['number'] = '0007';
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-10T12:00', 'fuelType' => 'АИ-95', 'quantity' => '3']];
        $this->connection->executeStatement('UPDATE pg_temp.waybills_vehicle SET driver_id = NULL WHERE id = ?', [$this->vehicleId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(404);
        $values = $crawler->filter('main pre')->each(static fn (Crawler $node): string => $node->text(null, false));
        self::assertContains('0007', $values);
        self::assertContains('3', $values);
        self::assertCount(0, $crawler->filter('#waybill-form'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile'));
    }

    public function test_odometer_is_validated_and_can_be_calculated_without_javascript(): void
    {
        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        $this->client->request('POST', $createUrl, $this->creationInput($crawler));
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $editUrl = $showUrl.'/edit';
        $crawler = $this->client->request('GET', $editUrl);
        self::assertSelectorExists('input[name="odometerEnd"][value="100"]');
        $input = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'fuelRemaining' => '30', 'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [
                ['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '15', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Клиент'],
                ['id' => '', 'date' => '2026-01-11T12:00', 'distance' => '200', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ],
        ];

        foreach (['314', '316', '0'] as $incorrect) {
            $input['odometerEnd'] = $incorrect;
            $this->client->request('POST', $editUrl, $input);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('input[name="odometerEnd"][value="'.$incorrect.'"]');
            self::assertSelectorExists('input[name="trips[0][enterprise]"][value="Клиент"]');
            self::assertSelectorExists('input[name="trips[1][distance]"][value="200"]');
            self::assertSame(100, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        }

        $input['odometerEnd'] = '';
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseRedirects();
        self::assertSame(315, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));

        $crawler = $this->client->request('GET', $editUrl);
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        $input['trips'][0]['id'] = $crawler->filter('input[name="trips[0][id]"]')->attr('value');
        $input['trips'][1]['id'] = $crawler->filter('input[name="trips[1][id]"]')->attr('value');
        unset($input['trips'][1]);
        $this->client->request('POST', $editUrl, $input);
        self::assertResponseRedirects();
        self::assertSame(115, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
    }

    public function test_trips_can_be_removed_and_inserted_in_the_middle(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '10', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
            ['id' => '', 'date' => '2026-01-11T12:00', 'distance' => '20', 'country' => 'Россия', 'city' => 'Удаляемая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
            ['id' => '', 'date' => '2026-01-12T12:00', 'distance' => '30', 'country' => 'Россия', 'city' => 'Последняя', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#trip-rows [data-role="departure"]', 'Россия, г. База');
        self::assertSelectorTextContains('#trip-rows [data-role="destination"]', 'Россия, г. Первая');

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        foreach ([0, 1, 2] as $index) {
            $input['trips'][$index]['id'] = $crawler->filter('input[name="trips['.$index.'][id]"]')->attr('value');
        }
        unset($input['initialOdometer'], $input['initialFuel'], $input['trips'][1]);
        $input['trips'] = array_values($input['trips']);
        $this->client->request('POST', $showUrl.'/edit', $input);

        self::assertResponseRedirects();
        $trips = $this->connection->fetchAllAssociative('SELECT id, previous_id, location FROM pg_temp.waybills_route_log ORDER BY occurred_at');
        self::assertCount(2, $trips);
        self::assertNull($trips[0]['previous_id']);
        self::assertSame($trips[0]['id'], $trips[1]['previous_id']);
        self::assertSame('Первая', json_decode($trips[0]['location'], true)['city']['name']);
        self::assertSame('Последняя', json_decode($trips[1]['location'], true)['city']['name']);
        self::assertSame(140, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $input['_token'] = $crawler->filter('input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('input[name="version"]')->attr('value');
        foreach ([0, 1] as $index) {
            $input['trips'][$index]['id'] = $crawler->filter('input[name="trips['.$index.'][id]"]')->attr('value');
        }
        $inserted = ['id' => '', 'date' => '2026-01-11T12:00', 'distance' => '20', 'country' => 'Россия', 'city' => 'Вставленная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => ''];
        $input['trips'] = [$input['trips'][0], $inserted, $input['trips'][1]];
        $this->client->request('POST', $showUrl.'/edit', $input);

        self::assertResponseRedirects();
        $trips = $this->connection->fetchAllAssociative('SELECT id, previous_id, location FROM pg_temp.waybills_route_log ORDER BY occurred_at');
        self::assertCount(3, $trips);
        self::assertNull($trips[0]['previous_id']);
        self::assertSame($trips[0]['id'], $trips[1]['previous_id']);
        self::assertSame($trips[1]['id'], $trips[2]['previous_id']);
        self::assertSame('Вставленная', json_decode($trips[1]['location'], true)['city']['name']);
        self::assertSame('Последняя', json_decode($trips[2]['location'], true)['city']['name']);
        self::assertSame(160, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
    }

    public function test_approval_saves_entered_changes_and_locks_in_single_request(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '']];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');

        self::assertSame('База', (string) $this->connection->fetchOne('SELECT l.city FROM pg_temp.waybills_vehicle v JOIN pg_temp.waybills_location l ON l.id = v.current_location_id WHERE v.id = ?', [$this->vehicleId]));

        $crawler = $this->client->request('GET', $showUrl);
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['trips'][0]['distance'] = '9';
        $values['trips'][0]['city'] = 'Изменённая';
        $values['odometerEnd'] = '109';
        $values['action'] = 'approve';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects($showUrl);
        $crawler = $this->client->followRedirect();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame(109, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
        self::assertSame('Изменённая', json_decode((string) $this->connection->fetchOne('SELECT location FROM pg_temp.waybills_route_log'), true)['city']['name']);
        self::assertSame('Изменённая', (string) $this->connection->fetchOne('SELECT l.city FROM pg_temp.waybills_vehicle v JOIN pg_temp.waybills_location l ON l.id = v.current_location_id WHERE v.id = ?', [$this->vehicleId]));
        self::assertSelectorExists('#waybill-form fieldset.wb-form-fields[disabled]');

        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        $initialLocation = json_decode((string) $crawler->filter('#waybill-form')->attr('data-waybill-form-initial-location-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Изменённая', $initialLocation['city']);
    }

    public function test_failed_approval_keeps_entered_changes_out_of_database(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '']];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $sequence = $this->waybillSequence();

        $crawler = $this->client->request('GET', $showUrl);
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['trips'][0]['city'] = 'Изменённая';
        $values['trips'][0]['date'] = '2025-12-01';
        $values['action'] = 'approve';
        $before = $this->connection->fetchAssociative('SELECT * FROM pg_temp.waybills_waybill');
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM pg_temp.waybills_waybill'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame($sequence, $this->waybillSequence());
        self::assertSame('База', (string) $this->connection->fetchOne('SELECT l.city FROM pg_temp.waybills_vehicle v JOIN pg_temp.waybills_location l ON l.id = v.current_location_id WHERE v.id = ?', [$this->vehicleId]));
        self::assertSelectorExists('input[name="trips[0][city]"][value="Изменённая"]');
        self::assertSelectorExists('input[name="version"][value="'.(int) $before['version'].'"]');

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['trips'][0]['date'] = '2026-01-10';
        $values['odometerEnd'] = '105';
        $values['action'] = 'approve';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects($showUrl);
        self::assertSame('Изменённая', (string) $this->connection->fetchOne('SELECT l.city FROM pg_temp.waybills_vehicle v JOIN pg_temp.waybills_location l ON l.id = v.current_location_id WHERE v.id = ?', [$this->vehicleId]));
        self::assertSame(105, (int) $this->connection->fetchOne('SELECT odometer_end FROM pg_temp.waybills_waybill'));
    }

    public function test_approved_waybill_departure_uses_its_saved_route_chain(): void
    {
        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        self::assertSame('', (string) $crawler->filter('#waybill-form')->attr('action'));
        $first = $this->creationInput($crawler);
        $first['odometerEnd'] = '';
        $first['trips'] = [['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '5', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '']];
        $this->client->request('POST', $createUrl, $first);
        self::assertResponseRedirects();
        $firstUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($firstUrl);

        $crawler = $this->client->request('GET', $firstUrl);
        self::assertSame($firstUrl.'/edit', $crawler->filter('#waybill-form')->attr('action'));
        $first['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $first['version'] = $crawler->filter('#waybill-form input[name="version"]')->attr('value');
        $first['trips'][0]['id'] = $crawler->filter('input[name="trips[0][id]"]')->attr('value');
        unset($first['initialOdometer'], $first['initialFuel']);
        $this->client->request('POST', $crawler->filter('#waybill-form')->attr('action'), $first);
        self::assertResponseRedirects($firstUrl);

        $crawler = $this->client->request('GET', $firstUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($firstUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Россия, г. База');
        self::assertSelectorTextNotContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Первая');

        $crawler = $this->client->request('GET', $createUrl);
        $second = $this->creationInput($crawler);
        $second['from'] = '2026-02-01';
        $second['to'] = '2026-02-28';
        $second['odometerEnd'] = '';
        $second['trips'] = [['id' => '', 'date' => '2026-02-10T12:00', 'distance' => '7', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '']];
        $this->client->request('POST', $createUrl, $second);
        self::assertResponseRedirects();
        $secondUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($secondUrl);

        $this->client->request('GET', $firstUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Россия, г. База');
        $crawler = $this->client->request('GET', $secondUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Россия, г. Первая');
        $this->submitApproval($crawler);
        self::assertResponseRedirects($secondUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Россия, г. Первая');

        $this->client->request('GET', $firstUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Россия, г. База');
    }

    public function test_autopick_without_previous_trip_uses_the_actual_first_departure(): void
    {
        [$base] = $this->prepareCatalogRoute();
        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['trips'] = [['id' => '', 'date' => '2026-01-20', 'distance' => '5', 'country' => 'Россия', 'city' => 'Ручная', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '']];
        $this->client->request('POST', $createUrl, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET street = ? WHERE id = ?', ['Актуальный выезд', (string) $base->id]);

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Актуальный выезд');
        $values = $crawler->filter('#waybill-form')->form()->getPhpValues();
        $values['action'] = 'fill_route';
        $values['odometerEnd'] = '125';
        $crawler = $this->client->request('POST', $showUrl.'/edit', $values);

        self::assertResponseIsSuccessful();
        $trips = $this->postedTrips($crawler);
        self::assertCount(3, $trips);
        $returnToBase = array_values(array_filter($trips, static fn (array $trip): bool => 'automatic' === $trip['origin'] && 'База' === $trip['city']));
        self::assertCount(1, $returnToBase);
        self::assertSame('Актуальный выезд', $returnToBase[0]['street']);

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $values = $crawler->filter('#waybill-form')->form()->getPhpValues();
        unset($values['action']);
        $this->client->request('POST', $showUrl.'/edit', $values);
        self::assertResponseRedirects($showUrl);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertStringNotContainsString('Актуальный выезд', '');
        self::assertSelectorTextContains('#trip-rows', 'Актуальный выезд');
    }

    public function test_xlsx_and_reopened_form_preserve_legacy_and_structured_addresses(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $input = $this->creationInput($this->client->request('GET', $url));
        $input['trips'] = [
            ['date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Староград', 'cityType' => 'city', 'street' => 'ул. Старая', 'house' => '1'],
            ['date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Новоград', 'cityType' => 'city', 'streetType' => 'street', 'street' => 'Новая', 'house' => '2, корп. 1', 'latitude' => '0', 'longitude' => '0'],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = (string) $this->client->getResponse()->headers->get('Location');

        $trips = $this->postedTrips($this->client->request('GET', $showUrl.'/edit'));
        self::assertCount(2, $trips);
        self::assertSame('', $trips[0]['streetType']);
        self::assertSame('ул. Старая', $trips[0]['street']);
        self::assertSame('street', $trips[1]['streetType']);
        self::assertSame('2, корп. 1', $trips[1]['house']);
        self::assertSame('0', $trips[1]['latitude']);
        self::assertSame('0', $trips[1]['longitude']);

        $text = $this->downloadXlsxText($showUrl);
        self::assertStringContainsString('Россия, г. Староград, ул. Старая, 1', $text);
        self::assertStringNotContainsString('ул. ул. Старая', $text);
        self::assertStringContainsString('Россия, г. Новоград, ул. Новая, д. 2, корп. 1', $text);
    }

    public function test_xlsx_uses_actual_initial_departure_in_draft_and_freezes_it_on_approval(): void
    {
        [$base] = $this->prepareCatalogRoute();
        $showUrl = $this->draftWithSingleTrip();
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET street = ? WHERE id = ?', ['Актуальный выезд', (string) $base->id]);

        $crawler = $this->client->request('GET', $showUrl);
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Актуальный выезд');
        self::assertStringContainsString('Актуальный выезд', $this->downloadXlsxText($showUrl));

        $crawler = $this->client->request('GET', $showUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($showUrl);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET street = ? WHERE id = ?', ['Изменённый выезд', (string) $base->id]);
        $text = $this->downloadXlsxText($showUrl);
        self::assertStringContainsString('Актуальный выезд', $text);
        self::assertStringNotContainsString('Изменённый выезд', $text);
    }

    public function test_xlsx_uses_actual_previous_destination_without_changing_approved_history(): void
    {
        $firstUrl = $this->draftWithSingleTrip();
        $crawler = $this->client->request('GET', $firstUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($firstUrl);
        $locationId = (string) $this->connection->fetchOne("SELECT location->>'id' FROM pg_temp.waybills_route_log WHERE draft_waybill_id IS NULL");
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET street = ? WHERE id = ?', ['Новый адрес клиента', $locationId]);

        $createUrl = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $createUrl);
        $input = $this->creationInput($crawler);
        $input['from'] = '2026-02-01';
        $input['to'] = '2026-02-28';
        $input['odometerEnd'] = '';
        $input['trips'] = [['id' => '', 'date' => '2026-02-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Следующая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']];
        $this->client->request('POST', $createUrl, $input);
        self::assertResponseRedirects();
        $secondUrl = (string) $this->client->getResponse()->headers->get('Location');

        $this->client->request('GET', $secondUrl);
        self::assertSelectorTextContains('#trip-rows .wb-trip-from [data-role="departure"]', 'Новый адрес клиента');
        self::assertStringContainsString('Новый адрес клиента', $this->downloadXlsxText($secondUrl));
        self::assertStringNotContainsString('Новый адрес клиента', $this->downloadXlsxText($firstUrl));
        $crawler = $this->client->request('GET', $secondUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($secondUrl);
        $this->connection->executeStatement('UPDATE pg_temp.waybills_location SET street = ? WHERE id = ?', ['Адрес после утверждения', $locationId]);
        $text = $this->downloadXlsxText($secondUrl);
        self::assertStringContainsString('Новый адрес клиента', $text);
        self::assertStringNotContainsString('Адрес после утверждения', $text);
        self::assertStringContainsString('Старая улица', $this->downloadXlsxText($firstUrl));
    }

    public function test_xlsx_uses_calendar_dates_and_preserves_vehicle_type_snapshots(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $vehicle->changeType(VehicleType::Passenger);
        $vehicle->changeFuelTypes(FuelType::Diesel, FuelType::Diesel, FuelType::Ai95);
        $em->flush();

        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '';
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-23', 'fuelType' => 'ДТ', 'quantity' => '5']];
        $input['trips'] = [
            ['id' => '', 'date' => '2026-01-23T23:30', 'distance' => '5', 'country' => 'Россия', 'city' => 'Первая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
            ['id' => '', 'date' => '2026-01-24T01:15', 'distance' => '5', 'country' => 'Россия', 'city' => 'Вторая', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1'],
        ];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $firstUrl = $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->request('GET', $firstUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($firstUrl);

        $firstText = $this->downloadXlsxText($firstUrl);
        self::assertStringContainsString('Легковой', $firstText);
        self::assertStringContainsString('ДТ', $firstText);
        self::assertStringContainsString('23.01.2026', $firstText);
        self::assertStringContainsString('24.01.2026', $firstText);
        self::assertStringNotContainsString('23:30', $firstText);
        self::assertStringNotContainsString('01:15', $firstText);
        self::assertStringNotContainsString('{{', $firstText);

        $em->clear();
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $vehicle->changeType(VehicleType::Truck);
        $em->flush();
        self::assertSame('Грузовой', $this->connection->fetchOne('SELECT vehicle_type FROM pg_temp.waybills_vehicle WHERE id = ?', [$this->vehicleId]));
        $snapshotText = $this->downloadXlsxText($firstUrl);
        self::assertStringContainsString('Легковой', $snapshotText);
        self::assertStringNotContainsString('Грузовой', $snapshotText);

        $this->connection->executeStatement('UPDATE pg_temp.waybills_waybill SET approved_vehicle_type = NULL WHERE locked = TRUE', []);
        $em->clear();
        $legacyText = $this->downloadXlsxText($firstUrl);
        self::assertStringNotContainsString('Легковой', $legacyText);
        self::assertStringNotContainsString('Грузовой', $legacyText);
        self::assertStringContainsString('ДТ', $legacyText);

        $crawler = $this->client->request('GET', $url);
        $second = $this->creationInput($crawler);
        $second['from'] = '2026-02-01';
        $second['to'] = '2026-02-28';
        $this->client->request('POST', $url, $second);
        self::assertResponseRedirects();
        $secondUrl = $this->client->getResponse()->headers->get('Location');
        $crawler = $this->client->request('GET', $secondUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($secondUrl);

        $secondText = $this->downloadXlsxText($secondUrl);
        self::assertStringContainsString('Грузовой', $secondText);
        self::assertStringNotContainsString('Легковой', $secondText);
        self::assertStringNotContainsString('{{', $secondText);
        self::assertStringNotContainsString('Легковой', $this->downloadXlsxText($firstUrl));
        self::assertStringNotContainsString('Грузовой', $this->downloadXlsxText($firstUrl));
    }

    public function test_download_and_approval_work_in_browser_flow(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '20';
        $input['odometerEnd'] = '';
        $input['trips'] = [['id' => '', 'date' => '2026-01-10T12:00', 'distance' => '5', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => 'Склад']];
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-10', 'fuelType' => 'АИ-95', 'quantity' => '12.5']];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        $this->client->request('GET', $showUrl.'/download');
        self::assertResponseIsSuccessful();
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $text = $this->xlsxText((string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Иванов Иван Иванович', $text);
        self::assertStringContainsString('Иванов И. И.', $text);
        self::assertStringContainsString('A123BC77', $text);
        self::assertStringContainsString('Склад', $text);
        self::assertStringContainsString('12.5', $text);
        self::assertStringContainsString('22.50000000000000000001', $text);
        self::assertStringNotContainsString('{{', $text);

        $crawler = $this->client->request('GET', $showUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($showUrl);
        $crawler = $this->client->followRedirect();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame(105, (int) $this->connection->fetchOne('SELECT current_odometer FROM pg_temp.waybills_vehicle'));
        self::assertSame('20', $this->connection->fetchOne('SELECT fuel_remaining::text FROM pg_temp.waybills_vehicle'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_fuel_operation WHERE type = 'reconciliation'"));
        self::assertSelectorTextContains('.wb-heading .wb-tag', 'Утверждён');
        self::assertSelectorExists('#waybill-form fieldset.wb-form-fields[disabled]');
        self::assertStringNotContainsString('destination-selection', (string) $crawler->filter('.wb-sheet-screen')->attr('data-controller'));
        self::assertSelectorNotExists('#destinationSelectionModal');
        self::assertSelectorNotExists('#trip-rows [data-role="location-replace"]');
        self::assertSelectorNotExists('#trip-rows [data-role="route-add"]');
        self::assertSelectorNotExists('#trip-rows [data-role="route-remove"]');
        self::assertCount(4, $crawler->filter('.wb-entry-tabs > button:not([disabled])'));
        self::assertCount(0, $crawler->filter('fieldset[disabled] .wb-entry-tabs'));
        self::assertSelectorNotExists('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]');
        self::assertSelectorExists('#waybill-form fieldset[disabled] #trip-rows details[data-location-fields-target="manualDetails"][open] > summary.wb-trip-manual:not([disabled])');
        self::assertCount(0, $crawler->filter('button[form="waybill-form"]'));
        self::assertCount(0, $crawler->filter('form[action$="/delete"], button[name="action"][value="approve"]'));
        self::assertCount(0, $crawler->filter('#waybill-form button[data-waybill-form-kind-param], #waybill-form button[name="action"], #waybill-form .wb-trip-menu'));
        self::assertCount(1, $crawler->filter('a[href$="/download"]'));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#waybill-form fieldset.wb-form-fields[disabled]');
        self::assertCount(0, $crawler->filter('button[form="waybill-form"]'));
        $before = $this->connection->fetchAssociative('SELECT * FROM pg_temp.waybills_waybill');
        unset($input['initialOdometer'], $input['initialFuel']);
        $input['_token'] = $crawler->filter('#waybill-form input[name="_token"]')->attr('value');
        $input['version'] = $crawler->filter('#waybill-form input[name="version"]')->attr('value');
        $this->client->request('POST', $showUrl.'/edit', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Зафиксированный путевой лист нельзя изменять или удалять');
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM pg_temp.waybills_waybill'));

        $this->client->request('GET', '/cabinet/waybill/sheets?status=done');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-sheet-card .wb-tag--done', 'Готов');
        self::assertSelectorTextContains('.wb-sheet-main small', 'A123BC77');
        $this->client->request('GET', $showUrl.'/download');
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_fuel_operation WHERE type = 'reconciliation'"));

        $other = new User(new Email('other-waybill-download@example.com'));
        (new \ReflectionProperty($other, 'roles'))->setValue($other, ['ROLE_USER']);
        (new \ReflectionProperty($other, 'isActive'))->setValue($other, true);
        $this->connection->executeStatement("INSERT INTO pg_temp.user_user (ulid, email, password, roles, is_active) VALUES (?, ?, 'test', '[\"ROLE_USER\"]', true)", [$other->getUlid(), 'other-waybill-download@example.com']);
        $this->client->loginUser($other);
        $this->client->request('GET', $showUrl.'/download');
        self::assertResponseStatusCodeSame(403);
    }

    public function test_delete_checks_csrf_before_version_and_preserves_draft_on_invalid_input(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $this->client->request('POST', $url, $this->creationInput($crawler));
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl);
        $token = $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', $showUrl.'/delete', ['_token' => 'invalid', 'version' => '0']);
        self::assertResponseRedirects($showUrl);
        $this->client->followRedirect();
        self::assertStringContainsString('Сессия устарела, попробуйте ещё раз.', $this->client->getResponse()->getContent());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $this->client->request('POST', $showUrl.'/delete', ['_token' => $token, 'version' => '0']);
        self::assertResponseRedirects($showUrl);
        $this->client->followRedirect();
        self::assertStringContainsString('Версия путевого листа не указана. Обновите страницу.', $this->client->getResponse()->getContent());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_absences_and_draft_deletion(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] input[type="date"][name="absences[__i__][from]"]');
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] input[type="date"][name="absences[__i__][to]"]');
        self::assertSelectorExists('#sec-absences button[type="button"][data-waybill-form-kind-param="absence"]');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $input['absences'] = [
            ['from' => '2026-01-22', 'to' => '2026-01-23'],
        ];
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-23T23:30', 'fuelType' => 'АИ-95', 'quantity' => '5']];
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Заправка попадает в период без поездок');
        $input['refuelings'] = [];
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl);
        self::assertSelectorExists('input[type="date"][name="absences[0][from]"][value="2026-01-22"]');
        self::assertSelectorExists('input[type="date"][name="absences[0][to]"][value="2026-01-23"]');
        $delete = [
            '_token' => $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('form[action$="/delete"] input[name="version"]')->attr('value'),
        ];

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertSelectorExists('input[type="date"][name="absences[0][from]"][value="2026-01-22"]');
        self::assertSelectorExists('input[type="date"][name="absences[0][to]"][value="2026-01-23"]');
        $save = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('input[name="version"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31', 'odometerEnd' => '100',
            'fuelRemaining' => '30',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [], 'refuelings' => [], 'absences' => $input['absences'],
        ];
        $this->client->request('POST', $showUrl.'/edit', $save);
        self::assertResponseRedirects();
        $this->client->request('POST', $showUrl.'/delete', $delete);
        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

        $crawler = $this->client->request('GET', $showUrl);
        $delete['version'] = $crawler->filter('form[action$="/delete"] input[name="version"]')->attr('value');
        $delete['_token'] = $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $showUrl.'/delete', $delete);
        self::assertResponseRedirects('/cabinet/waybill/sheets');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));

        $crawler = $this->client->request('GET', $url);
        $this->client->request('POST', $url, $this->creationInput($crawler));
        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT number FROM pg_temp.waybills_waybill'));
    }

    public function test_empty_route_and_zero_refuelings_can_be_approved(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '30';
        $input['fuelType'] = 'АИ-98';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        self::assertSame('АИ-95', $this->connection->fetchOne("SELECT fuel->>'type' FROM pg_temp.waybills_waybill"));

        $crawler = $this->client->request('GET', $showUrl);
        $this->submitApproval($crawler);

        self::assertResponseRedirects($showUrl);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT locked FROM pg_temp.waybills_waybill'));
        self::assertSame(100, (int) $this->connection->fetchOne('SELECT current_odometer FROM pg_temp.waybills_vehicle'));
        self::assertSame('30', $this->connection->fetchOne('SELECT fuel_remaining::text FROM pg_temp.waybills_vehicle'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_temp.waybills_fuel_operation WHERE type = 'reconciliation'"));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#waybill-form fieldset.wb-form-fields[disabled]');
        self::assertSelectorExists('[data-waybill-form-target="tripEmpty"]');
    }

    /** @return array{items: list<array<string, mixed>>, page: int, hasMore: bool} */
    private function locationSuggestions(string $query, int $page = 1): array
    {
        $this->client->request('GET', '/cabinet/waybill/locations/suggest?'.http_build_query(['q' => $query, 'page' => $page]));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $response['data'] ?? $response;
    }

    private function assertSearchableTripLocationFields(Crawler $crawler, string $index, bool $template = false): void
    {
        $scope = $template ? 'template[data-waybill-form-target="tripTemplate"]' : '#trip-rows';
        $row = $crawler->filter($scope.' [data-waybill-form-target~="tripRow"]');
        self::assertCount(1, $row);
        $formFields = $crawler->filter($template ? $scope : '#waybill-form');
        $card = $row->filter('[data-location-fields-card-value="true"]');
        self::assertCount(1, $card);
        $search = $card->filter('input[data-location-fields-target~="searchInput"][data-controller="typeahead"]');
        $manualDetails = $card->filter('details[data-location-fields-target~="manualDetails"][open]');
        $fieldsPanel = $manualDetails->filter('div.row.g-2.mt-2');
        self::assertCount(1, $search);
        self::assertSame('location-create-modal', $search->attr('data-typeahead-create-modal-value'));
        self::assertNotEmpty($search->attr('data-typeahead-create-url-value'));
        self::assertCount(1, $manualDetails);
        self::assertCount(1, $fieldsPanel);
        $manualSummary = $manualDetails->filter('summary.wb-trip-manual');
        self::assertSame('Указать адрес вручную', trim($manualSummary->text()));
        self::assertNull($manualSummary->attr('disabled'));
        self::assertCount(0, $card->filter('[data-action="click->location-fields#toggleManual"]'));

        foreach (['country', 'city', 'cityType', 'street', 'house', 'enterprise'] as $field) {
            $selector = sprintf('[name="trips[%s][%s]"]', $index, $field);
            $control = $row->filter($selector);
            self::assertCount(1, $control, $field);
            self::assertCount(1, $formFields->filter($selector), $field);
            self::assertCount(1, $fieldsPanel->filter($selector), $field);
            self::assertNull($control->attr('disabled'), $field);
            self::assertNull($control->attr('readonly'), $field);
            if ('cityType' === $field) {
                self::assertSame('select', $control->nodeName());
                self::assertCount(1, $control->filter('option[value="city"]'));
            } else {
                self::assertSame('input', $control->nodeName(), $field);
                self::assertSame('text', $control->attr('type') ?? 'text', $field);
            }
        }
        $idSelector = sprintf('input[type="hidden"][name="trips[%s][locationId]"]', $index);
        self::assertCount(1, $row->filter($idSelector));
        self::assertCount(1, $formFields->filter(sprintf('[name="trips[%s][locationId]"]', $index)));
    }

    private function assertOrdinaryLocationFields(Crawler $crawler, string $prefix, bool $nested): void
    {
        foreach (['country', 'city', 'cityType', 'street', 'house', 'enterprise'] as $field) {
            $name = $nested ? $prefix.'['.$field.']' : $prefix.ucfirst($field);
            $control = $crawler->filter(sprintf('[name="%s"]', $name));
            self::assertCount(1, $control, $name);
            self::assertNull($control->attr('disabled'), $name);
            self::assertNull($control->attr('readonly'), $name);
            $this->assertLocationControlVisible($control, $name);
            self::assertSame('cityType' === $field ? 'select' : 'input', $control->nodeName(), $name);
            if ('cityType' !== $field) {
                self::assertSame('text', $control->attr('type') ?? 'text', $name);
            }
        }
        self::assertCount(0, $crawler->filter('[data-location-fields-card-value="true"]'));
    }

    private function assertLocationControlVisible(Crawler $control, string $name): void
    {
        for ($element = $control->getNode(0); $element instanceof \DOMElement; $element = $element->parentNode) {
            self::assertFalse($element->hasAttribute('hidden'), $name);
            self::assertFalse($element->hasAttribute('disabled'), $name);
            self::assertStringNotContainsString(' d-none ', ' '.preg_replace('/\s+/', ' ', $element->getAttribute('class')).' ', $name);
            self::assertDoesNotMatchRegularExpression('/(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', $element->getAttribute('style'), $name);
        }
    }

    public function test_fill_route_with_include_selection_uses_only_selected_direction(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(),
            new Destination($this->address('Клиент')->withId(Uuid::v7()), 15),
            new Destination($this->address('Дальнее')->withId(Uuid::v7()), 40),
        );
        $em->flush();
        $em->clear();

        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertSelectorTextContains('[data-destination-selection-target="cardState"]', 'Все 2 направления');
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'include';
        $firstId = $crawler->filter('input[name="destinationFallback[]"]')->eq(0)->attr('value');
        $input['destinationSelection'] = json_encode([$firstId]);
        $input['waybillFormStart'] = '1';
        $input['waybillFormComplete'] = '1';

        self::assertSame('all', $crawler->filter('select[name="destinationFallbackMode"] option[selected]')->attr('value'));
        self::assertCount(0, $crawler->filter('input[name="destinationFallback[]"][checked]'));
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(2, $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]'));
        self::assertStringContainsString('Использовано: 1 направление', $preview['resultHtml']);
        self::assertCount(1, $crawler->filter('#trip-rows input[name="trips[0][city]"][value="Клиент"]'));
        self::assertCount(0, $crawler->filter('#trip-rows input[name$="[city]"][value="Дальнее"]'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_automatic_route_returns_proofs_for_the_points_shown_in_the_form(): void
    {
        $this->prepareCatalogRoute();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '120';
        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        $rows = $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]');
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            $proof = (new Crawler($row))->filter('input[name$="[locationProof]"]')->attr('value');
            self::assertNotEmpty($proof);
        }
        self::assertNotSame('', $preview['fillReceipt']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_fill_route_with_empty_selection_shows_error_and_keeps_input(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '160';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'include';
        $input['destinationSelection'] = '[]';
        $input['waybillFormStart'] = '1';
        $input['waybillFormComplete'] = '1';

        $this->client->request('POST', $url.'/route-preview', $input);

        self::assertSame(422, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->headers->get('X-Debug-Exception'));
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Выберите хотя бы одно направление', $response['message']);
        self::assertArrayNotHasKey('error', $response);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_fallback_exclusions_survive_repeated_preview(): void
    {
        [, $client] = $this->prepareCatalogRoute();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(),
            new Destination($client, 15),
            new Destination($this->address('Дальнее')->withId(Uuid::v7()), 40),
        );
        $em->flush();
        $em->clear();

        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $crawler->filter('#waybill-form')->form()->getPhpValues();
        $input['from'] = '2026-01-01';
        $input['to'] = '2026-01-31';
        $input['odometerEnd'] = '130';
        $input['fuelRemaining'] = '30';
        $input['destinationFallbackMode'] = 'exclude';
        $secondId = $crawler->filter('input[name="destinationFallback[]"]')->eq(1)->attr('value');
        $input['destinationFallback'] = [$secondId];

        foreach (range(1, 2) as $attempt) {
            $this->client->request('POST', $url.'/route-preview', $input);
            self::assertResponseIsSuccessful();
            $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
            self::assertStringContainsString('Использовано: 1 направление', $preview['resultHtml'], 'Попытка '.$attempt);
            self::assertCount(1, $crawler->filter('#trip-rows input[name="trips[0][city]"][value="Клиент"]'));
            self::assertCount(0, $crawler->filter('#trip-rows input[name$="[city]"][value="Дальнее"]'));
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));

            $input['trips'] = $this->postedTrips($crawler);
            $input['fillReceipt'] = $preview['fillReceipt'];
        }
    }

    public function test_async_destination_changes_refresh_fragments_with_selection_ids_without_saving_sheet(): void
    {
        $locations = [];
        foreach (['Первая', 'Вторая'] as $city) {
            $this->quickLocation(['country' => 'Россия', 'city' => $city, 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1']);
            self::assertResponseStatusCodeSame(201);
            $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $locations[] = (new LocationFormMapper())->fromArray($body['data'] ?? $body);
        }
        [$first, $second] = $locations;
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($first, 10), new Destination($second, 20));
        $em->flush();
        $em->clear();
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $token = $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $server = ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $choice = ['selectionMode' => 'include', 'selectionJson' => json_encode([(string) $first->id])];
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $choice + [
            '_token' => $token, 'index' => '1', 'id' => (string) $second->id, 'originalLocationId' => (string) $second->id,
            'country' => 'Россия', 'cityType' => 'city', 'city' => 'Вторая', 'street' => 'Транспортная', 'house' => '1', 'distance' => '25',
        ], server: $server);
        self::assertResponseIsSuccessful();
        $updated = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertStringContainsString('Вторая', $updated['html']);
        self::assertStringContainsString((string) $first->id, $updated['selectionHtml']);
        self::assertStringContainsString((string) $second->id, $updated['selectionHtml']);
        self::assertSame(25, (int) $this->connection->fetchOne('SELECT distance FROM pg_temp.waybills_driver_destination WHERE location_id = ?', [(string) $second->id]));

        $this->client->request('POST', '/cabinet/waybills/profile/destinations/by-location/'.$first->id, $choice + [
            '_token' => $crawler->filter('#deleteModal input[name="_token"]')->attr('value'),
        ], server: $server);
        self::assertResponseIsSuccessful();
        $deleted = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(1, $deleted['count']);
        self::assertStringContainsString('Вторая', $deleted['selectionHtml']);
        self::assertStringNotContainsString('>Первая<', $deleted['html']);

        $this->client->request('POST', '/cabinet/waybills/profile/destinations', $choice + [
            '_token' => $token, 'index' => '', 'country' => 'Россия', 'cityType' => 'city', 'city' => 'Новая', 'street' => 'Транспортная', 'house' => '1', 'distance' => '15',
        ], server: $server);
        self::assertResponseIsSuccessful();
        $added = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(2, $added['count']);
        self::assertStringContainsString('Новая', $added['selectionHtml']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_async_destination_stale_id_does_not_change_other_direction(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $oldId = Uuid::v7();
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Исходная')->withId($oldId), 10));
        $em->flush();
        $em->clear();
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $token = $crawler->filter('#routeDestinationModal input[name="_token"]')->attr('value');
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Конкурентная')->withId(Uuid::v7()), 20));
        $em->flush();
        $em->clear();
        $this->client->request('POST', '/cabinet/waybills/profile/destinations', [
            '_token' => $token, 'index' => '0', 'originalLocationId' => (string) $oldId, 'id' => (string) $oldId,
            'selectionMode' => 'include', 'selectionJson' => json_encode([(string) $oldId]),
            'country' => 'Россия', 'cityType' => 'city', 'city' => 'Не записать', 'distance' => '30',
        ], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $error = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('error', $error['result']);
        self::assertSame('Конкурентная', $this->connection->fetchOne('SELECT l.city FROM pg_temp.waybills_driver_destination d JOIN pg_temp.waybills_location l ON l.id = d.location_id'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $this->client->request('GET', '/cabinet/waybills/profile/destinations', ['selectionMode' => 'include', 'selectionJson' => json_encode([(string) $oldId])], server: ['HTTP_X_WAYBILL_ASYNC' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $refreshed = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertStringContainsString('Конкурентная', $refreshed['selectionHtml']);
        self::assertStringNotContainsString(' checked', $refreshed['selectionHtml']);
    }

    public function test_invalid_trip_date_is_not_normalized_to_another_calendar_day(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['trips'] = [['date' => '2026-02-30', 'distance' => '10', 'country' => 'Россия', 'city' => 'Клиент']];

        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Укажите корректную дату');
        self::assertSelectorTextContains('.wb-day-date', '30 февраля');
        self::assertStringNotContainsString('2 марта', (string) $crawler->filter('.wb-day-date')->text());
        self::assertSelectorExists('input[name="trips[0][date]"][value="2026-02-30"]');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_server_mileage_preview_preserves_large_integers_and_invalid_distances(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '9007199254741193';
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '9007199254740993', 'country' => 'Россия', 'city' => 'Клиент']];

        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.wb-readout-big', '9 007 199 254 740 993 км');
        self::assertSelectorTextContains('.wb-readout-big', '9 007 199 254 741 093 км');
        self::assertSelectorTextContains('.wb-readout-line', '9 007 199 254 741 193 км');
        self::assertSelectorTextContains('.wb-day-sum', '9 007 199 254 740 993 км');
        self::assertSelectorTextContains('.wb-autopick-big', '100 км');
        self::assertStringNotContainsString('%', (string) $crawler->filter('.wb-autopick')->text());

        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '160';
        $input['trips'] = [
            ['date' => '2026-01-10', 'distance' => '10', 'country' => 'Россия', 'city' => 'Первая'],
            ['date' => '2026-01-10', 'distance' => '', 'country' => 'Россия', 'city' => 'Вторая'],
        ];
        $crawler = $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.wb-readout-big', '—');
        self::assertSelectorTextContains('.wb-readout-line', '160 км');
        self::assertSelectorTextContains('.wb-day-sum', '—');
        self::assertSelectorTextContains('.wb-autopick-big', '—');
        self::assertSelectorExists('input[name="trips[0][distance]"][value="10"]');
        self::assertSelectorExists('input[name="trips[1][distance]"][value=""]');
    }

    public function test_create_form_shows_fuel_norm_readout_without_posting_it(): void
    {
        $this->setVehicleConsumptionRate(10.25);
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#waybill-form');
        self::assertSame('10.25', $form->attr('data-waybill-form-consumption-rate-value'));
        self::assertSame('100', $form->attr('data-waybill-form-start-value'));
        self::assertSame('100', $form->attr('data-waybill-form-norm-start-value'));
        self::assertSame('30.00000000000000000001', $form->attr('data-waybill-form-initial-fuel-value'));
        self::assertCount(0, $form->filter('input[name="initialOdometer"], input[name="initialFuel"]'));
        self::assertSame('', $form->attr('data-waybill-form-legacy-refueling-total-value'));

        $fuelNorm = $crawler->filter('#sec-refuel [data-waybill-form-target="fuelNormValue"]');
        self::assertCount(1, $fuelNorm);
        self::assertSame('—', trim($fuelNorm->text()));
        self::assertSame('0', $fuelNorm->attr('tabindex'));
        self::assertSame('img', $fuelNorm->attr('role'));
        self::assertSame('tooltip', $fuelNorm->attr('data-bs-toggle'));
        self::assertStringContainsString('Расчётный одометр по норме', (string) $fuelNorm->attr('title'));

        $indicator = $crawler->filter('#odometer-control [data-waybill-form-target="odometerNormIndicator"]');
        self::assertCount(1, $indicator);
        self::assertSame('—', trim($indicator->text()));
        self::assertSame('0', $indicator->attr('tabindex'));
        self::assertSame('img', $indicator->attr('role'));
        self::assertSame('tooltip', $indicator->attr('data-bs-toggle'));
        self::assertStringContainsString('По норме топлива', (string) $indicator->attr('title'));
        self::assertCount(1, $indicator->filter('i.bi-fuel-pump'));
        self::assertCount(0, $indicator->filter('.wb-hint'));
        self::assertCount(0, $crawler->filter('#waybill-form [name="consumptionRate"]'));
        self::assertCount(0, $crawler->filter('#sec-refuel .wb-summary--norm .wb-hint'));
        self::assertSelectorExists('#sec-refuel input[name="fuelRemaining"][data-waybill-form-target~="fuelRemaining"][data-action*="waybill-form#recalculate"]');

        $input = $this->creationInput($crawler);
        $input['consumptionRate'] = '999';
        $input['initialOdometer'] = '999';
        $input['initialFuel'] = '999';
        $input['odometerEnd'] = '120';
        $input['fuelRemaining'] = '';
        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.form-alert');
        self::assertSame('10.25', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertSame('100', $crawler->filter('#waybill-form')->attr('data-waybill-form-norm-start-value'));
        self::assertSame('30.00000000000000000001', $crawler->filter('#waybill-form')->attr('data-waybill-form-initial-fuel-value'));
        self::assertSelectorNotExists('input[name="initialOdometer"]');
        self::assertSelectorNotExists('input[name="initialFuel"]');
        self::assertSelectorExists('input[name="odometerEnd"][value="120"]');
        self::assertCount(0, $crawler->filter('#waybill-form [name="consumptionRate"]'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_fuel_norm_readout_falls_back_to_missing_norm_in_create_edit_and_locked_sheets(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        foreach (['#sec-refuel [data-waybill-form-target="fuelNormValue"]', '#odometer-control [data-waybill-form-target="odometerNormIndicator"]'] as $selector) {
            $node = $crawler->filter($selector);
            self::assertCount(1, $node, $selector);
            self::assertSame('—', trim($node->text()), $selector);
            self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $node->attr('title'), $selector);
            self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $node->attr('aria-label'), $selector);
        }

        $input = $this->creationInput($crawler);
        $input['consumptionRate'] = '10';
        $input['fuelRemaining'] = '';
        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $crawler->filter('#odometer-control [data-waybill-form-target="odometerNormIndicator"]')->attr('title'));

        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '30';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertSame('', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $crawler->filter('#odometer-control [data-waybill-form-target="odometerNormIndicator"]')->attr('title'));

        $edit = $this->editInput($crawler);
        $edit['consumptionRate'] = '10';
        $edit['fuelRemaining'] = '';
        $crawler = $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $crawler->filter('#odometer-control [data-waybill-form-target="odometerNormIndicator"]')->attr('title'));

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $this->submitApproval($crawler);
        self::assertResponseRedirects($showUrl);
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-heading .wb-tag', 'Утверждён');
        self::assertSame('', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $crawler->filter('#sec-refuel [data-waybill-form-target="fuelNormValue"]')->attr('title'));
        self::assertStringContainsString('Не указана норма расхода автомобиля', (string) $crawler->filter('#odometer-control [data-waybill-form-target="odometerNormIndicator"]')->attr('title'));
        self::assertSelectorExists('#odometer-control [data-waybill-form-target="odometerNormIndicator"][tabindex="0"]:not([disabled])');
    }

    public function test_edit_form_uses_current_vehicle_fuel_norm_and_ignores_posted_norm(): void
    {
        $this->setVehicleConsumptionRate(12);
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '30';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        $this->setVehicleConsumptionRate(14.5);
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('14.5', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));

        $edit = $this->editInput($crawler);
        $edit['consumptionRate'] = '999';
        $edit['odometerEnd'] = '150';
        $edit['fuelRemaining'] = '';
        $crawler = $this->client->request('POST', $showUrl.'/edit', $edit);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.form-alert');
        self::assertSame('14.5', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertSelectorExists('input[name="odometerEnd"][value="150"]');
        self::assertCount(0, $crawler->filter('#waybill-form [name="consumptionRate"]'));
    }

    public function test_edit_form_exposes_the_legacy_refueling_total_for_the_norm_readout(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '30';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);
        $this->connection->executeStatement(
            'UPDATE pg_temp.waybills_waybill SET fuel = jsonb_set(fuel, \'{refuelings}\', \'{"total": 180, "entries": []}\'::jsonb) WHERE id = ?',
            [basename($showUrl)],
        );
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $crawler = $this->client->request('GET', $showUrl.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('180', $crawler->filter('#waybill-form')->attr('data-waybill-form-legacy-refueling-total-value'));
        self::assertSame('30.00000000000000000001', $crawler->filter('#waybill-form')->attr('data-waybill-form-initial-fuel-value'));
        self::assertStringContainsString('Ранее сохранённые данные о заправках: 180 л', $crawler->filter('#sec-refuel')->text());
    }

    public function test_locked_waybill_readout_uses_current_vehicle_fuel_norm(): void
    {
        $this->setVehicleConsumptionRate(10);
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['fuelRemaining'] = '30';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $showUrl = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($showUrl);

        $crawler = $this->client->request('GET', $showUrl);
        $this->submitApproval($crawler);
        self::assertResponseRedirects($showUrl);
        $this->client->followRedirect();

        $this->setVehicleConsumptionRate(11.5);
        $crawler = $this->client->request('GET', $showUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-heading .wb-tag', 'Утверждён');
        self::assertSame('11.5', $crawler->filter('#waybill-form')->attr('data-waybill-form-consumption-rate-value'));
        self::assertSelectorExists('#sec-refuel [data-waybill-form-target="fuelNormValue"][tabindex="0"]:not([disabled])');
        self::assertSelectorExists('#odometer-control [data-waybill-form-target="odometerNormIndicator"][tabindex="0"]:not([disabled])');
        self::assertStringContainsString('По норме топлива', (string) $crawler->filter('#odometer-control [data-waybill-form-target="odometerNormIndicator"]')->attr('title'));
    }

    public function test_draft_and_locked_forms_have_matching_stimulus_controllers(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(),
            new Destination($this->address('Первая')->withId(Uuid::v7()), 10),
            new Destination($this->address('Вторая')->withId(Uuid::v7()), 20),
        );
        $em->flush();
        $em->clear();
        $fixtureDirectory = getenv('WAYBILL_BROWSER_FIXTURE_DIR');
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('waybill-route-distance', (string) $crawler->filter('#waybill-form')->attr('data-controller'));
        self::assertSame('/cabinet/route/build', $crawler->filter('#waybill-form')->attr('data-waybill-route-distance-url-value'));
        self::assertStringContainsString('destination-selection', (string) $crawler->filter('.wb-sheet-screen')->attr('data-controller'));
        self::assertSelectorExists('#destinationSelectionModal[data-destination-selection-target="modal"]');
        if (is_string($fixtureDirectory) && '' !== $fixtureDirectory) {
            file_put_contents($fixtureDirectory.'/creating.html', (string) $this->client->getResponse()->getContent());
        }

        $input = $this->creationInput($crawler);
        $input['waybillFormStart'] = '1';
        $input['waybillFormComplete'] = '1';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        if (is_string($fixtureDirectory) && '' !== $fixtureDirectory) {
            file_put_contents($fixtureDirectory.'/draft.html', (string) $this->client->getResponse()->getContent());
        }
        $this->submitApproval($crawler);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-heading .wb-tag', 'Утверждён');
        self::assertStringNotContainsString('waybill-route-distance', (string) $crawler->filter('#waybill-form')->attr('data-controller'));
        self::assertSelectorNotExists('[data-role="route-distance-retry"]');
        self::assertStringNotContainsString('destination-selection', (string) $crawler->filter('.wb-sheet-screen')->attr('data-controller'));
        self::assertSelectorNotExists('#destinationSelectionModal');
        self::assertSelectorNotExists('.wb-autopick [data-summary-toggle]');
        self::assertSelectorExists('.wb-autopick [data-summary-pin]');
        self::assertCount(4, $crawler->filter('.wb-entry-tabs > button:not([disabled])'));
        if (is_string($fixtureDirectory) && '' !== $fixtureDirectory) {
            file_put_contents($fixtureDirectory.'/locked.html', (string) $this->client->getResponse()->getContent());
        }
    }

    public function test_fallback_selection_follows_id_after_reordering_without_saving(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $first = new Destination($this->address('Исходное')->withId(Uuid::v7()), 15);
        $second = new Destination($this->address('Другое')->withId(Uuid::v7()), 40);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), $first, $second);
        $em->flush();
        $em->clear();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $crawler->filter('#waybill-form')->form()->getPhpValues();
        $input['from'] = '2026-01-01';
        $input['to'] = '2026-01-31';
        $input['odometerEnd'] = '130';
        $input['fuelRemaining'] = '30';
        $input['destinationFallbackMode'] = 'include';
        $input['destinationFallback'] = [(string) $first->location->id];
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), $second, $first);
        $em->flush();
        $em->clear();
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $crawler = new Crawler('<div id="trip-rows">'.$preview['tripsHtml'].'</div>');
        self::assertCount(1, $crawler->filter('#trip-rows input[name="trips[0][city]"][value="Исходное"]'));
        self::assertCount(0, $crawler->filter('#trip-rows input[name$="[city]"][value="Другое"]'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_all_selection_uses_persisted_direction_ids_without_saving(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Исходное'), 15));
        $em->flush();
        $em->clear();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '130';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'all';
        $input['destinationSelection'] = '[]';
        $input['waybillFormStart'] = $input['waybillFormComplete'] = '1';
        $locationsBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_location ORDER BY id');
        $tripsBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_route_log ORDER BY id');
        $profilesBefore = $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_driver_profile ORDER BY id');
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $rows = new Crawler('<div id="trip-rows">'.$response['tripsHtml'].'</div>');
        $directionId = (string) $this->connection->fetchOne('SELECT location_id FROM pg_temp.waybills_driver_destination');
        self::assertTrue(Uuid::isValid($directionId));
        self::assertCount(1, $rows->filter('input[name$="[locationId]"][value="'.$directionId.'"]'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame($tripsBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_route_log ORDER BY id'));
        self::assertSame($locationsBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_location ORDER BY id'));
        self::assertSame($profilesBefore, $this->connection->fetchAllAssociative('SELECT * FROM pg_temp.waybills_driver_profile ORDER BY id'));
    }

    public function test_duplicate_destination_id_selection_is_rejected_without_saving(): void
    {
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $this->creationInput($crawler);
        $id = (string) Uuid::v7();
        $input['odometerEnd'] = '130';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'include';
        $input['destinationSelection'] = json_encode([$id, $id]);
        $input['waybillFormStart'] = $input['waybillFormComplete'] = '1';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('повторно', $response['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_missing_destination_id_requires_new_choice_and_keeps_input(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $oldId = Uuid::v7();
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Исходное')->withId($oldId), 15));
        $em->flush();
        $em->clear();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Другое')->withId(Uuid::v7()), 20));
        $em->flush();
        $em->clear();
        $input = $this->creationInput($crawler);
        $input['odometerEnd'] = '160';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'include';
        $input['destinationSelection'] = json_encode([(string) $oldId]);
        $input['waybillFormStart'] = $input['waybillFormComplete'] = '1';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Направление отсутствует', $response['message']);
        self::assertSame('destination_selection_outdated', $response['error']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        $input['destinationSelection'] = '[]';
        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Выберите хотя бы одно направление', $response['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    public function test_missing_destination_id_and_other_validation_preserve_user_input(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $oldId = Uuid::v7();
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Исходное')->withId($oldId), 15));
        $em->flush();
        $em->clear();
        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $this->replaceDestinations($vehicle->driver(), new Destination($this->address('Другое')->withId(Uuid::v7()), 20));
        $em->flush();
        $em->clear();
        $input = $this->creationInput($crawler);
        $input['from'] = 'не-дата';
        $input['odometerEnd'] = '160';
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionFormat'] = 'compact';
        $input['destinationSelectionMode'] = 'include';
        $input['destinationSelection'] = json_encode([(string) $oldId]);
        $input['waybillFormStart'] = $input['waybillFormComplete'] = '1';
        $crawler = $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-alert', 'Укажите корректную дату');
        self::assertSelectorExists('input[name="odometerEnd"][value="160"]');
        self::assertSame(json_encode([(string) $oldId]), $crawler->filter('input[name="destinationSelection"]')->attr('value'));
        self::assertCount(0, $crawler->filter('#destinationSelectionModal input[type="checkbox"]:checked'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    #[DataProvider('fallbackReselectionModes')]
    public function test_preview_accepts_explicit_reselection_after_destination_changes(string $mode, ?string $index): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $original = new Destination($this->address('Исходное')->withId(Uuid::v7()), 15);
        $this->replaceDestinations($vehicle->driver(), $original);
        $em->flush();
        $em->clear();

        $url = '/cabinet/waybill/sheets/new';
        $crawler = $this->client->request('GET', $url);
        $input = $crawler->filter('#waybill-form')->form()->getPhpValues();
        $input['from'] = '2026-01-01';
        $input['to'] = '2026-01-31';
        $input['number'] = '741';
        $input['odometerEnd'] = '130';
        $input['fuelRemaining'] = '30';
        $input['destinationFallbackMode'] = 'include';
        $input['destinationFallback'] = [(string) $original->location->id];

        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $newDestinations = [
            new Destination($this->address('Новое')->withId(Uuid::v7()), 40),
            new Destination(new Location('Россия', new Settlement('Исходное', SettlementType::City), 'Другая', '1', id: Uuid::v7()), 15),
        ];
        $this->replaceDestinations($vehicle->driver(), ...$newDestinations);
        $em->flush();
        $em->clear();

        $this->client->request('POST', $url.'/route-preview', $input);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Направление отсутствует', $response['message']);

        $input['destinationFallbackMode'] = $mode;
        unset($input['destinationFallback']);
        if (null !== $index) {
            $input['destinationFallback'] = [(string) $newDestinations[(int) $index]->location->id];
        }
        $this->client->request('POST', $url.'/route-preview', $input);

        if ('none' === $mode) {
            self::assertResponseStatusCodeSame(422);
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertStringContainsString('Выберите хотя бы одно направление', $response['message']);
        } else {
            self::assertResponseIsSuccessful();
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $rows = new Crawler('<div id="trip-rows">'.$response['tripsHtml'].'</div>');
            self::assertStringContainsString('Использовано: 1 направление', $response['resultHtml']);
            self::assertCount(1, $rows->filter('#trip-rows input[name="trips[0][city]"][value="Исходное"]'));
            self::assertCount(0, $rows->filter('#trip-rows input[name$="[city]"][value="Новое"]'));
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function fallbackReselectionModes(): iterable
    {
        yield 'только отмеченные' => ['include', '1'];
        yield 'все кроме отмеченных' => ['exclude', '0'];
        yield 'все направления' => ['all', null];
        yield 'ни одного' => ['none', null];
    }

    private function assertCompactWaybillForm(Crawler $crawler): void
    {
        self::assertSelectorTextContains('.wb-aside-driver', 'За рулём');
        self::assertSelectorTextContains('.wb-aside-model', 'Модель');
        self::assertSelectorExists('.wb-aside .wb-plate[aria-label="Госномер A123BC77"]');
        self::assertSelectorTextContains('.wb-aside .wb-plate-series', 'A 123 BC');
        self::assertSame(['sec-period', 'sec-trips', 'sec-refuel', 'sec-absences'], $crawler->filter('#waybill-form [data-form-scrollspy-target="section"]')->each(static fn (Crawler $section): ?string => $section->attr('id')));
        self::assertSelectorExists('#waybill-form #odometer-control.wb-readout');
        self::assertSelectorExists('#sec-trips #trip-journal > #trip-rows');
        self::assertSelectorExists('#sec-period input[name="from"]');
        self::assertSelectorExists('#sec-period input[name="to"]');
        self::assertSelectorExists('#odometer-control input[name="odometerEnd"]');
        self::assertSelectorTextContains('#odometer-control', 'Сводка');
        self::assertSelectorTextContains('#odometer-control', 'Одометр');
        self::assertSelectorTextContains('#odometer-control', 'поездок');
        self::assertSame('Конечный одометр / цель для подбора, км', $crawler->filter('label[for="odometerEnd"]')->text());
        self::assertSelectorExists('#odometerEnd[data-action="input->waybill-form#recalculate"]');
        self::assertSelectorExists('.wb-autopick button[data-action="click->waybill-form#previewRoute"].wb-primary i.bi-magic, .wb-autopick button[name="action"][value="fill_route"].wb-primary i.bi-magic');
        self::assertSelectorTextContains('.wb-autopick', 'Цель можно оставить пустой: конечный одометр рассчитается при сохранении. Для автоподбора нужна указанная цель.');
        self::assertSelectorTextContains('.wb-autopick', 'Автоподбор предлагает поездки, но не сохраняет лист. Повторный подбор заменит неизменённые автоматические пары; после правки пара станет ручной.');
        self::assertSame(0, $crawler->filter('#odometer-control [data-waybill-form-target="startOdometer"][name], #odometer-control [data-waybill-form-target="distance"][name], #odometer-control [data-waybill-form-target="calculated"][name], #odometer-control [data-waybill-form-target="difference"][name]')->count());
        self::assertSelectorExists('#sec-refuel input[name="fuelRemaining"]');
        self::assertSelectorExists('#sec-refuel .wb-summary-item > label[for="fuelRemaining"] + input#fuelRemaining[required]');
        self::assertSelectorExists('#sec-refuel [data-waybill-form-target="refueledTotal"]');
        self::assertSelectorTextContains('#sec-refuel [data-waybill-form-target="refuelingEmpty"]', 'Нет добавленных заправок');
        self::assertSelectorTextContains('#sec-refuel .wb-summary', 'Начальный остаток');
        self::assertSelectorNotExists('#sec-refuel input[name="initialFuel"]');
        self::assertSelectorExists('template[data-waybill-form-target="refuelingTemplate"] details.wb-refueling[open] .wb-refueling-date input[type="date"]');
        self::assertSelectorNotExists('template[data-waybill-form-target="refuelingTemplate"] input[type="time"]');
        self::assertSelectorExists('template[data-waybill-form-target="refuelingTemplate"] select[name$="[fuelType]"].wb-field-control');
        self::assertSelectorExists('template[data-waybill-form-target="refuelingTemplate"] input[name$="[quantity]"][step="any"].wb-field-control');
        self::assertSelectorExists('template[data-waybill-form-target="absenceTemplate"] .wb-absence-fields input[type="date"].wb-field-control');
        self::assertSelectorExists('#sec-refuel button.wb-add[data-waybill-form-kind-param="refueling"]');
        self::assertSelectorExists('#sec-absences button.wb-add[data-waybill-form-kind-param="absence"]');
        self::assertSelectorExists('#sec-absences [data-controller="waybill-absence-calendar"] [data-waybill-absence-calendar-target="calendar"][hidden]');
        self::assertSelectorExists('#sec-absences [data-waybill-absence-calendar-target="fallback"] #absence-rows');
        self::assertSelectorExists('#sec-absences template[data-waybill-absence-calendar-target="dayTemplate"] button[type="button"].wb-calendar-day');
        self::assertSelectorTextContains('#sec-absences [data-waybill-absence-calendar-target="calendar"] .wb-calendar-legend', 'День с поездками — отметить нельзя');
        self::assertSelectorTextContains('#sec-absences .wb-sec-title', 'Дни без поездок');
        self::assertSelectorExists('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] details[name="waybill-trips"]:not([open])');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] summary[data-action="click->waybill-form#toggleTrip"] i.wb-trip-caret.bi-chevron-right');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] details > .waybill-trip-content > input[name="trips[__i__][id]"]:not([disabled])');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] .waybill-trip-content input[type="date"].wb-field-control');
        self::assertSelectorExists('template[data-waybill-form-target="tripTemplate"] .waybill-trip-content input[name$="[distance]"].wb-field-control');
        self::assertCount(0, $crawler->filter('#trip-rows details[open]'));
        self::assertCount(0, $crawler->filter('#waybill-form .form-floating'));
        self::assertSelectorExists('template[data-waybill-form-target="refuelingTemplate"]');
        self::assertSelectorNotExists('.form-appbar button[form="waybill-form"]');
        self::assertSelectorExists('.form-savebar button[form="waybill-form"]');
    }

    /** @return list<array<string, string>> */
    private function postedTrips(Crawler $crawler): array
    {
        $fields = ['id', 'date', 'distance', 'locationId', 'linked', 'seenAddress', 'locationProof', 'coordinateOriginal', 'country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'origin', 'pairId', 'originalDate', 'originalDistance', 'originalLocationId', 'originalCountry', 'originalCity', 'originalCityType', 'originalStreetType', 'originalStreet', 'originalHouse', 'originalEnterprise', 'originalLatitude', 'originalLongitude'];

        return $crawler->filter('#trip-rows [data-waybill-form-target~="tripRow"]')->each(static function (Crawler $row) use ($fields): array {
            $trip = [];
            foreach ($fields as $field) {
                $node = $row->filter(sprintf('input[name$="[%s]"], select[name$="[%s]"]', $field, $field));
                if ('coordinateOriginal' === $field && 0 === $node->count()) {
                    continue;
                }
                if ('select' === $node->nodeName()) {
                    $selected = $node->filter('option[selected]');
                    $trip[$field] = $selected->count() ? $selected->attr('value') : '';
                } else {
                    $trip[$field] = $node->attr('value') ?? '';
                }
            }
            foreach (['coordinatesOmitted', 'editCoordinates'] as $field) {
                $node = $row->filter(sprintf('input[name$="[%s]"]', $field));
                $element = $node->getNode(0);
                if ($element instanceof \DOMElement && ('editCoordinates' !== $field || $element->hasAttribute('checked'))) {
                    $trip[$field] = $node->attr('value') ?? '';
                }
            }

            return $trip;
        });
    }

    private function csrfToken(string $id): string
    {
        $container = static::getContainer();
        $requestStack = $container->get(RequestStack::class);
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        $session = $container->get('session.factory')->createSession();
        if (null !== $cookie) {
            $session->setId($cookie->getValue());
        }
        $session->start();
        $request = Request::create('/');
        $request->setSession($session);
        $requestStack->push($request);
        try {
            return $container->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $session->save();
            $requestStack->pop();
        }
    }

    private function address(string $city, ?float $latitude = null, ?float $longitude = null, ?Uuid $id = null): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), 'Транспортная', '1', latitude: $latitude, longitude: $longitude, id: $id);
    }

    /** @return array<string, mixed> */
    private function vehicleLocation(string $registration): array
    {
        $row = $this->connection->fetchAssociative('SELECT l.id, l.city, l.city_type, l.latitude, l.longitude FROM pg_temp.waybills_vehicle v JOIN pg_temp.waybills_location l ON l.id = v.current_location_id WHERE v.registration_number = ?', [$registration]);
        self::assertIsArray($row);

        return ['id' => $row['id'], 'city' => ['name' => $row['city'], 'type' => $row['city_type']], 'latitude' => null === $row['latitude'] ? null : (float) $row['latitude'], 'longitude' => null === $row['longitude'] ? null : (float) $row['longitude']];
    }

    private function setVehicleLocation(Vehicle $vehicle, Location $address): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $location = null === $address->id ? null : $em->find(CatalogLocation::class, (string) $address->id);
        if (null === $location) {
            $location = new CatalogLocation($address->id ?? Uuid::v7(), $vehicle->driver(), $address, new \DateTimeImmutable());
            $em->persist($location);
        }
        (new \ReflectionProperty($vehicle, 'currentLocation'))->setValue($vehicle, $location);
    }

    private function addDestination(DriverProfile $profile, Location $address, int $distance): CatalogLocation
    {
        $location = new CatalogLocation($address->id ?? Uuid::v7(), $profile, $address, new \DateTimeImmutable());
        static::getContainer()->get(EntityManagerInterface::class)->persist($location);
        $profile->addDestination($location, new PositiveNumber($distance));

        return $location;
    }

    private function createProfile(string $ownerId): DriverProfile
    {
        $profile = new DriverProfile(Uuid::v7(), $ownerId, new DriverDetails(FullName::of('Другой', 'водитель'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($profile);
        $em->flush();

        return $profile;
    }

    private function replaceDestinations(DriverProfile $profile, Destination ...$destinations): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $previous = $profile->getDestinations();
        foreach ($previous as $destination) {
            $profile->removeDestination($destination->location->id);
        }
        if ([] !== $previous) {
            $em->flush();
        }
        foreach ($destinations as $destination) {
            $id = $destination->location->id;
            $location = null === $id ? null : $em->find(CatalogLocation::class, (string) $id);
            if (null === $location) {
                $this->addDestination($profile, $destination->location, $destination->distance);
            } else {
                $profile->addDestination($location, new PositiveNumber($destination->distance));
            }
        }
    }

    private function setBase(DriverProfile $profile, Location $address): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $id = $address->id;
        $location = null === $id ? null : $em->find(CatalogLocation::class, (string) $id);
        if (null === $location) {
            $location = new CatalogLocation($id ?? Uuid::v7(), $profile, $address, new \DateTimeImmutable());
            $em->persist($location);
        }
        $profile->changeBase($location);
    }

    /** @param array<string, mixed> $payload */
    private function quickLocation(array $payload): void
    {
        $payload['_token'] = $this->csrfToken('waybill_location_quick');
        $this->client->request('POST', '/cabinet/waybill/locations/quick', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array{Location, Location} */
    private function prepareCatalogRoute(): array
    {
        $locations = [];
        foreach (['База', 'Клиент'] as $city) {
            $this->quickLocation([
                'country' => 'Россия', 'city' => $city, 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '1', 'enterprise' => '', 'latitude' => 56.8, 'longitude' => 60.6,
            ]);
            self::assertResponseStatusCodeSame(201);
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $locations[] = (new LocationFormMapper())->fromArray($response['data'] ?? $response);
        }
        [$base, $destination] = $locations;
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        $baseLocation = $em->find(CatalogLocation::class, (string) $base->id);
        $destinationLocation = $em->find(CatalogLocation::class, (string) $destination->id);
        self::assertInstanceOf(CatalogLocation::class, $baseLocation);
        self::assertInstanceOf(CatalogLocation::class, $destinationLocation);
        (new \ReflectionProperty($vehicle, 'currentLocation'))->setValue($vehicle, $baseLocation);
        $vehicle->driver()->changeBase($baseLocation);
        $vehicle->driver()->addDestination($destinationLocation, new PositiveNumber(10));
        $em->flush();

        return [$base, $destination];
    }

    private function captureRecoveryErrors(): TestHandler
    {
        $logger = static::getContainer()->get(LoggerInterface::class);
        self::assertInstanceOf(Logger::class, $logger);
        $log = new TestHandler(bubble: false);
        $log->setSkipReset(true);
        $logger->pushHandler($log);

        return $log;
    }

    private function recoveryDraft(): string
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        self::assertInstanceOf(Vehicle::class, $vehicle);
        $vehicle->rename('DBONLY-VEHICLE');
        $draft = Waybill::createDraft(Uuid::v7(), 41, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        $em->persist($draft);
        $em->flush();
        $em->clear();

        return $draft->getId();
    }

    private function getAsWaybillDriver(string $url): Crawler
    {
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = static function (ControllerEvent $event) use ($user): void {
            if ($event->getRequest()->isMethod('GET')) {
                (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
                static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
        try {
            return $this->client->request('GET', $url);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
        }
    }

    /** @param array<string, mixed> $input */
    private function postAsWaybillDriver(string $url, array $input): Crawler
    {
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = static function (ControllerEvent $event) use ($user): void {
            if ($event->getRequest()->isMethod('POST')) {
                (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
                static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
            }
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
        try {
            return $this->client->request('POST', $url, $input);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
        }
    }

    private function revokeWebAccess(bool $reauthenticated): void
    {
        $user = static::getContainer()->get(AuthUserFetcherInterface::class)->getAuthUser();
        self::assertInstanceOf(User::class, $user);
        $this->connection->executeStatement('UPDATE pg_temp.user_user SET roles = ? WHERE ulid = ?', ['["ROLE_USER"]', $user->getUlid()]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        if ($reauthenticated) {
            (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_USER']);
            $this->client->loginUser($user);
        }
    }

    /** @return array<string, mixed> */
    private function recoverySubmission(Crawler $crawler): array
    {
        return $this->recoverySubmissionData($this->editInput($crawler));
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function recoverySubmissionData(array $input): array
    {
        $input['number'] = '0007';
        $input['version'] = '987654321';
        $input['initialOdometer'] = 'HIDDEN-INITIAL-ODOMETER';
        $input['initialFuel'] = 'HIDDEN-INITIAL-FUEL';
        $input['odometerEnd'] = '105';
        $input['fuelRemaining'] = '25.75';
        $input['trips'] = [[
            'id' => (string) Uuid::v7(), 'locationId' => (string) Uuid::v7(), 'pairId' => (string) Uuid::v7(),
            'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия',
            'city' => 'ВВОД-ПОЛЬЗОВАТЕЛЯ <script data-recovery-marker>alert(1)</script>',
            'street' => 'Введённая улица', 'house' => '12', 'enterprise' => 'Введённый склад',
            'originalCountry' => 'HIDDEN-ORIGINAL-SNAPSHOT',
        ]];
        $input['refuelings'] = [['id' => (string) Uuid::v7(), 'date' => '2026-01-12', 'fuelType' => 'АИ-95', 'quantity' => '2.5']];
        $input['absences'] = [['from' => '2026-01-20', 'to' => '2026-01-21']];

        return $input;
    }

    /** @param array<string, mixed> $input */
    private function assertSubmittedRecovery(Crawler $crawler, array $input, int $status, ?string $draftId = null): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertCount(1, $crawler->filter('main [data-waybill-input-recovery]'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $values = $crawler->filter('main pre')->each(static fn (Crawler $node): string => $node->text(null, false));
        foreach (['0007', '105', '25.75', 'Введённая улица', 'Введённый склад', '2.5', '2026-01-20'] as $value) {
            self::assertContains($value, $values);
        }
        self::assertContains('ВВОД-ПОЛЬЗОВАТЕЛЯ <script data-recovery-marker>alert(1)</script>', $values);
        self::assertCount(0, $crawler->filter('script[data-recovery-marker]'));
        self::assertCount(0, $crawler->filter('form'));
        self::assertCount(0, $crawler->filter('button[type="submit"]'));
        $html = (string) $this->client->getResponse()->getContent();
        foreach ([$input['_token'], $input['version'], $input['initialOdometer'], $input['initialFuel'], $input['trips'][0]['id'], $input['trips'][0]['locationId'], $input['trips'][0]['pairId'], $input['trips'][0]['originalCountry'], $input['refuelings'][0]['id'], $this->vehicleId, 'DBONLY-VEHICLE', 'Путевой лист №41'] as $secret) {
            self::assertStringNotContainsString($secret, $html);
        }
        if (null !== $draftId) {
            self::assertStringNotContainsString($draftId, $html);
        }
    }

    private function waybillSequence(): int
    {
        return (int) $this->connection->fetchOne('SELECT next_waybill_number FROM pg_temp.waybills_driver_profile');
    }

    private function deleteDraft(string $showUrl): void
    {
        $crawler = $this->client->request('GET', $showUrl.'/edit');
        $form = $crawler->filter('form[action$="/delete"]');
        $this->client->request('POST', $showUrl.'/delete', [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'version' => $form->filter('input[name="version"]')->attr('value'),
        ]);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }

    private function setVehicleConsumptionRate(int|float $rate): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $vehicle = $em->find(Vehicle::class, $this->vehicleId);
        self::assertNotNull($vehicle);
        $vehicle->setConsumptionRate(new PositiveNumber($rate));
        $em->flush();
        $em->clear();
    }

    private function submitApproval(Crawler $crawler): void
    {
        $form = $crawler->filter('#waybill-form')->form();
        $values = $form->getPhpValues();
        $values['action'] = 'approve';
        $this->client->request('POST', $form->getUri(), $values);
    }

    /** @return array<string, mixed> */
    private function editInput(Crawler $crawler): array
    {
        return [
            '_token' => $crawler->filter('#waybill-form input[name="_token"]')->attr('value'),
            'version' => $crawler->filter('#waybill-form input[name="version"]')->attr('value'),
            'number' => $crawler->filter('#number')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31',
            'odometerEnd' => $crawler->filter('input[name="odometerEnd"]')->attr('value'),
            'fuelRemaining' => '30', 'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [], 'refuelings' => [], 'absences' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function creationInput(Crawler $crawler): array
    {
        return [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31',
            'odometerEnd' => $crawler->filter('input[name="odometerEnd"]')->attr('value'),
            'number' => $crawler->filter('input[name="number"]')->attr('value'),
            'fuelRemaining' => '30', 'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [], 'absences' => [],
        ];
    }

    private function downloadXlsxText(string $showUrl): string
    {
        $this->client->request('GET', $showUrl.'/download');
        self::assertResponseIsSuccessful();
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->client->getResponse()->headers->get('Content-Type'));

        return $this->xlsxText((string) $this->client->getResponse()->getContent());
    }

    private function xlsxText(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'waybill_test_');
        self::assertNotFalse($path);
        try {
            self::assertSame(strlen($content), file_put_contents($path, $content));
            $spreadsheet = IOFactory::load($path);
            $text = [];
            foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = $row->getCellIterator();
                    $cells->setIterateOnlyExistingCells(true);
                    foreach ($cells as $cell) {
                        $text[] = (string) $cell->getValue();
                    }
                }
            }
            $spreadsheet->disconnectWorksheets();

            return implode("\n", $text);
        } finally {
            unlink($path);
        }
    }

    /** @param class-string<AbstractMigration> $migrationClass */
    private function applyTemporaryMigration(string $migrationClass): void
    {
        $migration = new $migrationClass($this->connection, new NullLogger());
        $migration->up(new Schema());
        $this->connection->beginTransaction();
        try {
            foreach ($migration->getSql() as $query) {
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $sql);
                $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }
}
