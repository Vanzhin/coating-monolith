<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\RefuelingInput;
use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillRefuelingInput;
use App\Waybills\Application\DTO\WaybillTripInput;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refueling;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Symfony\Component\Uid\Uuid;

final class WaybillValuesBuilder
{
    public function build(WaybillInput $input, string $fuelStart): WaybillValues
    {
        return new WaybillValues(
            $this->period($input->period),
            $this->fuel($input->fuel, $fuelStart),
            array_map($this->trip(...), $input->trips),
            null === $input->refuelings ? null : new RefuelingInputs(...array_map($this->refueling(...), $input->refuelings)),
            array_map($this->period(...), $input->absences),
        );
    }

    public function buildForUpdate(WaybillInput $input, Waybill $waybill): WaybillValues
    {
        $existingFuel = $waybill->fuelOrNull();
        $fuelStart = (string) $waybill->fuelStart();
        $fuelInput = $input->fuel;
        $fuel = null;
        if (null !== $fuelInput || null !== $existingFuel) {
            $submittedFuel = $fuelInput ?? new WaybillFuelInput(null, $input->fuelType, false);
            $fuel = $this->fuel($submittedFuel, $fuelStart);
            $fuel = new Fuel(
                $fuelStart,
                $fuel->remainingOrNull(),
                $submittedFuel->legacyRefuelingsPresent ? $fuel->refuelingsOrNull() : ($existingFuel?->refuelingsOrNull() ?? new Refuelings()),
                $submittedFuel->type,
            );
        }

        $values = $this->build(new WaybillInput($input->period, $input->odometerEnd, null, $input->routePresent, $input->refuelings, [], $input->number, $input->trips, $input->fuelType), $fuelStart);

        $knownTrips = [];
        foreach ($waybill->trips() as $trip) {
            $knownTrips[(string) $trip->id] = $trip;
        }
        $trips = [];
        foreach ($values->trips as $index => $trip) {
            $original = null === $trip->id ? null : ($knownTrips[(string) $trip->id] ?? null);
            $location = $trip->destination->location;
            if (null !== $original) {
                $location = $location->withCoordinatesFromUnchangedAddress($original->destination->location);
            }
            $rawDate = $input->trips[$index]->rawDate;
            $date = null === $rawDate ? $trip->date : $this->restoreDate($rawDate, $trip->date, $original?->date)->setTime(0, 0);
            $trips[] = new TripInput($trip->id, $date, new Destination($location, $trip->destination->distance), $trip->origin, $trip->pairId, $trip->originalDate, $trip->originalDestination);
        }

        $knownOperations = [];
        foreach ($waybill->refuelingOperations()->all() as $operation) {
            $knownOperations[(string) $operation->id] = $operation;
        }
        $refuelings = null;
        if (null !== $values->refuelings) {
            $operations = [];
            foreach ($values->refuelings->items as $index => $operation) {
                $original = null === $operation->id ? null : ($knownOperations[(string) $operation->id] ?? null);
                $date = $this->restoreDate($input->refuelings[$index]->rawDate, $operation->date, $original?->date);
                $operations[] = new RefuelingInput($operation->id, $date, $operation->fuelType, $operation->quantity);
            }
            $refuelings = new RefuelingInputs(...$operations);
        }

        $period = null === $input->period->rawFrom && null === $input->period->rawTo
            ? $this->period($input->period)
            : WaybillPeriod::fromDates(
                $this->restoreDay($input->period->from, $waybill->period()->from()),
                $this->restoreDay($input->period->to, $waybill->period()->to(), true),
            );
        $absences = [];
        foreach ($input->absences as $absence) {
            $absences[] = $this->absenceForUpdate($absence, $waybill);
        }

        return new WaybillValues($period, $fuel, $trips, $refuelings, $absences);
    }

    private function restoreDay(\DateTimeImmutable $date, \DateTimeImmutable $existing, bool $end = false): \DateTimeImmutable
    {
        if ($date->format('Y-m-d') === $existing->format('Y-m-d')) {
            $date = $existing;
        }

        return $end ? $date->setTime(23, 59, 59, 999999) : $date->setTime(0, 0);
    }

