<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Tests\Support\RoutePreviewFixtureTrait;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\VehicleDTO;
use App\Waybills\Application\DTO\WaybillDTOTransformer;
use App\Waybills\Application\Service\WaybillRouteBuilder;
use App\Waybills\Application\Service\WaybillValues;
use App\Waybills\Application\Service\WaybillValuesBuilder;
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
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillFormMapperTest extends TestCase
{
    use RoutePreviewFixtureTrait;

    public function test_create_input_leaves_final_odometer_empty_for_server_calculation(): void
    {
        $vehicle = new VehicleDTO((string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 42150, '30', (new LocationViewDTOTransformer())->fromLocation($this->location('База')), 'АИ-95', type: 'Легковой', suggestedWaybillNumber: 42);
        $mapper = new WaybillFormMapper();

        $input = $mapper->createInput($vehicle);

        self::assertSame('', $input['number']);
        self::assertSame(42, $input['suggestedNumber']);
        self::assertFalse($input['numberSequenceExhausted']);
        self::assertSame('42150', $input['initialOdometer']);
        self::assertSame($vehicle->currentLocation->address, $input['initialLocation']['address']);
        self::assertSame('', $input['odometerEnd']);
        self::assertSame('Модель', $input['vehicleModel']);
        self::assertSame('Легковой', $input['vehicleType']);
        self::assertSame('A123BC77', $input['vehicleRegistrationNumber']);
        self::assertArrayNotHasKey('vehicleLabel', $input);

        $withoutSuggestion = new VehicleDTO($vehicle->id, $vehicle->model, $vehicle->registrationNumber, $vehicle->fuelTypes, null, 42150, '30', $vehicle->currentLocation, 'АИ-95');
        $unknown = $mapper->createInput($withoutSuggestion);
        self::assertNull($unknown['suggestedNumber']);
        self::assertFalse($unknown['numberSequenceExhausted']);
    }

    public function test_create_input_passes_the_vehicle_consumption_rate_without_inventing_zero(): void
    {
        $location = (new LocationViewDTOTransformer())->fromLocation($this->location('База'));
        $withRate = new VehicleDTO(
            id: (string) Uuid::v7(), model: 'Модель', registrationNumber: 'A123BC77', fuelTypes: ['АИ-95'],
            consumptionRate: 9.5, odometer: 42150, fuelRemaining: '30', currentLocation: $location,
        );
        $withoutRate = new VehicleDTO(
            id: (string) Uuid::v7(), model: 'Модель', registrationNumber: 'A123BC77', fuelTypes: ['АИ-95'],
            consumptionRate: null, odometer: 42150, fuelRemaining: '30', currentLocation: $location,
        );
        $mapper = new WaybillFormMapper();

        self::assertSame('9.5', $mapper->createInput($withRate)['consumptionRate']);
        self::assertSame('', $mapper->createInput($withoutRate)['consumptionRate']);
    }

    public function test_edit_input_passes_the_current_vehicle_consumption_rate(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();

        self::assertSame('', $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1))['consumptionRate']);

        $waybill->vehicle()->setConsumptionRate(new PositiveNumber(11.25));
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));

        self::assertSame('11.25', $input['consumptionRate']);
        self::assertSame('100', $input['initialOdometer']);
        self::assertSame('30.00000000000000000001', $input['initialFuel']);
    }

    public function test_create_input_starts_from_the_last_confirmed_vehicle_location(): void
    {
        $vehicle = new VehicleDTO(
            (string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 42150, '30',
            (new LocationViewDTOTransformer())->fromLocation(new Location('Россия', new Settlement('Курган', SettlementType::City), 'Пичугина', '6', latitude: 55.44, longitude: 65.34)), 'АИ-95',
        );

        $input = (new WaybillFormMapper())->createInput($vehicle);

        self::assertSame('Курган', $input['initialLocation']['city']);
        self::assertSame('Пичугина', $input['initialLocation']['street']);
        self::assertSame(55.44, $input['initialLocation']['latitude']);
    }

    public function test_predecessor_calendar_day_is_passed_without_time_or_utc_conversion(): void
    {
        $date = new \DateTimeImmutable('2026-01-30 18:00:00.123456+03:00');
        $vehicle = new VehicleDTO((string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 100, '30', (new LocationViewDTOTransformer())->fromLocation($this->location('База')), 'АИ-95', routeStartDate: $date);
        $mapper = new WaybillFormMapper();
        self::assertSame('2026-01-30', $mapper->createInput($vehicle)['predecessorDate']);

        $waybill = $this->draft();
        $previous = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, $date, new Destination($this->location('Другая база'), 5), RouteLogOrigin::Manual);
        self::assertSame('2026-01-30', $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1, $previous))['predecessorDate']);
        self::assertSame('2026-01-30 18:00:00.123456+03:00', $previous->date->format('Y-m-d H:i:s.uP'));
    }

    public function test_blank_trip_has_no_destination_on_create_and_edit(): void
    {
        $vehicle = new VehicleDTO((string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 100, '30', (new LocationViewDTOTransformer())->fromLocation($this->location('База')), 'АИ-95');
        $mapper = new WaybillFormMapper();
        $blank = $mapper->blankTrip();

        foreach (['locationId', 'country', 'city', 'cityType', 'street', 'house', 'enterprise'] as $field) {
            self::assertSame('', $blank[$field], $field);
        }
        self::assertSame($blank, $mapper->createInput($vehicle)['blankTrip']);
        self::assertSame($blank, $mapper->input((new WaybillDTOTransformer())->fromWaybill($this->draft(), 1))['blankTrip']);
    }

    public function test_trip_structured_address_and_coordinates_survive_mapping(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [array_replace($mapper->blankTrip(), [
            'date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city',
            'streetType' => 'lane', 'street' => 'Лесной', 'house' => '1', 'latitude' => '0', 'longitude' => '0',
        ])];

        $location = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;
        self::assertSame('lane', $location->streetType?->value);
        self::assertSame(0.0, $location->latitude);
        self::assertSame(0.0, $location->longitude);
        self::assertSame('lane', $mapper->submittedValues($input)[1]['fields']['Тип улицы']);
    }

    public function test_posted_addresses_are_rebuilt_without_trusting_display_text_or_invalid_coordinates(): void
    {
        $mapper = new WaybillFormMapper();
        $input = [];
        $posted = [
            'from' => '', 'to' => '', 'odometerEnd' => '', 'fuelRemaining' => '', 'version' => '1',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [
                ['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'streetType' => 'lane', 'street' => 'Лесной', 'house' => '1', 'enterprise' => 'Склад', 'latitude' => 'не число', 'address' => 'подмена'],
                ['country' => 'Россия', 'city' => 'Омск', 'cityType' => 'invalid', 'streetType' => 'street', 'street' => 'Мира', 'house' => '', 'address' => 'подмена'],
                ['streetType' => 'street'],
                ['country' => 'Россия', 'city' => 'Омск', 'street' => 'Мира', 'house' => '1'],
                ['country' => 'Россия', 'city' => 'Омск', 'cityType' => 'city', 'streetType' => 'invalid', 'street' => 'Мира', 'house' => '2'],
            ],
        ];
        $mapper->postedInput($posted, $input);
        self::assertArrayNotHasKey('address', $input['trips'][0]);
        $input = $mapper->hydrateLinkedTripViews($input, []);

        self::assertSame('Россия, г. Москва, пер. Лесной, д. 1', $input['trips'][0]['address']);
        self::assertSame('не число', $input['trips'][0]['latitude']);
        self::assertSame('Склад', $input['trips'][0]['enterprise']);
        self::assertSame('', $input['trips'][1]['address']);
        self::assertSame('invalid', $input['trips'][1]['cityType']);
        self::assertSame('street', $input['trips'][1]['streetType']);
        self::assertSame('Мира', $input['trips'][1]['street']);
        self::assertSame('', $input['trips'][2]['address']);
        self::assertSame('Россия, Омск, Мира, 1', $input['trips'][3]['address']);
        self::assertSame('', $input['trips'][4]['address']);
        self::assertSame('invalid', $input['trips'][4]['streetType']);
        self::assertSame('2', $input['trips'][4]['house']);
    }

    public function test_reference_address_comes_from_dto_and_modified_fields_are_not_overwritten(): void
    {
        $mapper = new WaybillFormMapper();
        $id = (string) Uuid::v7();
        $location = (new LocationViewDTOTransformer())->fromLocation(new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', id: Uuid::fromString($id)));
        $input = ['trips' => [
            ['linked' => '1', 'locationId' => $id],
            ['linked' => '1', 'locationId' => $id, 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Новая', 'house' => ''],
            ['linked' => '1', 'locationId' => $id, 'streetType' => 'invalid'],
        ]];

        $rows = $mapper->hydrateLinkedTripViews($input, [$id => $location])['trips'];
        self::assertSame($location->address, $rows[0]['address']);
        self::assertSame('Лесная', $rows[0]['street']);
        self::assertSame('Россия, г. Москва, Новая', $rows[1]['address']);
        self::assertSame('Новая', $rows[1]['street']);
        self::assertSame('', $rows[1]['house']);
        self::assertSame('', $rows[2]['address']);
        self::assertSame('invalid', $rows[2]['streetType']);
        self::assertArrayNotHasKey('country', $rows[2]);
    }

    public function test_route_preview_preserves_structured_address_and_original_fields(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $location = (new LocationFormMapper())->fromArray([
            'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'streetType' => 'lane',
            'street' => 'Лесной', 'house' => '1', 'latitude' => '0', 'longitude' => '0',
        ]);
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Automatic);
        $route = new Route($waybill->vehicle(), $trip, $trip);
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));

        $row = $mapper->withRoutePreview($input, $this->preview($route))['trips'][0];
        self::assertSame($location->toString(), $row['address']);
        self::assertStringContainsString('|lane|', $row['seenAddress']);
        self::assertSame('lane', $row['streetType']);
        self::assertSame('lane', $row['originalStreetType']);
        self::assertSame('0', $row['latitude']);
        self::assertSame('0', $row['longitude']);
        self::assertSame('0', $row['originalLatitude']);
        self::assertSame('0', $row['originalLongitude']);
        $input['trips'] = [$row];
        $mapped = $this->values($mapper, $waybill, $input)->trips[0];
        self::assertSame('lane', $mapped->destination->location->streetType?->value);
        self::assertSame(0.0, $mapped->destination->location->latitude);
    }

    public function test_preview_uses_current_coordinates_for_each_linked_row(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.0, longitude: 37.0, id: Uuid::v7());
        $first = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Manual);
        $return = new RouteLog(Uuid::v7(), $waybill->vehicle(), $first, new \DateTimeImmutable('2026-01-10'), new Destination($waybill->vehicle()->currentLocation(), 5), RouteLogOrigin::Manual);
        $second = new RouteLog(Uuid::v7(), $waybill->vehicle(), $return, new \DateTimeImmutable('2026-01-11'), new Destination($location, 5), RouteLogOrigin::Manual);
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [
            array_replace($mapper->blankTrip(), ['locationId' => (string) $location->id, 'linked' => '1', 'locationProof' => 'first', 'coordinateOriginal' => 'first snapshot', 'latitude' => '1', 'longitude' => '2']),
            array_replace($mapper->blankTrip(), ['locationId' => (string) $location->id, 'linked' => '1', 'locationProof' => '', 'coordinateOriginal' => 'second snapshot', 'latitude' => '55', 'longitude' => '37']),
        ];

        $route = new Route($waybill->vehicle(), $first, $second);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $input = $mapper->withRoutePreview($input, $this->preview($route));
            $rows = [$input['trips'][0], $input['trips'][2]];
            self::assertSame(['first', ''], array_column($rows, 'locationProof'));
            self::assertArrayNotHasKey('coordinateOriginal', $rows[0]);
            self::assertSame(['55', '55'], array_column($rows, 'latitude'));
            self::assertSame(['', ''], array_column($rows, 'id'));
        }
    }

    public function test_legacy_linked_trip_omitting_coordinates_does_not_request_an_update(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => (string) Uuid::v7(), 'linked' => '1']];

        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
    }

    public function test_linked_trip_with_disabled_address_fields_remains_a_reference(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $id = Uuid::v7();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => (string) $id, 'linked' => '1', 'seenAddress' => 'Россия|Москва|city||Лесная|1|']];

        $location = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;

        self::assertTrue($location->isReference());
        self::assertSame((string) $id, (string) $location->id);
    }

    public function test_changed_submitted_address_with_old_link_is_a_new_manual_address(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => (string) Uuid::v7(), 'linked' => '1', 'seenAddress' => 'Россия|Москва|city||Старая|1|', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Новая', 'house' => '1', 'latitude' => '0', 'longitude' => '0']];

        $location = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;

        self::assertFalse($location->isReference());
        self::assertNull($location->id);
        self::assertSame('Новая', $location->street);
        self::assertSame(0.0, $location->latitude);
        self::assertSame(0.0, $location->longitude);
    }

    public function test_preview_preserves_legacy_omitted_coordinates_across_repeated_fills(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.0, longitude: 37.0, id: Uuid::v7());
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Manual);
        $route = new Route($waybill->vehicle(), $trip, $trip);
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [['id' => (string) $trip->id, 'locationId' => (string) $location->id, 'linked' => '1', 'locationProof' => 'old', 'coordinateOriginal' => '']];

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $input = $mapper->withRoutePreview($input, $this->preview($route));
            self::assertArrayNotHasKey('coordinatesOmitted', $input['trips'][0]);
            self::assertSame('55', $input['trips'][0]['latitude']);
            self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
        }
        $input['trips'][0]['editCoordinates'] = '1';
        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
    }

    public function test_preview_automatic_trip_uses_actual_location(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 1.0, longitude: 2.0, id: Uuid::v7());
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Automatic);
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [array_replace($mapper->blankTrip(), [
            'id' => (string) Uuid::v7(), 'locationId' => (string) $location->id, 'linked' => '1',
            'locationProof' => 'old-proof', 'latitude' => '1', 'longitude' => '2',
        ])];
        $rows = $mapper->withRoutePreview($input, $this->preview(new Route($waybill->vehicle(), $trip, $trip)))['trips'];
        self::assertNull($rows[0]['locationProof']);
        self::assertSame('1', $rows[0]['latitude']);
        self::assertSame((string) $location->id, $rows[0]['locationId']);
    }

    public function test_linked_trip_with_only_one_coordinate_field_remains_a_reference(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => (string) Uuid::v7(), 'linked' => '1', 'latitude' => '']];

        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
    }

    public function test_legacy_omitted_coordinates_remain_unchanged_after_rerender(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [['date' => '2026-01-10', 'distance' => '5', 'locationId' => (string) Uuid::v7(), 'linked' => '1', 'latitude' => '', 'longitude' => '', 'coordinatesOmitted' => '1']];

        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
        $input['trips'][0]['editCoordinates'] = '1';
        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
        $input['trips'][0]['editCoordinates'] = '';
        $input['trips'][0]['latitude'] = '0';
        $input['trips'][0]['longitude'] = '0';
        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
    }

    public function test_round_trip_normalizes_period_and_trip_calendar_day(): void
    {
        $waybill = $this->draft();
        $date = new \DateTimeImmutable('2026-01-10 12:00:00.123456', new \DateTimeZone('Europe/Berlin'));
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, $date, new Destination($this->location('Москва'), 5, 'Склад'), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $waybill->vehicle()->changeType(VehicleType::Truck);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        self::assertSame('Модель', $input['vehicleModel']);
        self::assertSame('Грузовой', $input['vehicleType']);
        self::assertSame('a123bc77', $input['vehicleRegistrationNumber']);
        self::assertArrayNotHasKey('vehicleLabel', $input);

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertSame('2026-01-01 00:00:00.000000', $values->period->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-31 23:59:59.999999', $values->period->to()->format('Y-m-d H:i:s.u'));
        self::assertNull($values->fuel);
        self::assertSame(105, $command->input->odometerEnd);
        self::assertTrue($command->input->routePresent);
        self::assertCount(1, $values->trips);
        self::assertSame((string) $trip->id, (string) $values->trips[0]->id);
        self::assertSame('2026-01-10 00:00:00.000000', $values->trips[0]->date->format('Y-m-d H:i:s.u'));
        self::assertSame('Склад', $values->trips[0]->destination->enterprise);
        self::assertSame(5, $values->trips[0]->destination->distance);
    }

    public function test_explicit_trip_datetime_is_accepted_as_calendar_day(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'] = [array_merge($mapper->blankTrip(), ['date' => '2026-01-10T12:00:00', 'distance' => '5', 'country' => 'Россия', 'city' => 'Москва'])];

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertSame('2026-01-10 00:00:00', $values->trips[0]->date->format('Y-m-d H:i:s'));
    }

    public function test_linked_trip_is_a_catalog_reference_and_manual_address_change_creates_a_new_point(): void
    {
        $waybill = $this->draft();
        $locationId = Uuid::v7();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.7, longitude: 37.6, id: $locationId);
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        self::assertSame($location->toString(), $input['trips'][0]['address']);
        $input['trips'][0]['latitude'] = '1';
        $input['trips'][0]['longitude'] = '2';

        // Связанная точка передаётся ссылкой: адрес и координаты берутся из справочника.
        $reference = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;
        self::assertTrue($reference->isReference());
        self::assertSame((string) $locationId, (string) $reference->id);

        $input['trips'][0]['house'] = '2';
        $changed = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;
        self::assertFalse($changed->isReference());
        self::assertNull($changed->id);
        self::assertSame('2', $changed->house);

        $input['trips'][0]['house'] = '1';
        $anotherId = Uuid::v7();
        $input['trips'][0]['locationId'] = (string) $anotherId;
        $resolved = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;
        self::assertTrue($resolved->isReference());
        self::assertSame((string) $anotherId, (string) $resolved->id);
    }

    public function test_legacy_seen_address_preserves_reference_only_for_unchanged_address(): void
    {
        $waybill = $this->draft();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', id: Uuid::v7());
        $waybill->setTrips(new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Manual));
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'][0]['seenAddress'] = 'Россия|Москва|city|Лесная|1|';
        unset($input['trips'][0]['streetType'], $input['trips'][0]['latitude'], $input['trips'][0]['longitude']);

        $reference = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;
        self::assertTrue($reference->isReference());
        self::assertSame((string) $location->id, (string) $reference->id);

        foreach (['country' => 'Беларусь', 'city' => 'Казань', 'cityType' => '', 'street' => 'Новая', 'house' => '2', 'enterprise' => 'Склад'] as $field => $value) {
            $edited = $input;
            $edited['trips'][0][$field] = $value;
            $changed = $this->values($mapper, $waybill, $edited)->trips[0]->destination->location;
            self::assertFalse($changed->isReference(), $field);
            self::assertNull($changed->id, $field);
        }

        $input['trips'][0]['streetType'] = 'lane';
        $changed = $this->values($mapper, $waybill, $input)->trips[0]->destination->location;
        self::assertFalse($changed->isReference());
        self::assertNull($changed->id);
    }

    public function test_linked_trip_does_not_pass_coordinate_edits_or_proof(): void
    {
        $waybill = $this->draft();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.7, longitude: 37.6, id: Uuid::v7());
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'][0]['locationProof'] = 'signed-snapshot';
        $input['trips'][0]['latitude'] = '0';
        $input['trips'][0]['longitude'] = '0';

        $mapped = $this->values($mapper, $waybill, $input)->trips[0];
        self::assertTrue($mapped->destination->location->isReference());
        self::assertSame((string) $location->id, (string) $mapped->destination->location->id);

        $input['trips'][0]['latitude'] = '';
        $input['trips'][0]['longitude'] = '';
        $cleared = $this->values($mapper, $waybill, $input)->trips[0];
        self::assertTrue($cleared->destination->location->isReference());

        unset($input['trips'][0]['latitude'], $input['trips'][0]['longitude']);
        self::assertTrue($this->values($mapper, $waybill, $input)->trips[0]->destination->location->isReference());
    }

    public function test_linked_trip_rejects_half_of_a_coordinate_pair(): void
    {
        $waybill = $this->draft();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', id: Uuid::v7());
        $waybill->setTrips(new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 5), RouteLogOrigin::Manual));
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'][0]['latitude'] = '1';
        $input['trips'][0]['longitude'] = '';

        $this->expectException(AppException::class);
        $this->values($mapper, $waybill, $input);
    }

    public function test_blank_remaining_is_mapped_without_rounding_initial_balance(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['refuelings'] = [['id' => '', 'date' => '2026-01-10', 'fuelType' => 'АИ-95', 'quantity' => '3.50000000000000000001']];

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertNull($values->fuel);
        self::assertSame('30.00000000000000000001', (string) $waybill->fuelStart());
        self::assertNotNull($values->refuelings);
        self::assertSame('2026-01-10 00:00:00.000000', $values->refuelings->items[0]->date->format('Y-m-d H:i:s.u'));
        self::assertSame('3.50000000000000000001', (string) $values->refuelings->items[0]->quantity);
    }

    public function test_refueling_round_trip_preserves_id_timezone_microseconds_and_quantity(): void
    {
        $waybill = $this->draft();
        $date = new \DateTimeImmutable('2026-01-10 12:00:00.123456', new \DateTimeZone('Europe/Berlin'));
        $operation = new FuelOperation(Uuid::v7(), $waybill->vehicle(), $date, FuelType::Ai95, BigDecimal::of('0.123456789012345678901'), FuelOperationType::Refueling);
        $waybill->reviseDraftWithRefuelingOperations($waybill->period(), null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, new RefuelingOperations($operation));
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['refuelings'][0]['date'] = '2026-01-10';

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertNotNull($values->refuelings);
        self::assertSame((string) $operation->id, (string) $values->refuelings->items[0]->id);
        self::assertSame($date, $values->refuelings->items[0]->date);
        self::assertSame('0.123456789012345678901', (string) $values->refuelings->items[0]->quantity);
    }

    public function test_unchanged_period_dates_cover_full_days_in_original_timezone(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();

        $command = $mapper->updateCommand((string) $waybill->getId(), $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1)));
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertSame('2026-01-01 00:00:00.000000', $values->period->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-31 23:59:59.999999', $values->period->to()->format('Y-m-d H:i:s.u'));
        self::assertSame('Europe/Berlin', $values->period->from()->getTimezone()->getName());
        self::assertSame('Europe/Berlin', $values->period->to()->getTimezone()->getName());
    }

    public function test_changed_period_dates_cover_whole_days(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['from'] = '2026-02-01';
        $input['to'] = '2026-02-28';

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertSame('2026-02-01 00:00:00.000000', $values->period->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-02-28 23:59:59.999999', $values->period->to()->format('Y-m-d H:i:s.u'));
    }

    public function test_absence_round_trip_covers_full_days_in_original_timezone(): void
    {
        $waybill = $this->draft();
        $from = new \DateTimeImmutable('2026-01-10 08:00:00.987654', new \DateTimeZone('Europe/Berlin'));
        $to = new \DateTimeImmutable('2026-01-11 18:00:00.123456', new \DateTimeZone('Europe/Berlin'));
        $waybill->reviseDraft($waybill->period(), null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, WaybillPeriod::fromDates($from, $to));
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        self::assertSame([['from' => '2026-01-10', 'to' => '2026-01-11']], $input['absences']);

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertCount(1, $values->absences);
        self::assertSame('2026-01-10 00:00:00.000000', $values->absences[0]->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-11 23:59:59.999999', $values->absences[0]->to()->format('Y-m-d H:i:s.u'));
        self::assertSame('Europe/Berlin', $values->absences[0]->from()->getTimezone()->getName());
        self::assertSame('Europe/Berlin', $values->absences[0]->to()->getTimezone()->getName());

        $input['absences'][0]['from'] = '2026-01-10T08:00';
        $input['absences'][0]['to'] = '2026-01-11T18:00';

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertCount(1, $values->absences);
        self::assertSame('2026-01-10 00:00:00.000000', $values->absences[0]->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-11 23:59:59.999999', $values->absences[0]->to()->format('Y-m-d H:i:s.u'));
    }

    public function test_new_and_changed_absences_cover_the_entire_final_day(): void
    {
        $waybill = $this->draft();
        $original = WaybillPeriod::fromDates(
            new \DateTimeImmutable('2026-01-10 08:00:00.987654', new \DateTimeZone('Europe/Berlin')),
            new \DateTimeImmutable('2026-01-11 18:00:00.123456', new \DateTimeZone('Europe/Berlin')),
        );
        $waybill->reviseDraft($waybill->period(), null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, $original);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['absences'] = [
            ['from' => '2026-01-10', 'to' => '2026-01-12'],
            ['from' => '2026-01-15', 'to' => '2026-01-15'],
        ];

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertSame('2026-01-10 00:00:00.000000', $values->absences[0]->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-12 23:59:59.999999', $values->absences[0]->to()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-15 00:00:00.000000', $values->absences[1]->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-15 23:59:59.999999', $values->absences[1]->to()->format('Y-m-d H:i:s.u'));
    }

    public function test_new_absences_reject_time_instead_of_ignoring_it(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['absences'] = [['from' => '2026-01-10T08:00', 'to' => '2026-01-11T18:00']];

        $this->expectException(AppException::class);
        $this->values($mapper, $waybill, $input);
    }

    public function test_removing_an_absence_preserves_remaining_timezone_and_normalizes_boundaries(): void
    {
        $waybill = $this->draft();
        $first = WaybillPeriod::fromDates(
            new \DateTimeImmutable('2026-01-05 08:00:00.987654', new \DateTimeZone('Europe/Berlin')),
            new \DateTimeImmutable('2026-01-06 09:00:00.987654', new \DateTimeZone('Europe/Berlin')),
        );
        $from = new \DateTimeImmutable('2026-01-10 12:00:00.123456', new \DateTimeZone('Europe/Moscow'));
        $to = new \DateTimeImmutable('2026-01-11 13:00:00.123456', new \DateTimeZone('Europe/Moscow'));
        $second = WaybillPeriod::fromDates($from, $to);
        $waybill->reviseDraft($waybill->period(), null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, $first, $second);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        unset($input['absences'][0]);
        $input['absences'] = array_values($input['absences']);

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertCount(1, $values->absences);
        self::assertSame('2026-01-10 00:00:00.000000', $values->absences[0]->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-01-11 23:59:59.999999', $values->absences[0]->to()->format('Y-m-d H:i:s.u'));
        self::assertSame('Europe/Moscow', $values->absences[0]->from()->getTimezone()->getName());
        self::assertSame('Europe/Moscow', $values->absences[0]->to()->getTimezone()->getName());
    }

    public function test_number_is_mapped_and_blank_create_number_uses_automatic_allocation(): void
    {
        $vehicle = new VehicleDTO((string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 100, '30', (new LocationViewDTOTransformer())->fromLocation($this->location('База')), 'АИ-95', suggestedWaybillNumber: 42);
        $mapper = new WaybillFormMapper();
        $exhausted = new VehicleDTO($vehicle->id, $vehicle->model, $vehicle->registrationNumber, $vehicle->fuelTypes, null, 100, '30', $vehicle->currentLocation, 'АИ-95', suggestedWaybillNumber: Waybill::MAX_NUMBER + 1);
        $exhaustedInput = $mapper->createInput($exhausted);
        self::assertSame('', $exhaustedInput['number']);
        self::assertNull($exhaustedInput['suggestedNumber']);
        self::assertTrue($exhaustedInput['numberSequenceExhausted']);
        $input = $mapper->createInput($vehicle);
        $input['from'] = '2026-01-01';
        $input['to'] = '2026-01-31';
        $input['fuelRemaining'] = '30';
        self::assertNull($mapper->createCommand($vehicle->id, $input)->input->number);
        unset($input['number']);
        self::assertNull($mapper->createCommand($vehicle->id, $input)->input->number);
        $input['number'] = '42';
        self::assertSame(42, $mapper->createCommand($vehicle->id, $input)->input->number);

        $waybill = $this->draft();
        $edit = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        self::assertSame('1', $edit['number']);
        $edit['number'] = '7';
        self::assertSame(7, $mapper->updateCommand((string) $waybill->getId(), $edit)->input->number);
        $edit['number'] = '';
        self::assertNull($mapper->updateCommand((string) $waybill->getId(), $edit)->input->number);
        unset($edit['number']);
        self::assertNull($mapper->updateCommand((string) $waybill->getId(), $edit)->input->number);
        self::assertSame(1, $waybill->getNumber());
    }

    public function test_number_integer_format_and_php_overflow_are_structural_but_range_is_left_to_domain(): void
    {
        $vehicle = new VehicleDTO((string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 100, '30', (new LocationViewDTOTransformer())->fromLocation($this->location('База')), 'АИ-95');
        $mapper = new WaybillFormMapper();
        $input = $mapper->createInput($vehicle);
        $input['from'] = '2026-01-01';
        $input['to'] = '2026-01-31';
        $waybill = $this->draft();
        $edit = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));

        foreach (['0' => 0, '-1' => -1, '2147483647' => Waybill::MAX_NUMBER, '2147483648' => Waybill::MAX_NUMBER + 1, '00042' => 42, '+7' => 7, (string) PHP_INT_MAX => PHP_INT_MAX, (string) PHP_INT_MIN => PHP_INT_MIN] as $raw => $expected) {
            $input['number'] = (string) $raw;
            $edit['number'] = (string) $raw;
            self::assertSame($expected, $mapper->createCommand($vehicle->id, $input)->input->number);
            self::assertSame($expected, $mapper->updateCommand((string) $waybill->getId(), $edit)->input->number);
        }

        foreach (['1e', ' ', ' 1', '1 ', '1.5', 'abc', '+', str_repeat('9', 1000), '-'.str_repeat('9', 1000)] as $invalid) {
            $input['number'] = $invalid;
            $edit['number'] = $invalid;
            foreach ([fn () => $mapper->createCommand($vehicle->id, $input), fn () => $mapper->updateCommand((string) $waybill->getId(), $edit)] as $map) {
                try {
                    $map();
                    self::fail('Некорректное целое или переполнение должны быть отклонены.');
                } catch (AppException $exception) {
                    self::assertMatchesRegularExpression('/номер путевого листа/iu', $exception->getMessage());
                }
            }
        }
    }

    public function test_route_preview_preserves_the_literal_number_and_suggestion(): void
    {
        $vehicle = new VehicleDTO((string) Uuid::v7(), 'Модель', 'A123BC77', ['АИ-95'], null, 100, '30', (new LocationViewDTOTransformer())->fromLocation($this->location('База')), 'АИ-95', suggestedWaybillNumber: 42);
        $mapper = new WaybillFormMapper();
        $route = new Route($this->draft()->vehicle());

        foreach (['', '42', '1e', '0', ' ', str_repeat('9', 1000)] as $number) {
            $input = $mapper->createInput($vehicle);
            $input['number'] = $number;
            $preview = $mapper->withRoutePreview($input, $this->preview($route));
            self::assertSame($number, $preview['number']);
            self::assertSame(42, $preview['suggestedNumber']);
        }
    }

    public function test_blank_fuel_input_is_mapped_to_null_for_domain_validation(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();

        $fuel = $this->values($mapper, $waybill, $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1)))->fuel;

        self::assertNull($fuel);
    }

    public function test_empty_refueling_list_means_zero(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['fuelRemaining'] = '30';

        $fuel = $this->values($mapper, $waybill, $input)->fuel;

        self::assertNotNull($fuel);
        self::assertNotNull($fuel->refuelingsOrNull());
        self::assertSame(0, $fuel->refuelings()->total());
    }

    public function test_update_preserves_legacy_refuelings(): void
    {
        $waybill = $this->draft();
        $legacy = new Refuelings(new PositiveNumber(20));
        $waybill->reviseDraft($waybill->period(), null, new Fuel('30.00000000000000000001', 30, $legacy, 'АИ-95'), null);
        $mapper = new WaybillFormMapper();

        $command = $mapper->updateCommand((string) $waybill->getId(), $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1)));
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertNotNull($values->fuel);
        self::assertSame($legacy, $values->fuel->refuelingsOrNull());
    }

    public function test_unrepresentable_entered_fuel_is_rejected_instead_of_rounded(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['fuelRemaining'] = '0.123456789012345678901';

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('без потери данных');
        $this->values($mapper, $waybill, $input);
    }

    public function test_absence_input_rejects_an_existing_trip_without_changing_the_draft(): void
    {
        $waybill = $this->draft();
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, new \DateTimeImmutable('2026-01-10 00:00', new \DateTimeZone('Europe/Berlin')), new Destination($this->location('Москва'), 5), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $waybill->reviseDraft($waybill->period(), 105, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), $waybill->route());
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['absences'] = [['from' => '2026-01-10', 'to' => '2026-01-10']];
        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);
        $repository = $this->createStub(WaybillRepositoryInterface::class);
        $repository->method('hasExistingTripIds')->willReturn(false);
        $route = (new WaybillRouteBuilder($repository))->build($waybill, $waybill->period(), null, true, ...$values->trips);

        try {
            $waybill->reviseDraft($values->period, $command->input->odometerEnd, $values->fuel, $route, ...$values->absences);
            self::fail('Поездка в отображаемый день отсутствия должна быть отклонена.');
        } catch (AppException $exception) {
            self::assertSame('Поездка попадает в период без поездок.', $exception->getMessage());
        }
        self::assertSame([], $waybill->absences());
        self::assertSame([$trip], $waybill->trips());
    }

    public function test_normalized_absence_rejects_an_existing_refueling_without_changing_the_draft(): void
    {
        $waybill = $this->draft();
        $absence = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-10 12:00', new \DateTimeZone('Europe/Berlin')), new \DateTimeImmutable('2026-01-10 14:00', new \DateTimeZone('Europe/Berlin')));
        $operation = new FuelOperation(Uuid::v7(), $waybill->vehicle(), new \DateTimeImmutable('2026-01-10 00:00', new \DateTimeZone('Europe/Berlin')), FuelType::Ai95, BigDecimal::of('3'), FuelOperationType::Refueling);
        $fuel = new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95');
        $waybill->reviseDraftWithRefuelingOperations($waybill->period(), 100, $fuel, null, new RefuelingOperations($operation), $absence);
        $mapper = new WaybillFormMapper();
        $command = $mapper->updateCommand((string) $waybill->getId(), $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1)));
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        try {
            $waybill->reviseDraftWithRefuelingOperations($values->period, $command->input->odometerEnd, $values->fuel, null, $waybill->refuelingOperations(), ...$values->absences);
            self::fail('Заправка в отображаемый день отсутствия должна быть отклонена.');
        } catch (AppException $exception) {
            self::assertSame('Заправка попадает в период без поездок.', $exception->getMessage());
        }
        self::assertSame('12:00', $waybill->absences()[0]->from()->format('H:i'));
        self::assertSame('14:00', $waybill->absences()[0]->to()->format('H:i'));
    }

    public function test_destination_selection_defaults_to_all_for_old_client(): void
    {
        $mapper = new WaybillFormMapper();

        self::assertNull($mapper->destinationSelection([]));
        self::assertNull($mapper->destinationSelection(['destinationSelectionSubmitted' => '']));
    }

    public function test_destination_selection_uses_stable_ids_in_compact_and_fallback_formats(): void
    {
        $mapper = new WaybillFormMapper();
        $id = '018f0000-0000-7000-8000-000000000001';
        $compact = ['destinationSelectionSubmitted' => '1', 'destinationSelectionFormat' => 'compact', 'destinationSelectionMode' => 'include', 'destinationSelection' => json_encode([$id])];
        $fallback = ['destinationSelectionSubmitted' => '1', 'destinationSelectionFormat' => 'fallback', 'destinationFallbackMode' => 'exclude', 'destinationFallback' => [$id]];
        self::assertSame(['mode' => 'include', 'ids' => [$id]], $mapper->destinationSelection($compact));
        self::assertSame(['mode' => 'exclude', 'ids' => [$id]], $mapper->destinationSelection($fallback));
        self::assertSame(['mode' => 'include', 'ids' => []], $mapper->destinationSelection(array_replace($fallback, ['destinationFallbackMode' => 'none'])));
        self::assertSame(['mode' => 'all', 'ids' => []], $mapper->destinationSelection(array_replace($fallback, ['destinationFallbackMode' => 'all', 'destinationFallback' => ['']])));
    }

    public function test_destination_selection_for_render_preserves_modes_and_reports_errors(): void
    {
        $mapper = new WaybillFormMapper();
        $first = '018f0000-0000-7000-8000-000000000001';
        $second = '018f0000-0000-7000-8000-000000000002';
        self::assertSame([null, 'all', '[]', null], $mapper->destinationSelectionForRender([], [$first, $second]));

        $input = ['destinationSelectionSubmitted' => '1', 'destinationSelectionFormat' => 'compact', 'destinationSelectionMode' => 'include', 'destinationSelection' => json_encode([$second])];
        self::assertSame([[$second], 'include', json_encode([$second]), null], $mapper->destinationSelectionForRender($input, [$first, $second]));
        $input['destinationSelectionMode'] = 'exclude';
        self::assertSame([[$first], 'exclude', json_encode([$second]), null], $mapper->destinationSelectionForRender($input, [$first, $second]));
        $input['destinationSelection'] = 'invalid';
        [$selected, $mode, $json, $error] = $mapper->destinationSelectionForRender($input, [$first]);
        self::assertSame([], $selected);
        self::assertSame('', $mode);
        self::assertSame('[]', $json);
        self::assertSame('Некорректный выбор направлений.', $error);
        self::assertSame('Некорректный выбор направлений. Ошибка формы.', $mapper->mergeFormErrors('Ошибка формы.', $error));
    }

    public function test_destination_selection_rejects_indexes_missing_ids_and_duplicates(): void
    {
        $mapper = new WaybillFormMapper();
        $id = '018f0000-0000-7000-8000-000000000001';
        $base = ['destinationSelectionSubmitted' => '1', 'destinationSelectionFormat' => 'compact', 'destinationSelectionMode' => 'include'];
        foreach (['[1]', '["0"]', '[""]', json_encode([$id, strtoupper($id)]), '{}', '[null]'] as $json) {
            try {
                $mapper->destinationSelection($base + ['destinationSelection' => $json]);
                self::fail('Некорректный выбор должен быть отклонён.');
            } catch (AppException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_destination_selection_rejects_mixed_missing_and_unknown_formats(): void
    {
        $mapper = new WaybillFormMapper();
        $rejected = 0;
        foreach ([
            $this->selection(['destinationSelectionFormat' => '']),
            $this->selection(['destinationSelectionFormat' => 'unknown']),
            $this->selection(['destinationFallbackMode' => 'all']),
            $this->selection(['destinationSelectionFormat' => 'fallback', 'destinationFallbackMode' => 'all']),
            ['destinationSelectionSubmitted' => '1', 'destinationSelectionFormat' => 'fallback', 'destinationSnapshotSignature' => 'sig'],
            ['destinationSelectionSubmitted' => '1', 'destinationSelectionFormat' => 'compact', 'destinationSnapshotSignature' => 'sig'],
            ['destinationSelectionFormat' => 'fallback'],
        ] as $input) {
            try {
                $mapper->destinationSelection($input);
            } catch (AppException) {
                ++$rejected;
            }
        }

        self::assertSame(7, $rejected);
    }

    public function test_save_commands_ignore_destination_selection_fields(): void
    {
        $waybill = $this->draft();
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['destinationSelectionSubmitted'] = '1';
        $input['destinationSelectionMode'] = 'include';
        $input['destinationSelection'] = '[0]';
        $input['destinationSnapshotSignature'] = 'ignored';

        $command = $mapper->updateCommand((string) $waybill->getId(), $input);
        $values = (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);

        self::assertSame('2026-01-01 00:00:00.000000', $values->period->from()->format('Y-m-d H:i:s.u'));
    }

    /** @param array<string, mixed> $overrides
     *  @return array<string, mixed> */
    private function selection(array $overrides = []): array
    {
        return array_merge([
            'destinationSelectionSubmitted' => '1',
            'destinationSelectionFormat' => 'compact',
            'destinationSelectionMode' => 'include',
            'destinationSelection' => '[0,2]',
            'destinationSnapshotSignature' => 'sig',
        ], $overrides);
    }

    /** @param array<string, mixed> $input */
    private function values(WaybillFormMapper $mapper, Waybill $waybill, array $input): WaybillValues
    {
        $command = $mapper->updateCommand((string) $waybill->getId(), $input);

        return (new WaybillValuesBuilder())->buildForUpdate($command->input, $waybill);
    }

    private function location(string $city): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), 'Транспортная', '1');
    }

    private function draft(): Waybill
    {
        $base = $this->location('База');
        $driver = new DriverProfile(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $catalogBase = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $driver->changeBase($catalogBase);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $catalogBase, 100, BigDecimal::of('30.00000000000000000001'));
        $vehicle->enter($driver);
        $from = new \DateTimeImmutable('2026-01-01 08:00:00.987654', new \DateTimeZone('Europe/Berlin'));
        $to = new \DateTimeImmutable('2026-01-31 18:00:00.123456', new \DateTimeZone('Europe/Berlin'));

        return Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval($from, $to));
    }
}
