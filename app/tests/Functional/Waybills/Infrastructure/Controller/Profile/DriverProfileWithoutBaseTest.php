<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Controller\Profile;

use App\Shared\Domain\Audit\TrackedClassRepositoryInterface;
use App\Shared\Infrastructure\Audit\CachedAuditPolicy;
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;

final class DriverProfileWithoutBaseTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = static::getContainer();
        $container->set(CachedAuditPolicy::class, new CachedAuditPolicy($container->get(TrackedClassRepositoryInterface::class), new ArrayAdapter()));
        $em = $container->get(EntityManagerInterface::class);
        $this->connection = $em->getConnection();
        self::assertSame('test_db', $this->connection->getParams()['host'] ?? null);
        self::assertSame('app_test', $this->connection->getParams()['dbname'] ?? null);
        $this->connection->executeStatement('CREATE TEMPORARY TABLE user_user (ulid VARCHAR(26) PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password VARCHAR(255), roles JSON NOT NULL, is_active BOOLEAN NOT NULL)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE user_channel (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL REFERENCES user_user(ulid), type VARCHAR(100) NOT NULL, value TEXT NOT NULL, is_verified BOOLEAN NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE notification (id UUID PRIMARY KEY, owner_id VARCHAR(26) NOT NULL, is_read BOOLEAN NOT NULL)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE audit_tracked_class (id UUID PRIMARY KEY, entity_class TEXT NOT NULL, fields JSON NOT NULL)');
        $this->connection->executeStatement('SET search_path TO pg_temp');
        foreach (['20261121000000', '20261121000001', '20261121000002', '20261121000003', '20261121000004', '20261121000005', '20261121000006', '20261121000007', '20261121000008', '20261121000009', '20261121000010', '20261122000000', '20261122000001', '20261130000000', '20261208000000', '20261210000000', '20261212000000', '20261224000000', '20261230000000', '20261231000000'] as $version) {
            $class = 'App\\Shared\\Infrastructure\\Database\\Migrations\\Version'.$version;
            $migration = new $class($this->connection, new NullLogger());
            $migration->up(new Schema());
            $this->connection->transactional(function () use ($migration): void {
                foreach ($migration->getSql() as $query) {
                    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $query->getStatement());
                    $sql = str_replace('CREATE TABLE waybills_driver_destination', 'CREATE TEMPORARY TABLE waybills_driver_destination', $sql);
                    $sql = str_replace('waybills_location_address_hash', 'pg_temp.waybills_location_address_hash', $sql);
                    $this->connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
                }
            });
        }

        $user = new User(new Email('without-base-'.bin2hex(random_bytes(8)).'@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        (new \ReflectionProperty($user, 'roles'))->setValue($user, ['ROLE_ADMIN']);
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=driver', [
            '_token' => $crawler->filter('form#driver-profile-form input[name="_token"]')->attr('value'),
            'profileId' => '', 'lastName' => 'Иванов', 'firstName' => 'Иван', 'middleName' => '',
            'licenseNumber' => '1234567890', 'licenseIssuedAt' => '2020-01-01', 'snils' => '11223344595',
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_profile'));
        self::assertNull($this->connection->fetchOne('SELECT base_location_id FROM pg_temp.waybills_driver_profile'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        parent::tearDown();
    }

    public function test_vehicle_and_manual_waybill_can_be_created_without_profile_base_or_destinations(): void
    {
        $this->createAndEnterVehicle();
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        $input = $this->waybillInput($crawler);
        $input['odometerEnd'] = '5';
        $input['trips'] = [[
            'id' => '', 'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия',
            'city' => 'Клиент', 'cityType' => 'city', 'street' => 'Транспортная', 'house' => '2',
        ]];
        $this->client->request('POST', '/cabinet/waybill/sheets/new', $input);
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_route_log'));
        self::assertNull($this->connection->fetchOne('SELECT base_location_id FROM pg_temp.waybills_driver_profile'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function test_autofill_is_available_and_reports_missing_base_then_missing_destinations(): void
    {
        $this->createAndEnterVehicle();
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('button[data-action="click->waybill-form#previewRoute"]:not([disabled])'));
        $input = $this->waybillInput($crawler);
        $input['odometerEnd'] = '30';
        $this->assertPreviewError($input, 'Для автоподбора укажите базовый адрес водителя.');

        $crawler = $this->client->request('GET', '/cabinet/waybills/profile/edit?tab=base');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/cabinet/waybills/profile/edit?tab=base', [
            '_token' => $crawler->filter('form input[name="_token"]')->first()->attr('value'),
            'base' => ['country' => 'Россия', 'cityType' => 'city', 'city' => 'Москва', 'streetType' => 'street', 'street' => 'Ленина', 'house' => '1'],
        ]);
        self::assertResponseRedirects('/cabinet/waybills/profile/edit?tab=base');
        self::assertNotNull($this->connection->fetchOne('SELECT base_location_id FROM pg_temp.waybills_driver_profile'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_driver_destination'));
        $crawler = $this->client->request('GET', '/cabinet/waybill/sheets/new');
        $input = $this->waybillInput($crawler);
        $input['odometerEnd'] = '30';
        $this->assertPreviewError($input, 'Выберите хотя бы одно направление для автоматических поездок.');
    }

    private function createAndEnterVehicle(): void
    {
        $crawler = $this->client->request('GET', '/cabinet/waybill/vehicle/new');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/cabinet/waybill/vehicle/new', [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            'model' => 'Тестовая машина', 'registrationNumber' => 'A123BC77', 'vehicleType' => 'Легковой',
            'fuelTypes' => ['АИ-95'], 'defaultFuelType' => 'АИ-95', 'consumptionRate' => '',
            'initialAt' => '2026-01-01T00:00', 'initialCountry' => 'Россия', 'initialCityType' => 'city', 'initialCity' => 'Стоянка',
            'initialStreet' => 'Транспортная', 'initialHouse' => '1', 'initialOdometer' => '0', 'initialFuelRemaining' => '0',
        ]);
        self::assertResponseRedirects('/cabinet/waybill/vehicle');
        $id = $this->connection->fetchOne('SELECT id FROM pg_temp.waybills_vehicle');
        self::assertIsString($id);
        self::assertNull($this->connection->fetchOne('SELECT base_location_id FROM pg_temp.waybills_driver_profile'));
        $crawler = $this->client->request('GET', '/cabinet/waybill/vehicle');
        self::assertResponseIsSuccessful();
        $url = '/cabinet/waybill/vehicle/'.$id.'/enter';
        $token = $crawler->filter('form[action="'.$url.'"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => $token]);
        self::assertResponseRedirects();
    }

    /** @return array<string, mixed> */
    private function waybillInput(Crawler $crawler): array
    {
        return [
            '_token' => $crawler->filter('#waybill-form input[name="_token"]')->attr('value'),
            'from' => '2026-01-01', 'to' => '2026-01-31',
            'odometerEnd' => $crawler->filter('input[name="odometerEnd"]')->attr('value'),
            'number' => $crawler->filter('input[name="number"]')->attr('value'),
            'fuelRemaining' => '0', 'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [], 'absences' => [],
        ];
    }

    /** @param array<string, mixed> $input */
    private function assertPreviewError(array $input, string $message): void
    {
        $this->client->request('POST', '/cabinet/waybill/sheets/new/route-preview', $input);
        self::assertResponseStatusCodeSame(422);
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($message, $result['message']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pg_temp.waybills_waybill'));
    }
}