    private function restoreDate(?string $raw, \DateTimeImmutable $date, ?\DateTimeImmutable $existing): \DateTimeImmutable
    {
        if (null === $raw) {
            return $date;
        }
        if (null !== $existing && ($existing->format('Y-m-d') === $raw || $existing->format('Y-m-d\TH:i:s') === $raw
            || ('00' === $existing->format('s') && $existing->format('Y-m-d\TH:i') === $raw))) {
            return $existing;
        }

        return $this->localDate($raw);
    }

    private function localDate(string $raw): \DateTimeImmutable
    {
        foreach (['Y-m-d', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            if (false !== $date && $date->format($format) === $raw) {
                return $date;
            }
        }

        throw new AppException('Укажите корректную дату.');
    }

    private function absenceForUpdate(WaybillPeriodInput $input, Waybill $waybill): WaybillPeriod
    {
        if (null === $input->rawFrom && null === $input->rawTo) {
            return $this->period($input);
        }
        $from = $input->rawFrom ?? $input->from->format('Y-m-d');
        $to = $input->rawTo ?? $input->to->format('Y-m-d');
        $withSeconds = static fn (string $date): string => 1 === preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $date) ? $date.':00' : $date;
        $sameDays = null;
        $sameTimes = null;
        foreach ($waybill->absences() as $existing) {
            if ($existing->from()->format('Y-m-d') === $from && $existing->to()->format('Y-m-d') === $to) {
                $sameDays = $existing;
            }
            if ($existing->from()->format('Y-m-d\TH:i:s') === $withSeconds($from) && $existing->to()->format('Y-m-d\TH:i:s') === $withSeconds($to)) {
                $sameTimes = $existing;
            }
        }
        $original = $sameDays ?? $sameTimes;
        if (null !== $original) {
            return WaybillPeriod::fromDates($original->from()->setTime(0, 0), $original->to()->setTime(23, 59, 59, 999999));
        }
        $this->localDate($from);
        $this->localDate($to);
        if ($input->from->format('Y-m-d') !== $from || $input->to->format('Y-m-d') !== $to) {
            throw new AppException('Укажите корректную дату периода.');
        }

        return $this->period($input);
    }

    private function period(WaybillPeriodInput $input): WaybillPeriod
    {
        return WaybillPeriod::fromDates($input->from, $input->to);
    }

    private function fuel(?WaybillFuelInput $input, string $fuelStart): ?Fuel
    {
        if (null === $input) {
            return null;
        }
        $remaining = null;
        if (null !== $input->remaining && '' !== trim((string) $input->remaining)) {
            $decimal = $this->decimal((string) $input->remaining);
            $remaining = is_int($input->remaining) ? $input->remaining : (float) (string) $decimal;
            if (!is_finite($remaining) || !$decimal->isEqualTo((string) $remaining)) {
                throw new AppException('Точность количества топлива не поддерживается без потери данных.');
            }
        }
        $refuelings = null;
        if ($input->legacyRefuelingsPresent) {
            $total = (float) $input->legacyTotal;
            $entries = array_map(static function (WaybillRefuelingInput $entry): Refueling {
                $quantity = is_numeric($entry->quantity) ? $entry->quantity + 0 : 0;

                return new Refueling($entry->date, new PositiveNumber($quantity));
            }, $input->legacyEntries);
            $refuelings = new Refuelings(0.0 === $total ? null : new PositiveNumber($total), ...$entries);
        }

        return new Fuel($fuelStart, $remaining, $refuelings, $input->type);
    }

