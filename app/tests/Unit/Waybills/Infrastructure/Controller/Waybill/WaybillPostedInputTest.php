<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;

final class WaybillPostedInputTest extends TestCase
{
    public function test_legacy_addresses_and_coordinates_preserve_presence_and_order(): void
    {
        $mapper = new WaybillFormMapper(new LocationFormMapper());
        $posted = $this->posted();
        $posted['trips'] = [
            ['linked' => '1', 'seenAddress' => 'Россия|Москва|city|Лесная|1|', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1'],
            ['streetType' => '', 'latitude' => '', 'longitude' => '0'],
            ['latitude' => '0'],
        ];
        $posted['destinationFallback'] = ['id'];
        $input = ['number' => 'old', 'untouched' => 'value'];
        $mapper->postedInput($posted, $input);
        self::assertSame('old', $input['number']);
        self::assertSame('value', $input['untouched']);
        self::assertArrayNotHasKey('streetType', $input['trips'][0]);
        self::assertArrayNotHasKey('latitude', $input['trips'][0]);
        self::assertSame('Россия|Москва|city|Лесная|1|', $input['trips'][0]['seenAddress']);
        self::assertSame('', $input['trips'][1]['streetType']);
        self::assertSame('', $input['trips'][1]['latitude']);
        self::assertSame('0', $input['trips'][1]['longitude']);
        self::assertSame('0', $input['trips'][2]['latitude']);
        self::assertArrayNotHasKey('longitude', $input['trips'][2]);
        self::assertSame(['id'], $input['destinationFallback']);
        self::assertSame(array_keys(array_intersect_key($mapper->blankTrip(), $input['trips'][0])), array_keys($input['trips'][0]));
        $legacy = $input['trips'][0];
        self::assertTrue($mapper->matchesSeenAddress($legacy['seenAddress'], $legacy, array_key_exists('streetType', $legacy)));
        $legacy['streetType'] = '';
        self::assertFalse($mapper->matchesSeenAddress($legacy['seenAddress'], $legacy, array_key_exists('streetType', $legacy)));
        $posted['trips'] = $input['trips'];
        $mapper->postedInput($posted, $input);
        self::assertArrayNotHasKey('streetType', $input['trips'][0]);
        self::assertArrayNotHasKey('longitude', $input['trips'][2]);
    }

    public function test_partial_rows_are_not_appended_on_each_failure(): void
    {
        $mapper = new WaybillFormMapper(new LocationFormMapper());
        foreach (['trips', 'refuelings', 'absences'] as $section) {
            $posted = $this->posted();
            $posted['trips'] = [['date' => 'first']];
            $posted['refuelings'] = [['date' => 'first']];
            $posted['absences'] = [['from' => 'first']];
            $posted[$section][] = ['date' => [], 'from' => []];
            $input = ['trips' => ['old trips'], 'refuelings' => ['old refuelings'], 'absences' => ['old absences']];
            try {
                $mapper->postedInput($posted, $input);
                self::fail('Ожидалась ошибка строки '.$section);
            } catch (AppException $e) {
                self::assertCount(1, $input[$section]);
                self::assertSame('first', $input[$section][0]['absences' === $section ? 'from' : 'date']);
                if ('trips' === $section) {
                    self::assertSame(['old refuelings'], $input['refuelings']);
                }
                if ('absences' !== $section) {
                    self::assertSame(['old absences'], $input['absences']);
                }
            }
        }
    }

    public function test_scalar_and_collection_errors_preserve_preceding_mutations(): void
    {
        $mapper = new WaybillFormMapper(new LocationFormMapper());
        $posted = $this->posted();
        $posted['number'] = '7';
        $posted['to'] = [];
        $input = ['to' => 'old', 'trips' => ['old']];
        try {
            $mapper->postedInput($posted, $input);
            self::fail('Ожидалась ошибка скалярного поля.');
        } catch (BadRequestException $e) {
            self::assertSame(['to' => 'old', 'trips' => ['old'], 'number' => '7', 'from' => 'start'], $input);
        }
        $posted = $this->posted();
        $posted['refuelings'] = 'invalid';
        $input = ['absences' => ['old']];
        try {
            $mapper->postedInput($posted, $input);
            self::fail('Ожидалась ошибка списка.');
        } catch (BadRequestException $e) {
            self::assertSame([], $input['trips']);
            self::assertSame([], $input['refuelings']);
            self::assertSame(['old'], $input['absences']);
        }
    }

    public function test_missing_fields_and_markers_fail_after_mapping_in_original_order(): void
    {
        $mapper = new WaybillFormMapper(new LocationFormMapper());
        foreach ([
            ['from', 'Форма заполнена не полностью.'],
            ['tripsSubmitted', 'Список поездок не был передан.'],
            ['refuelingsSubmitted', 'Список заправок не был передан.'],
            ['absencesSubmitted', 'Список периодов без поездок не был передан.'],
            ['waybillFormComplete', 'Форма передана не полностью.'],
        ] as [$missing, $message]) {
            $posted = $this->posted();
            $posted['waybillFormStart'] = '1';
            $posted['waybillFormComplete'] = '1';
            $posted['fillReceipt'] = 'receipt';
            $posted['destinationSelection'] = ['raw'];
            unset($posted[$missing]);
            $input = ['from' => 'original'];
            try {
                $mapper->postedInput($posted, $input);
                self::fail('Ожидалась ошибка '.$missing);
            } catch (AppException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
                self::assertSame('receipt', $input['fillReceipt']);
                self::assertSame(['raw'], $input['destinationSelection']);
                self::assertSame([], $input['absences']);
                self::assertSame('from' === $missing ? 'original' : 'start', $input['from']);
            }
        }
    }

    public function test_creation_keeps_server_initial_values_and_ignores_posted_values(): void
    {
        $posted = $this->posted();
        unset($posted['version']);
        $posted['initialOdometer'] = 0;
        $posted['initialFuel'] = '30';
        $input = ['version' => 'old', 'initialOdometer' => '100', 'initialFuel' => '20'];
        (new WaybillFormMapper(new LocationFormMapper()))->postedInput($posted, $input, creating: true);
        self::assertSame('100', $input['initialOdometer']);
        self::assertSame('20', $input['initialFuel']);
        self::assertSame('old', $input['version']);
    }

    /** @return array<string, mixed> */
    private function posted(): array
    {
        return [
            'from' => 'start', 'to' => 'end', 'odometerEnd' => '', 'fuelRemaining' => '', 'version' => '1',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
        ];
    }
}
