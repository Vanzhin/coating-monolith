<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\WaybillDTOTransformer;
use App\Waybills\Application\Service\WaybillValuesBuilder;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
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
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillInputMapper;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillInputMapperTest extends TestCase
{
    public function test_update_preserves_existing_fuel_and_periods_like_the_old_mapper(): void
    {
        $waybill = $this->draft();
        $absence = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-10 08:00:00.123456 Europe/Berlin'), new \DateTimeImmutable('2026-01-11 18:00:00.123456 Europe/Berlin'));
        $legacy = new Refuelings(new \App\Shared\Domain\Aggregate\ValueObject\PositiveNumber(4));
        $waybill->reviseDraft($waybill->period(), null, new Fuel('30.00000000000000000001', 20, $legacy, 'АИ-95'), null, $absence);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['fuelRemaining'] = '';
        $input['absences'] = [['from' => '2026-01-10T08:00', 'to' => '2026-01-11T18:00']];

        $values = (new WaybillValuesBuilder())->buildForUpdate((new WaybillInputMapper())->mapForUpdate($input), $waybill);
        self::assertSame('30.00000000000000000001', $values->fuel->initial());
        self::assertNull($values->fuel->remainingOrNull());
        self::assertSame($legacy, $values->fuel->refuelingsOrNull());
        self::assertSame('2026-01-01 00:00:00.000000', $values->period->from()->format('Y-m-d H:i:s.u'));
        self::assertSame('Europe/Berlin', $values->period->to()->getTimezone()->getName());
        self::assertSame('2026-01-11 23:59:59.999999', $values->absences[0]->to()->format('Y-m-d H:i:s.u'));
        self::assertSame('Europe/Berlin', $values->absences[0]->from()->getTimezone()->getName());

        $input['fuelRemaining'] = '15';
        $values = (new WaybillValuesBuilder())->buildForUpdate((new WaybillInputMapper())->mapForUpdate($input), $waybill);
        self::assertSame(15.0, $values->fuel->remaining());
        self::assertSame($legacy, $values->fuel->refuelingsOrNull());
    }

    public function test_update_restores_operation_date_and_rejects_new_absence_with_time(): void
    {
        $waybill = $this->draft();
        $date = new \DateTimeImmutable('2026-01-10 12:00:00.123456 Europe/Berlin');
        $operation = new FuelOperation(Uuid::v7(), $waybill->vehicle(), $date, FuelType::Ai95, BigDecimal::of('3.5'), FuelOperationType::Refueling);
        $waybill->reviseDraftWithRefuelingOperations($waybill->period(), null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, new RefuelingOperations($operation));
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['refuelings'][0]['date'] = '2026-01-10';
        $builder = new WaybillValuesBuilder();
        $inputMapper = new WaybillInputMapper();
        $values = $builder->buildForUpdate($inputMapper->mapForUpdate($input), $waybill);
        self::assertSame($date, $values->refuelings->items[0]->date);

        $input['absences'] = [['from' => '2026-01-12T08:00', 'to' => '2026-01-13T18:00']];
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Укажите корректную дату периода.');
        $builder->buildForUpdate($inputMapper->mapForUpdate($input), $waybill);
    }

    public function test_update_restores_trip_timezone_and_coordinates_only_for_unchanged_address(): void
    {
        $waybill = $this->draft();
        $date = new \DateTimeImmutable('2026-01-10 12:00:00.123456 Europe/Berlin');
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.0, longitude: 37.0);
        $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, $date, new Destination($location, 5), RouteLogOrigin::Manual);
        $waybill->setTrips($trip);
        $mapper = new WaybillFormMapper();
        $input = $mapper->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
        $input['trips'][0]['linked'] = '0';
        $input['trips'][0]['latitude'] = '';
        $input['trips'][0]['longitude'] = '';
        $builder = new WaybillValuesBuilder();
        $inputMapper = new WaybillInputMapper();

        $values = $builder->buildForUpdate($inputMapper->mapForUpdate($input), $waybill);
        self::assertNull($values->fuel);
        self::assertSame('Europe/Berlin', $values->trips[0]->date->getTimezone()->getName());
        self::assertSame('00:00:00.000000', $values->trips[0]->date->format('H:i:s.u'));
        self::assertSame(55.0, $values->trips[0]->destination->location->latitude);
        $input['trips'][0]['street'] = 'Новая';
        $values = $builder->buildForUpdate($inputMapper->mapForUpdate($input), $waybill);
        self::assertNull($values->trips[0]->destination->location->latitude);
    }

    public function test_update_restores_historical_dates_in_dst_gap_and_rejects_new_ones(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            $waybill = $this->draft();
            $date = new \DateTimeImmutable('2026-03-29 02:30:00 UTC');
            $period = WaybillPeriod::fromDates(new \DateTimeImmutable('2026-03-01 UTC'), new \DateTimeImmutable('2026-03-31 23:59:59 UTC'));
            $absence = WaybillPeriod::fromDates($date, new \DateTimeImmutable('2026-03-30 02:30:00 UTC'));
            $operation = new FuelOperation(Uuid::v7(), $waybill->vehicle(), $date, FuelType::Ai95, BigDecimal::of('3.5'), FuelOperationType::Refueling);
            $waybill->reviseDraftWithRefuelingOperations($period, null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, new RefuelingOperations($operation));
            $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
            $trip = new RouteLog(Uuid::v7(), $waybill->vehicle(), null, $date, new Destination($location, 5), RouteLogOrigin::Manual);
            $waybill->setTrips($trip);
            $input = (new WaybillFormMapper())->input((new WaybillDTOTransformer())->fromWaybill($waybill, 1));
            $input['trips'][0]['date'] = '2026-03-29T02:30';
            $input['refuelings'][0]['date'] = '2026-03-29T02:30';
            $mapper = new WaybillInputMapper();
            $builder = new WaybillValuesBuilder();

            $values = $builder->buildForUpdate($mapper->mapForUpdate($input), $waybill);
            self::assertSame($date, $values->refuelings->items[0]->date);
            self::assertSame('UTC', $values->trips[0]->date->getTimezone()->getName());
            $absenceWaybill = $this->draft();
            $absenceWaybill->reviseDraft($period, null, new Fuel('30.00000000000000000001', 30, new Refuelings(), 'АИ-95'), null, $absence);
            $absenceInput = (new WaybillFormMapper())->input((new WaybillDTOTransformer())->fromWaybill($absenceWaybill, 1));
            $absenceInput['absences'] = [['from' => '2026-03-29T02:30', 'to' => '2026-03-30T02:30']];
            $values = $builder->buildForUpdate($mapper->mapForUpdate($absenceInput), $absenceWaybill);
            self::assertSame('UTC', $values->absences[0]->from()->getTimezone()->getName());

            foreach (['trips', 'refuelings', 'absences'] as $section) {
                $changed = 'absences' === $section ? $absenceInput : $input;
                if ('absences' === $section) {
                    $changed[$section][0]['to'] = '2026-03-31T02:30';
                } else {
                    $changed[$section][0]['id'] = '';
                }
                try {
                    $builder->buildForUpdate($mapper->mapForUpdate($changed), 'absences' === $section ? $absenceWaybill : $waybill);
                    self::fail('Новая некорректная дата принята: '.$section);
                } catch (AppException $exception) {
                    self::assertSame('Укажите корректную дату.', $exception->getMessage());
                }
            }
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    private function draft(): Waybill
    {
        $base = new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1');
        $driver = new DriverProfile(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $catalogBase = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $driver->changeBase($catalogBase);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $catalogBase, 100, BigDecimal::of('30.00000000000000000001'));
        $vehicle->enter($driver);

        return Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01 08:00 Europe/Berlin'), new \DateTimeImmutable('2026-01-31 18:00 Europe/Berlin')));
    }

    public function test_preserves_missing_and_empty_address_fields_and_full_day(): void
    {
        $input = [
            'from' => '2026-01-01', 'to' => '2026-01-31', 'initialOdometer' => '100', 'initialFuel' => '30',
            'odometerEnd' => '', 'fuelRemaining' => '0', 'fuelType' => 'АИ-95', 'number' => '0042',
            'trips' => [['date' => '2026-01-10', 'distance' => '5', 'streetType' => '', 'latitude' => '0', 'longitude' => '0']],
            'refuelings' => [], 'absences' => [],
        ];
        $dto = (new WaybillInputMapper())->map($input);

        self::assertSame(42, $dto->number);
        self::assertNull($dto->odometerEnd);
        self::assertSame('0', $dto->fuel->remaining);
        self::assertSame('23:59:59.999999', $dto->period->to->format('H:i:s.u'));
        self::assertSame('', $dto->trips[0]->location->streetType);
        self::assertNull($dto->trips[0]->location->city);
        self::assertSame('0', $dto->trips[0]->location->latitude);
        self::assertContains('streetType', $dto->trips[0]->location->providedFields);
        self::assertNotContains('city', $dto->trips[0]->location->providedFields);
    }

    public function test_invalid_number_is_rejected_before_command(): void
    {
        $input = ['from' => '2026-01-01', 'to' => '2026-01-31', 'initialOdometer' => '100', 'initialFuel' => '30', 'number' => 'abc'];
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Укажите номер путевого листа целым числом.');
        (new WaybillInputMapper())->map($input);
    }

    public function test_route_preview_does_not_require_number_or_refueling_fields(): void
    {
        $input = $this->input();
        $input['number'] = 'ещё не введён';
        $input['fuelRemaining'] = 'не число';
        $input['refuelings'] = [['date' => 'ещё не введена', 'quantity' => 'не число']];

        $dto = (new WaybillInputMapper())->mapForRoutePreview($input);

        self::assertNull($dto->number);
        self::assertNull($dto->fuel);
        self::assertSame([], $dto->refuelings);
    }

    public function test_posted_legacy_address_presence_reaches_creation_and_builder(): void
    {
        $mapper = new WaybillFormMapper();
        $row = [
            'date' => '2026-01-10', 'distance' => '5', 'linked' => '1',
            'locationId' => '018f0741-20a1-7f11-a111-111111111111',
            'seenAddress' => 'Россия|Москва|city|Лесная|1|', 'country' => 'Россия',
            'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1',
        ];
        $posted = $this->input() + ['tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1'];
        $posted['trips'] = [$row, $row + ['streetType' => '', 'latitude' => '0', 'longitude' => '0'], array_replace($row, ['house' => '2', 'latitude' => '0', 'longitude' => '0'])];
        $input = [];
        $mapper->postedInput($posted, $input, creating: true);
        $command = $mapper->createCommand('vehicle', $input);

        self::assertSame('vehicle', $command->vehicleId);
        self::assertNull($command->input->trips[0]->location->streetType);
        self::assertSame('', $command->input->trips[1]->location->streetType);
        self::assertNotContains('latitude', $command->input->trips[0]->location->providedFields);
        self::assertSame('0', $command->input->trips[1]->location->latitude);
        $trips = (new WaybillValuesBuilder())->build($command->input, '30')->trips;
        self::assertTrue($trips[0]->destination->location->isReference());
        self::assertFalse($trips[1]->destination->location->isReference());
        self::assertSame(0.0, $trips[1]->destination->location->latitude);
        self::assertSame(0.0, $trips[1]->destination->location->longitude);
        self::assertSame('2', $trips[2]->destination->location->house);
        self::assertFalse($trips[2]->destination->location->isReference());
    }

    public function test_old_trip_and_refueling_date_formats_and_decimal_strings_are_preserved(): void
    {
        $input = $this->input();
        $input['trips'] = [['date' => '2026-01-10T12:34', 'distance' => ' 5 ', 'originalDate' => '2026-01-09T12:34:56', 'originalDistance' => '4', 'originalLatitude' => '0', 'originalLongitude' => '0']];
        $input['refuelings'] = [['date' => '2026-01-10T12:34:56', 'quantity' => '0.123456789012345678901', 'fuelType' => 'АИ-95']];
        $dto = (new WaybillInputMapper())->map($input);
        self::assertSame('2026-01-10 00:00:00', $dto->trips[0]->date->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-09 00:00:00', $dto->trips[0]->originalDate->format('Y-m-d H:i:s'));
        self::assertSame('0', $dto->trips[0]->originalLocation->latitude);
        self::assertSame('2026-01-10 12:34:56', $dto->refuelings[0]->date->format('Y-m-d H:i:s'));
        self::assertSame('0.123456789012345678901', $dto->refuelings[0]->quantity);
        self::assertNull($dto->number);
    }

    public function test_missing_and_empty_coordinates_remain_distinct_through_creation(): void
    {
        $row = ['date' => '2026-01-10', 'distance' => '5', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1'];
        $input = $this->input();
        $input['trips'] = [$row, $row + ['latitude' => '', 'longitude' => '']];
        $dto = (new WaybillInputMapper())->map($input);
        $locations = (new WaybillValuesBuilder())->build($dto, '30')->trips;
        $current = Location::fromInputArray($row + ['latitude' => 0.0, 'longitude' => 0.0]);

        self::assertSame(0.0, $locations[0]->destination->location->withOmittedFieldsFrom($current)->latitude);
        self::assertNull($locations[1]->destination->location->withOmittedFieldsFrom($current)->latitude);
        self::assertNull($dto->trips[0]->location->latitude);
        self::assertSame('', $dto->trips[1]->location->latitude);
    }

    public function test_invalid_dates_and_integer_formats_are_rejected(): void
    {
        $cases = [
            ['from', '2026-02-30'], ['to', '2026-01-31T00:00'],
            ['odometerEnd', '2.5'],
        ];
        foreach ($cases as [$key, $value]) {
            $input = $this->input();
            $input[$key] = $value;
            try {
                (new WaybillInputMapper())->map($input);
                self::fail('Некорректное значение '.$key.' принято.');
            } catch (AppException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        foreach (['2026-02-30', '2026-01-10T25:00', '2026-01-10T12:60'] as $date) {
            $input = $this->input();
            $input['trips'] = [['date' => $date, 'distance' => '1']];
            try {
                (new WaybillInputMapper())->map($input);
                self::fail('Некорректная дата поездки принята.');
            } catch (AppException $exception) {
                self::assertSame('Укажите корректную дату.', $exception->getMessage());
            }
        }
        foreach (['refuelings', 'absences'] as $section) {
            $input = $this->input();
            $input[$section] = ['refuelings' === $section
                ? ['date' => '2026-02-30', 'quantity' => '1', 'fuelType' => 'АИ-95']
                : ['from' => '2026-01-10T12:00', 'to' => '2026-01-11']];
            try {
                (new WaybillInputMapper())->map($input);
                self::fail('Некорректная дата в '.$section.' принята.');
            } catch (AppException $exception) {
                self::assertStringContainsString('корректную дату', $exception->getMessage());
            }
        }
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return ['from' => '2026-01-01', 'to' => '2026-01-31', 'initialOdometer' => '100', 'initialFuel' => '30', 'odometerEnd' => '', 'fuelRemaining' => '', 'trips' => [], 'refuelings' => [], 'absences' => []];
    }
}
