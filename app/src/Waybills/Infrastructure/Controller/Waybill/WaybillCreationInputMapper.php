<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\CreateWaybillInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillRefuelingInput;
use App\Waybills\Application\DTO\WaybillTripInput;

final class WaybillCreationInputMapper
{
    /** @param array<string, mixed> $input */
    public function mapForRoutePreview(array $input): CreateWaybillInput
    {
        // Номер и заправки не участвуют в подборе маршрута и могут быть ещё не заполнены.
        return $this->map(array_replace($input, ['number' => '', 'fuelRemaining' => '', 'refuelings' => []]));
    }

    /** @param array<string, mixed> $input */
    public function map(array $input): CreateWaybillInput
    {
        $period = new WaybillPeriodInput($this->periodDate($this->text($input, 'from')), $this->periodDate($this->text($input, 'to'), true));
        $trips = [];
        foreach ($this->rows($input, 'trips', 'Некорректный список поездок.') as $row) {
            $distance = $this->integer($this->text($row, 'distance'), 'Укажите целое расстояние поездки в километрах.');
            $originalDate = $this->text($row, 'originalDate');
            $trips[] = new WaybillTripInput(
                $this->text($row, 'id'), $this->date($this->text($row, 'date'))->setTime(0, 0), $this->location($row), $distance,
                $this->text($row, 'origin'), $this->text($row, 'pairId'),
                '' === $originalDate ? null : $this->date($originalDate)->setTime(0, 0),
                '' === $originalDate ? null : $this->location($row, 'original'),
                '' === $originalDate ? null : $this->integer($this->text($row, 'originalDistance'), 'Укажите исходное расстояние автоматической поездки.'),
            );
        }
        $refuelings = [];
        foreach ($this->rows($input, 'refuelings', 'Некорректный список заправок.') as $row) {
            $refuelings[] = new WaybillRefuelingInput($this->text($row, 'id'), $this->date($this->text($row, 'date')), $this->text($row, 'fuelType'), $this->text($row, 'quantity'));
        }
        $absences = [];
        foreach ($this->rows($input, 'absences', 'Некорректный список периодов без поездок.') as $row) {
            $absences[] = new WaybillPeriodInput($this->periodDate($this->text($row, 'from')), $this->periodDate($this->text($row, 'to'), true));
        }
        $remaining = trim($this->text($input, 'fuelRemaining'));
        $odometer = trim($this->text($input, 'odometerEnd'));
        $number = $this->text($input, 'number');
        if ('' !== $number && 1 !== preg_match('/\A[+-]?[0-9]+\z/', $number)) {
            throw new AppException('Укажите номер путевого листа целым числом.');
        }
        if ('' !== $number) {
            $digits = ltrim($number, '+-0');
            $number = (str_starts_with($number, '-') ? '-' : '').('' === $digits ? '0' : $digits);
        }

        return new CreateWaybillInput(
            $period, '' === $odometer ? null : $this->integer($odometer, 'Укажите целое конечное показание одометра.'),
            '' === $remaining ? null : new WaybillFuelInput($remaining, $this->text($input, 'fuelType')),
            true, $refuelings, $absences,
            '' === $number ? null : $this->integer($number, 'Номер путевого листа выходит за пределы представления целого числа.'), $trips,
        );
    }

    /** @param array<string, mixed> $row */
    private function location(array $row, string $prefix = ''): WaybillLocationInput
    {
        $field = static fn (string $name): string => '' === $prefix ? lcfirst($name) : $prefix.$name;
        $values = [];
        $provided = [];
        foreach (['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'] as $name) {
            $key = $field(ucfirst($name));
            if (array_key_exists($key, $row)) {
                $provided[] = $name;
                $values[$name] = $this->text($row, $key);
            } else {
                $values[$name] = null;
            }
        }

        return new WaybillLocationInput($this->text($row, $field('LocationId')), '1' === $this->text($row, $field('Linked')), $this->text($row, $field('SeenAddress')), $values['country'], $values['city'], $values['cityType'], $values['streetType'], $values['street'], $values['house'], $values['enterprise'], $values['latitude'], $values['longitude'], $provided);
    }

    /** @param array<string, mixed> $input
     *  @return list<array<string, mixed>> */
    private function rows(array $input, string $key, string $message): array
    {
        $rows = $input[$key] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new AppException($message);
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new AppException($message);
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value)) {
            throw new AppException('Некорректные данные формы путевого листа.');
        }

        return $value;
    }

    private function integer(string $value, string $message): int
    {
        $number = filter_var(trim($value), FILTER_VALIDATE_INT);
        if (false === $number) {
            throw new AppException($message);
        }

        return $number;
    }

    private function periodDate(string $value, bool $end = false): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new AppException('Укажите корректную дату периода.');
        }

        return $end ? $date->setTime(23, 59, 59, 999999) : $date;
    }

    private function date(string $value): \DateTimeImmutable
    {
        foreach (['Y-m-d', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            if (false !== $date && $date->format($format) === $value) {
                return $date;
            }
        }

        throw new AppException('Укажите корректную дату.');
    }
}
