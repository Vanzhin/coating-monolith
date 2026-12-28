<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\CreateWaybillInput;
use App\Waybills\Application\DTO\RefuelingInput;
use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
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
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Symfony\Component\Uid\Uuid;

final class WaybillCreationValuesBuilder
{
    public function build(CreateWaybillInput $input, string $fuelStart): WaybillCreationValues
    {
        return new WaybillCreationValues(
            $this->period($input->period),
            $this->fuel($input->fuel, $fuelStart),
            array_map($this->trip(...), $input->trips),
            null === $input->refuelings ? null : new RefuelingInputs(...array_map($this->refueling(...), $input->refuelings)),
            array_map($this->period(...), $input->absences),
        );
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
            $entries = array_map(static fn (WaybillRefuelingInput $entry): Refueling => new Refueling($entry->date, new PositiveNumber((float) $entry->quantity)), $input->legacyEntries);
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
