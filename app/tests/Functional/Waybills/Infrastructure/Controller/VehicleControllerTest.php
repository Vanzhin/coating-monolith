<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Controller;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use App\Users\Domain\Service\UserPasswordHasherInterface;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class VehicleControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $prefix;
    private int $region;
    private int $registrationSequence = 0;
    private string $baseId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prefix = 'V'.strtoupper(bin2hex(random_bytes(5)));
        $this->region = random_int(10, 999);
        $container = $this->client->getContainer();
        $container->set(CachedAuditPolicy::class, new CachedAuditPolicy($container->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $this->em = $container->get(EntityManagerInterface::class);
        $connection = $this->em->getConnection();
        self::assertSame('test_db', $connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $connection->getParams()['dbname'] ?? null);
        $connection->executeStatement('CREATE TEMPORARY TABLE user_user (ulid VARCHAR(26) PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password VARCHAR(255), roles JSON NOT NULL, is_active BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE user_channel (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL REFERENCES user_user(ulid), type VARCHAR(100) NOT NULL, value TEXT NOT NULL, is_verified BOOLEAN NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE)');
        $connection->executeStatement('CREATE TEMPORARY TABLE notification (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL, is_read BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $connection->executeStatement('SET search_path TO pg_temp');
        foreach (['20261121000000', '20261121000001', '20261121000002', '20261121000003', '20261121000004', '20261121000005', '20261121000006', '20261121000007', '20261121000008', '20261121000009', '20261121000010', '20261122000000', '20261122000001', '20261130000000', '20261208000000', '20261210000000', '20261212000000', '20261224000000', '20261230000000', '20261231000000'] as $version) {
            $class = 'App\\Shared\\Infrastructure\\Database\\Migrations\\Version'.$version;
            $migration = new $class($connection, new NullLogger());
            $migration->up(new Schema());
            $connection->transactional(function () use ($migration, $connection): void {
                foreach ($migration->getSql() as $query) {
                    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                    $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $sql);
                    $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                    $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
                }
            });
        }
        $user = new User(new Email(strtolower($this->prefix).'@example.com'));
        $user->setPassword('password', $container->get(UserPasswordHasherInterface::class));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        $this->em->persist($user);
        $profile = new DriverProfile(Uuid::v7(), $user->getUlid(), new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $this->em->persist($profile);
        $this->em->flush();
        $base = new CatalogLocation(Uuid::v7(), $profile, new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1'), new \DateTimeImmutable());
        $this->em->persist($base);
        $this->em->flush();
        $this->baseId = $base->getId();
        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            $this->em->getConnection()->close();
        }
        parent::tearDown();
    }

    public function test_regular_user_creates_and_edits_vehicle(): void
    {
        $registration = $this->registration();
        $url = '/cabinet/waybill/vehicle/new';
        $this->client->request('GET', $url);
        self::assertSelectorCount(1, '#location-search-vehicle-initial ~ input[name="initialLocationId"][data-location-fields-target="locationId"]');
        $this->client->request('POST', $url, $this->creationInput($this->token($url), 'Грузовик '.$this->prefix, $registration, [
            'vehicleType' => 'Грузовой', 'fuelTypes' => ['ДТ'], 'defaultFuelType' => 'ДТ',
        ]));
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $crawler = $this->client->request('GET', '/cabinet/waybill/vehicle?q='.$registration);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.wb-vehicle', 'Грузовик');
        self::assertCount(0, $crawler->filter('a[href$="/readings"]'));
        $edit = $crawler->filter('a:contains("Изменить")')->attr('href');
        self::assertNotNull($edit);

        $this->client->request('GET', substr($edit, 0, -5));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Грузовой');
        self::assertSelectorTextContains('body', 'ДТ');
        $this->client->request('POST', $edit, [
            '_token' => $this->token($edit), 'model' => 'Новая модель '.$this->prefix, 'registrationNumber' => $registration,
            'vehicleType' => 'Легковой', 'fuelTypes' => ['АИ-95', 'АИ-98', 'ДТ'], 'defaultFuelType' => 'ДТ', 'consumptionRate' => '7.5',
        ]);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $this->client->request('GET', $edit);
        self::assertSelectorExists('input[name="model"][value="Новая модель '.$this->prefix.'"]');
        self::assertSelectorExists('select[name="vehicleType"] option[value="Легковой"][selected]');
        self::assertSelectorExists('input[name="fuelTypes[]"][value="АИ-98"][checked]');
        self::assertSelectorExists('input[name="fuelTypes[]"][value="ДТ"][checked]');
        self::assertSelectorExists('select[name="defaultFuelType"] option[value="ДТ"][selected]');
        self::assertSelectorExists('input[name="consumptionRate"][value="7.5"]');
    }

    public function test_initial_structured_address_survives_validation_and_creation(): void
    {
        $url = '/cabinet/waybill/vehicle/new';
        $model = 'Адрес '.$this->prefix;
        $input = $this->creationInput($this->token($url), $model, $this->registration(), [
            'initialStreetType' => 'avenue', 'initialStreet' => 'Примерный', 'initialHouse' => '2, корп. 1',
            'initialLatitude' => '0', 'initialLongitude' => '0', 'initialFuelRemaining' => '-1',
        ]);
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('select[name="initialStreetType"] option[value="avenue"][selected]');
        self::assertSelectorExists('input[name="initialLatitude"][value="0"]');
        self::assertSelectorExists('input[name="initialLongitude"][value="0"]');

        $input['initialFuelRemaining'] = '0';
        $this->client->request('POST', $url, $input);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $id = $em->getConnection()->fetchOne('SELECT id FROM waybills_vehicle WHERE model = ?', [$model]);
        self::assertIsString($id);
        $em->clear();
        $vehicle = $em->find(Vehicle::class, $id);
        self::assertInstanceOf(Vehicle::class, $vehicle);
        self::assertSame('Россия, г. База, просп. Примерный, д. 2, корп. 1', $vehicle->currentLocation()->toString());
        self::assertSame(0.0, $vehicle->currentLocation()->latitude);
        self::assertSame(0.0, $vehicle->currentLocation()->longitude);

        $editUrl = '/cabinet/waybill/vehicle/'.$id.'/edit';
        $this->client->request('POST', $editUrl, [
            '_token' => $this->token($editUrl), 'model' => $model, 'registrationNumber' => $input['registrationNumber'],
            'vehicleType' => 'Легковой', 'fuelTypes' => ['АИ-95'], 'defaultFuelType' => 'АИ-95', 'consumptionRate' => '',
        ]);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $em->clear();
        $vehicle = $em->find(Vehicle::class, $id);
        self::assertInstanceOf(Vehicle::class, $vehicle);
        self::assertSame('Россия, г. База, просп. Примерный, д. 2, корп. 1', $vehicle->currentLocation()->toString());
        self::assertSame(0.0, $vehicle->currentLocation()->latitude);
        self::assertSame(0.0, $vehicle->currentLocation()->longitude);
    }

    public function test_vehicle_creation_requires_a_type(): void
    {
        $url = '/cabinet/waybill/vehicle/new';
        $input = $this->creationInput($this->token($url), 'Без типа '.$this->prefix, $this->registration(), ['vehicleType' => '']);
        $this->client->request('POST', $url, $input);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form [role="alert"]', 'Выберите тип автомобиля');
        self::assertSelectorExists('input[name="model"][value="Без типа '.$this->prefix.'"]');
        self::assertCount(0, static::getContainer()->get('doctrine')->getConnection()->fetchAllAssociative('SELECT id FROM waybills_vehicle WHERE model = ?', ['Без типа '.$this->prefix]));
    }

    public function test_form_errors_and_csrf_preserve_input(): void
    {
        $url = '/cabinet/waybill/vehicle/new';
        $input = $this->creationInput($this->token($url), 'Сохрани меня '.$this->prefix, 'А123');
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form [role="alert"]', 'латинск');
        self::assertSelectorExists('input[name="model"][value="Сохрани меня '.$this->prefix.'"]');
        self::assertSelectorExists('input[name="fuelTypes[]"][value="АИ-95"][checked]');
        $input['_token'] = 'invalid';
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorExists('input[name="model"][value="Сохрани меня '.$this->prefix.'"]');
    }

    public function test_invalid_registration_and_non_numeric_rate_are_rejected(): void
    {
        $url = '/cabinet/waybill/vehicle/new';
        $input = $this->creationInput($this->token($url), 'Модель '.$this->prefix, str_repeat('A', 33));
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form [role="alert"]', 'A123BC77');
        self::assertSelectorExists('input[name="registrationNumber"][value="'.str_repeat('A', 33).'"]');
        $input['registrationNumber'] = $this->registration();
        $input['consumptionRate'] = 'abc';
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form [role="alert"]', 'число');
        self::assertSelectorExists('input[name="consumptionRate"][value="abc"]');
    }

    public function test_search_pagination_and_suggest(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        for ($i = 0; $i < 11; ++$i) {
            $em->persist($this->vehicle('Поиск '.$this->prefix.' '.sprintf('%02d', $i), $this->registration()));
        }
        $em->flush();
        $crawler = $this->client->request('GET', '/cabinet/waybill/vehicle?q='.$this->prefix);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.pagination', 'Вперёд');
        self::assertCount(10, $crawler->filter('.wb-vehicle'));
        $crawler = $this->client->request('GET', '/cabinet/waybill/vehicle?q='.$this->prefix.'&page=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.pagination', 'Назад');
        self::assertCount(1, $crawler->filter('.wb-vehicle'));
        $this->client->request('GET', '/cabinet/waybill/vehicle/suggest?q='.$this->prefix.'&page=1');
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(10, $result['items']);
        self::assertSame(1, $result['page']);
        self::assertTrue($result['hasMore']);
        self::assertArrayHasKey('id', $result['items'][0]);
        self::assertArrayHasKey('title', $result['items'][0]);
        $this->client->request('GET', '/cabinet/waybill/vehicle/suggest?q='.$this->prefix.'&page=2');
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $result['items']);
        self::assertFalse($result['hasMore']);
    }

    public function test_missing_vehicle_is_not_found(): void
    {
        $this->client->request('GET', '/cabinet/waybill/vehicle/'.Uuid::v7().'/edit');
        self::assertResponseStatusCodeSame(404);
    }

    public function test_duplicate_number_and_invalid_initial_data_preserve_values(): void
    {
        $registration = $this->registration();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($this->vehicle('Первая '.$this->prefix, $registration));
        $em->flush();
        $url = '/cabinet/waybill/vehicle/new';
        $this->client->request('POST', $url, $this->creationInput($this->token($url), 'Вторая '.$this->prefix, $registration));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form [role="alert"]', 'уже существует');
        self::assertSelectorExists('input[name="model"][value="Вторая '.$this->prefix.'"]');

        $input = $this->creationInput($this->token($url), 'Некорректная '.$this->prefix, $this->registration(), ['initialAt' => '2026-02-30T10:00', 'initialOdometer' => '7', 'initialFuelRemaining' => '4']);
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form [role="alert"]', 'дату');
        self::assertSelectorExists('input[name="initialOdometer"][value="7"]');
        $input['_token'] = 'wrong';
        $input['initialOdometer'] = '77';
        $this->client->request('POST', $url, $input);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorExists('input[name="initialOdometer"][value="77"]');
    }

    public function test_anonymous_access_and_get_vehicle_handler_are_protected(): void
    {
        $this->client->restart();
        $this->client->request('GET', '/cabinet/waybill/vehicle/suggest');
        self::assertResponseRedirects();
        $this->expectException(ForbiddenException::class);
        static::getContainer()->get(QueryBusInterface::class)->execute(new GetVehicleQuery((string) Uuid::v7()));
    }

    private function token(string $url): string
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('input[name="_token"]')->attr('value');
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function creationInput(string $token, string $model, string $registration, array $overrides = []): array
    {
        return array_merge([
            '_token' => $token, 'model' => $model, 'registrationNumber' => $registration, 'vehicleType' => 'Легковой',
            'fuelTypes' => ['АИ-95'], 'defaultFuelType' => 'АИ-95', 'consumptionRate' => '',
            'initialAt' => '2026-01-01T00:00', 'initialCountry' => 'Россия', 'initialCityType' => 'city', 'initialCity' => 'База',
            'initialStreet' => 'Транспортная', 'initialHouse' => '1', 'initialOdometer' => '0', 'initialFuelRemaining' => '0',
        ], $overrides);
    }

    private function registration(): string
    {
        return sprintf('A%03dBC%d', ++$this->registrationSequence, $this->region);
    }

    private function vehicle(string $model, string $registration): Vehicle
    {
        return new Vehicle(Uuid::v7(), $model, new RegistrationNumber($registration), new \DateTimeImmutable('2026-01-01'), $this->em->getReference(CatalogLocation::class, $this->baseId), 0, BigDecimal::zero());
    }
}