    private function trip(WaybillTripInput $input): TripInput
    {
        $id = $this->uuid($input->id, 'Некорректный идентификатор поездки.');
        $origin = '' === $input->origin ? RouteLogOrigin::Manual : RouteLogOrigin::tryFrom($input->origin);
        if (null === $origin) {
            throw new AppException('Некорректное происхождение поездки.');
        }
        $pairId = $this->uuid($input->pairId, 'Некорректный идентификатор автоматической пары.');
        $original = null;
        if (null !== $input->originalDate) {
            if (null === $input->originalDistance) {
                throw new AppException('Укажите исходное расстояние автоматической поездки.');
            }
            if (null === $input->originalLocation) {
                throw new AppException('Некорректные данные адреса точки маршрута.');
            }
            $original = new Destination($this->location($input->originalLocation), $input->originalDistance);
        }

        return new TripInput($id, $input->date, new Destination($this->location($input->location), $input->distance), $origin, $pairId, $input->originalDate, $original);
    }

    private function location(WaybillLocationInput $input): Location
    {
        $rawId = $input->id ?? '';
        $idForReference = trim($rawId);
        $linked = '' !== $idForReference && $input->linked;
        $id = $this->uuid($linked ? $idForReference : $rawId, 'Некорректный идентификатор точки маршрута.', trim: false);
        $hasAddress = [] !== array_intersect(['country', 'city', 'street', 'house'], $input->providedFields);
        if ($linked && ('' === $input->seenAddress || !$hasAddress)) {
            return Location::reference($id);
        }

        $fields = [];
        foreach (['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'] as $name) {
            if (!in_array($name, $input->providedFields, true)) {
                continue;
            }
            $value = $input->$name;
            $fields[$name] = match ($name) {
                'latitude', 'longitude' => $this->coordinate($value),
                'cityType', 'streetType', 'enterprise' => '' === $value ? null : $value,
                'country', 'street', 'house' => $value ?? '',
                default => $value,
            };
        }

        if ($linked) {
            $address = Location::fromInputArray([...$fields, 'id' => null]);
            // Старый маппер подставлял пустую страну в отсутствующее поле формы.
            $seenFields = ['country' => '', ...$fields, 'id' => null];
            $seenAddress = Location::fromInputArray($seenFields);
            if (!$this->matchesLegacySeenAddress($input->seenAddress, $seenAddress, in_array('streetType', $input->providedFields, true))) {
                return $address;
            }

            return Location::reference($id);
        }

        return Location::fromInputArray([...$fields, 'id' => null === $id ? null : (string) $id]);
    }

    /** Сравнение снимка формы, включая формат до добавления типа улицы. */
    private function matchesLegacySeenAddress(string $seen, Location $address, bool $streetTypeProvided): bool
    {
        $prefix = [$address->country, $address->city->name ?? '', $address->city->type->value ?? ''];
        $suffix = [$address->street, $address->house, $address->enterprise ?? ''];

        return $seen === implode('|', [...$prefix, $address->streetType->value ?? '', ...$suffix])
            || (!$streetTypeProvided && $seen === implode('|', [...$prefix, ...$suffix]));
    }

    private function refueling(WaybillRefuelingInput $input): RefuelingInput
    {
        $id = $this->uuid($input->id, 'Некорректный идентификатор заправки.');
        $type = FuelType::tryFrom($input->fuelType);
        if (null === $type) {
            throw new AppException('Укажите вид топлива заправки.');
        }

        return new RefuelingInput($id, $input->date, $type, $this->decimal($input->quantity));
    }

    private function decimal(string $value): BigDecimal
    {
        try {
            return BigDecimal::of(trim($value));
        } catch (MathException $exception) {
            throw new AppException('Укажите корректное количество топлива.', previous: $exception);
        }
    }

    private function coordinate(?string $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!is_numeric($value) || !is_finite((float) $value)) {
            throw new AppException('Укажите корректные координаты.');
        }

        return (float) $value;
    }

    private function uuid(?string $value, string $message, bool $trim = true): ?Uuid
    {
        $value ??= '';
        $value = $trim ? trim($value) : $value;
        if ('' === $value) {
            return null;
        }
        if (!Uuid::isValid($value)) {
            throw new AppException($message);
        }

        return Uuid::fromString($value);
    }
}
