<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\WaybillCreationValuesBuilder;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillCreationInputMapper;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use PHPUnit\Framework\TestCase;

final class WaybillCreationInputMapperTest extends TestCase
{
    public function test_preserves_missing_and_empty_address_fields_and_full_day(): void
    {
        $input = [
            'from' => '2026-01-01', 'to' => '2026-01-31', 'initialOdometer' => '100', 'initialFuel' => '30',
            'odometerEnd' => '', 'fuelRemaining' => '0', 'fuelType' => 'АИ-95', 'number' => '0042',
            'trips' => [['date' => '2026-01-10', 'distance' => '5', 'streetType' => '', 'latitude' => '0', 'longitude' => '0']],
            'refuelings' => [], 'absences' => [],
        ];
        $dto = (new WaybillCreationInputMapper())->map($input);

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
        (new WaybillCreationInputMapper())->map($input);
    }

    public function test_route_preview_does_not_require_number_or_refueling_fields(): void
    {
        $input = $this->input();
        $input['number'] = 'ещё не введён';
        $input['fuelRemaining'] = 'не число';
        $input['refuelings'] = [['date' => 'ещё не введена', 'quantity' => 'не число']];

        $dto = (new WaybillCreationInputMapper())->mapForRoutePreview($input);

        self::assertNull($dto->number);
        self::assertNull($dto->fuel);
        self::assertSame([], $dto->refuelings);
    }

    public function test_posted_legacy_address_presence_reaches_creation_and_builder(): void
    {
        $mapper = new WaybillFormMapper(new LocationFormMapper());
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
        $trips = (new WaybillCreationValuesBuilder())->build($command->input, '30')->trips;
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
        $dto = (new WaybillCreationInputMapper())->map($input);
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
        $dto = (new WaybillCreationInputMapper())->map($input);
        $locations = (new WaybillCreationValuesBuilder())->build($dto, '30')->trips;
        $current = \App\Waybills\Domain\Aggregate\Route\Location::fromInputArray($row + ['latitude' => 0.0, 'longitude' => 0.0]);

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
                (new WaybillCreationInputMapper())->map($input);
                self::fail('Некорректное значение '.$key.' принято.');
            } catch (AppException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        foreach (['2026-02-30', '2026-01-10T25:00', '2026-01-10T12:60'] as $date) {
            $input = $this->input();
            $input['trips'] = [['date' => $date, 'distance' => '1']];
            try {
                (new WaybillCreationInputMapper())->map($input);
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
                (new WaybillCreationInputMapper())->map($input);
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
