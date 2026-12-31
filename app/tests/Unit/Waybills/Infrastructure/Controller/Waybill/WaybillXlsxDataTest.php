<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\Templating\RenderData;
use App\Shared\Domain\Templating\RenderedDocument;
use App\Shared\Domain\Templating\RepeatValue;
use App\Shared\Domain\Templating\TemplateFile;
use App\Shared\Domain\Templating\TemplateFormat;
use App\Shared\Domain\Templating\TemplateRenderer;
use App\Shared\Domain\Templating\TextValue;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Service\TemplateRendering;
use App\Waybills\Application\DTO\WaybillDTOTransformer;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelOperation;
use App\Waybills\Domain\Aggregate\Vehicle\FuelOperationType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\RefuelingOperations;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Vehicle\VehicleType;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillXlsxRenderer;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillXlsxDataTest extends TestCase
{
    public function test_full_waybill_projects_identity_exact_fuel_and_route_rows(): void
    {
        $vehicle = $this->vehicle();
        $vehicle->changeType(VehicleType::Passenger);
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31 23:59'));
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10 12:00'), new Destination($this->location('Москва'), 5, 'Склад'), RouteLogOrigin::Manual);
        $sheet = Waybill::create(Uuid::v7(), 1, $vehicle, $period, 105, new Fuel('30.00000000000000000001', 20, new Refuelings(), 'АИ-95'), new Route($vehicle, $trip, $trip));
        $refueling = new FuelOperation(Uuid::v7(), $vehicle, new \DateTimeImmutable('2026-01-10 12:00'), FuelType::Ai95, BigDecimal::of('12.5'), FuelOperationType::Refueling);
        $sheet->reviseDraftWithRefuelingOperations($period, 105, $sheet->fuel(), $sheet->route(), new RefuelingOperations($refueling));

        $data = $this->renderData($sheet);

        self::assertSame('1', $data->number);
        self::assertSame('Легковой', $data->fields['vehicle_type']);
        self::assertSame('A123BC77', $data->fields['registration_number']);
        self::assertSame('Иванов Иван Иванович', $data->fields['driver_name']);
        self::assertSame('Иванов И. И.', $data->fields['driver_short_name']);
        self::assertSame('12 34 567890', $data->fields['license_number']);
        self::assertSame('112-233-445 95', $data->fields['snils']);
        self::assertSame('105', $data->fields['odometer_end']);
        self::assertSame('5', $data->fields['distance']);
        self::assertSame('12.5', $data->fields['fuel_refilled']);
        self::assertSame('22.50000000000000000001', $data->fields['fuel_actual']);
        self::assertSame('0.5', $data->fields['fuel_standard']);
        self::assertSame('22.00000000000000000001', $data->fields['fuel_excess']);
        self::assertSame('', $data->fields['fuel_saved']);
        self::assertSame([[
            'date' => '10.01.2026', 'odometer_start' => '100', 'odometer_end' => '105',
            'from' => 'Россия, г. База, Транспортная, 1', 'to' => 'Россия, г. Москва, Транспортная, 1, Склад', 'distance' => '5',
        ]], $data->routes);

        self::assertEqualsCanonicalizing(['number', 'fields', 'routes'], array_keys(get_object_vars($data)));
        self::assertArrayNotHasKey('number', $data->fields);
        foreach ($data->fields as $value) {
            self::assertIsString($value);
        }
        self::assertTrue(array_is_list($data->routes));
    }

    public function test_fuel_type_is_derived_from_unique_refueling_types(): void
    {
        $vehicle = $this->vehicle();
        $vehicle->changeFuelTypes(FuelType::Ai95, FuelType::Ai95, FuelType::Ai92, FuelType::Diesel);
        $sheet = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        $refuelings = new RefuelingOperations(
            new FuelOperation(Uuid::v7(), $vehicle, new \DateTimeImmutable('2026-01-10 12:00'), FuelType::Ai95, BigDecimal::of('1'), FuelOperationType::Refueling),
            new FuelOperation(Uuid::v7(), $vehicle, new \DateTimeImmutable('2026-01-11 12:00'), FuelType::Ai92, BigDecimal::of('2'), FuelOperationType::Refueling),
            new FuelOperation(Uuid::v7(), $vehicle, new \DateTimeImmutable('2026-01-12 12:00'), FuelType::Diesel, BigDecimal::of('3'), FuelOperationType::Refueling),
            new FuelOperation(Uuid::v7(), $vehicle, new \DateTimeImmutable('2026-01-13 12:00'), FuelType::Ai95, BigDecimal::of('4'), FuelOperationType::Refueling),
        );
        $sheet->reviseDraftWithRefuelingOperations($sheet->period(), null, new Fuel((string) $sheet->fuelStart(), 30, new Refuelings(), 'АИ-95'), null, $refuelings);
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-14 12:00'), new Destination($this->location('Москва'), 5), RouteLogOrigin::Manual);
        $sheet->setTrips($trip);
        $sheet->lock();

        $data = $this->renderData($sheet);

        self::assertTrue($sheet->isLocked());
        self::assertSame('АИ-95, АИ-92, ДТ', $data->fields['fuel_type']);
    }

    public function test_actual_departure_only_changes_the_first_row_of_a_draft(): void
    {
        $vehicle = $this->vehicle();
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $first = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($this->location('Клиент'), 5), RouteLogOrigin::Manual);
        $second = new RouteLog(Uuid::v7(), $vehicle, $first, new \DateTimeImmutable('2026-01-11'), new Destination($this->location('Склад'), 5), RouteLogOrigin::Manual);
        $sheet = Waybill::create(Uuid::v7(), 1, $vehicle, $period, 110, new Fuel('30.00000000000000000001', 20, new Refuelings(), 'АИ-95'), new Route($vehicle, $first, $second));
        $actualDeparture = $this->location('Новая база');

        $routes = $this->renderData($sheet, $actualDeparture)->routes;
        self::assertSame('Россия, г. Новая база, Транспортная, 1', $routes[0]['from']);
        self::assertSame('Россия, г. Клиент, Транспортная, 1', $routes[1]['from']);

        $sheet->freezeDeparture($this->location('Зафиксированная база'));
        $sheet->lock();
        $routes = $this->renderData($sheet, $actualDeparture)->routes;
        self::assertSame('Россия, г. Зафиксированная база, Транспортная, 1', $routes[0]['from']);
        self::assertSame('Россия, г. Клиент, Транспортная, 1', $routes[1]['from']);
    }

    public function test_early_draft_does_not_turn_unknown_fuel_into_zero(): void
    {
        $vehicle = $this->vehicle();
        $sheet = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));

        $data = $this->renderData($sheet);

        self::assertSame('', $data->fields['fuel_refilled']);
        self::assertSame('', $data->fields['fuel_type']);
        self::assertSame('', $data->fields['fuel_end']);
        self::assertSame('', $data->fields['fuel_actual']);
        self::assertSame('100', $data->fields['odometer_end']);
        self::assertSame('0', $data->fields['distance']);
        self::assertSame([], $data->routes);
    }

    public function test_saved_fuel_and_unknown_odometer_are_rendered_without_losing_precision(): void
    {
        $vehicle = $this->vehicle();
        $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'));
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10 00:30+14:00'), new Destination($this->location('Клиент'), 5), RouteLogOrigin::Manual);
        $sheet = Waybill::create(Uuid::v7(), 1, $vehicle, $period, 105, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), new Route($vehicle, $trip, $trip));

        $data = $this->renderData($sheet);
        self::assertSame('0.49999999999999999999', $data->fields['fuel_saved']);
        self::assertSame('', $data->fields['fuel_excess']);
        self::assertSame('10.01.2026', $data->routes[0]['date']);

        (new \ReflectionProperty(Waybill::class, 'odometerEnd'))->setValue($sheet, null);
        $data = $this->renderData($sheet);
        self::assertSame('', $data->fields['odometer_end']);
        self::assertSame('', $data->fields['distance']);
        self::assertSame('', $data->fields['fuel_standard']);
        self::assertSame('', $data->fields['fuel_saved']);
        self::assertSame('', $data->fields['fuel_excess']);
        self::assertSame('0.00000000000000000001', $data->fields['fuel_actual']);
    }

    private function renderData(Waybill $waybill, ?Location $departure = null): \stdClass
    {
        $data = null;
        $renderer = $this->createMock(TemplateRenderer::class);
        $renderer->method('supports')->willReturn(true);
        $renderer->expects(self::once())->method('render')->willReturnCallback(static function (TemplateFile $template, RenderData $renderData) use (&$data): RenderedDocument {
            self::assertSame('/template.xlsx', $template->path);
            $data = $renderData;

            return new RenderedDocument('xlsx-bytes', TemplateFormat::Xlsx);
        });
        $dto = (new WaybillDTOTransformer())->fromWaybill($waybill, 1, firstTripDeparture: $departure);
        $response = (new WaybillXlsxRenderer(new TemplateRendering([$renderer])))->render($dto, '/template.xlsx');
        self::assertSame('xlsx-bytes', $response->getContent());
        self::assertSame(TemplateFormat::Xlsx->mimeType(), $response->headers->get('Content-Type'));
        self::assertStringContainsString('waybill-'.$dto->number.'.xlsx', $response->headers->get('Content-Disposition'));
        self::assertInstanceOf(RenderData::class, $data);
        $fields = [];
        foreach ($data->variableNames() as $name) {
            $value = $data->get($name);
            if ($value instanceof TextValue && 'number' !== $name) {
                $fields[$name] = $value->value;
            }
        }
        $number = $data->get('number');
        $routes = $data->get('routes');
        self::assertInstanceOf(TextValue::class, $number);
        self::assertInstanceOf(RepeatValue::class, $routes);

        return (object) ['number' => $number->value, 'fields' => $fields, 'routes' => $routes->rows];
    }

    private function vehicle(): Vehicle
    {
        $base = $this->location('База');
        $driver = new DriverProfile(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Иванов', 'Иван', 'Иванович'), '1234567890', new \DateTimeImmutable('2020-01-02'), '11223344595'));
        $catalogBase = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $driver->changeBase($catalogBase);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $catalogBase, 100, BigDecimal::of('30.00000000000000000001'), new PositiveNumber(10));
        $vehicle->enter($driver);

        return $vehicle;
    }

    private function location(string $city): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), 'Транспортная', '1');
    }
}
