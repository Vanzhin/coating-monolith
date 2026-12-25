<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\RefuelingInput;
use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\VehicleDTO;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Symfony\Component\Uid\Uuid;

final class WaybillFormMapper
{
    public function __construct(private readonly LocationFormMapper $locationMapper)
    {
    }

    /** @return array<string, mixed> */
    public function input(Waybill $waybill, int $version, ?RouteLog $previous = null): array
    {
        $fuel = $waybill->fuelOrNull();
        $driver = $waybill->driver();
        $consumptionRate = $waybill->vehicle()->getConsumptionRate();
        $route = $waybill->hasRoute() ? $waybill->route() : new Route($waybill->vehicle());
        $previous ??= $route->predecessor();
        $trips = $this->tripRows($route);

        return [
            'version' => (string) $version,
            'number' => (string) $waybill->getNumber(),
            'initialOdometer' => (string) $waybill->odometerStart(),
            'initialFuel' => (string) $waybill->fuelStart(),
            'consumptionRate' => null === $consumptionRate ? '' : (string) $consumptionRate->value(),
            'vehicleModel' => $waybill->vehicleModel(),
            'vehicleType' => $waybill->vehicleType()->value ?? '',
            'vehicleRegistrationNumber' => $waybill->vehicleRegistrationNumber()->value(),
            'driverName' => null === $driver ? 'Не указан' : $driver->fullName->fullString(),
            'availableFuelTypes' => array_map(static fn (FuelType $type): string => $type->value, $waybill->vehicleFuelTypes()),
            'defaultFuelType' => $waybill->vehicle()->getDefaultFuelType()->value,
            'legacyRefuelingTotal' => $fuel?->refuelingsOrNull()?->total(),
            'initialLocation' => $this->locationMapper->present($this->departureOf($waybill, $previous)),
            'predecessorDate' => $previous?->date->format('Y-m-d') ?? '',
            'blankTrip' => $this->blankTrip(),
            'from' => $waybill->period()->from()->format('Y-m-d'),
            'to' => $waybill->period()->to()->format('Y-m-d'),
            'odometerEnd' => null === $waybill->odometerEndOrNull() ? '' : (string) $waybill->odometerEndOrNull(),
            'fuelType' => $fuel?->type() ?? $waybill->vehicle()->getDefaultFuelType()->value,
            'refuelings' => array_map(static fn ($operation): array => [
                'id' => (string) $operation->id,
                'date' => $operation->date->format('Y-m-d\TH:i:s'),
                'fuelType' => $operation->fuelType->value,
                'quantity' => (string) $operation->change,
            ], $waybill->refuelingOperations()->all()),
            'fuelRemaining' => null === $fuel?->remainingOrNull() ? '' : (string) $fuel->remaining(),
            'trips' => $trips,
            'absences' => array_map(static fn (WaybillPeriod $absence): array => [
                'from' => $absence->from()->format('Y-m-d'),
                'to' => $absence->to()->format('Y-m-d'),
            ], $waybill->absences()),
        ];
    }

    /** Отправление первой поездки, которое видит пользователь и которое фиксируется при утверждении. */
    public function departureOf(Waybill $waybill, ?RouteLog $previous): Location
    {
        if ($waybill->isLocked() && null !== $waybill->approvedDeparture()) {
            return $waybill->approvedDeparture();
        }

        return $previous?->destination->location ?? $waybill->vehicle()->initialLocation();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function withRoute(array $input, Route $route): array
    {
        $previousRows = [];
        $newRows = [];
        foreach ($input['trips'] ?? [] as $row) {
            if (is_array($row) && isset($row['id']) && is_string($row['id'])) {
                if ('' === $row['id']) {
                    $newRows[] = $row;
                } else {
                    $previousRows[$row['id']] = $row;
                }
            }
        }
        $input['trips'] = $this->tripRows($route, $previousRows, $newRows);
        $input['initialLocation'] = $this->locationMapper->present($route->predecessor()?->destination->location ?? $route->vehicle()->currentLocation());

        return $input;
    }

    /**
     * Строгий разбор выбора направлений: null — маркер отсутствует и нет новых полей
     * (старый клиент, все направления); иначе компактный (режим + JSON) или fallback-выбор.
     *
     * @param array<string, mixed> $input
     *
     * @return array{mode: 'all'|'include'|'exclude', indexes: list<int>, signature: string}|null
     */
    public function destinationSelection(array $input): ?array
    {
        $submitted = $input['destinationSelectionSubmitted'] ?? '';
        $format = $input['destinationSelectionFormat'] ?? '';
        $compactMode = $input['destinationSelectionMode'] ?? '';
        $json = $input['destinationSelection'] ?? '';
        $fallbackMode = $input['destinationFallbackMode'] ?? '';
        $signature = $input['destinationSnapshotSignature'] ?? '';
        $fallbackSignature = $input['destinationFallbackSnapshotSignature'] ?? '';
        $hasCompact = array_key_exists('destinationSelectionMode', $input) || array_key_exists('destinationSelection', $input);
        $hasFallback = array_key_exists('destinationFallbackMode', $input) || array_key_exists('destinationFallback', $input);

        if ('1' !== $submitted) {
            if ('' === $submitted && '' === $format && !$hasCompact && !$hasFallback && '' === $signature && '' === $fallbackSignature) {
                return null;
            }

            throw new AppException('Некорректный выбор направлений.');
        }
        if (array_key_exists('destinationFallbackSnapshotSignature', $input)) {
            if ('fallback' !== $format || array_key_exists('destinationSnapshotSignature', $input)) {
                throw new AppException('Некорректный формат выбора направлений.');
            }
            $signature = $fallbackSignature;
        }
        if (!is_string($signature) || '' === $signature) {
            throw new AppException('Выбор направлений не подтверждён. Обновите страницу и повторите операцию.');
        }

        if ('fallback' === $format && !$hasCompact && array_key_exists('destinationFallbackMode', $input)) {
            return $this->fallbackSelection($input, $signature);
        }
        if ('compact' !== $format || $hasFallback || !$hasCompact) {
            throw new AppException('Некорректный формат выбора направлений.');
        }

        $mode = $compactMode;
        if (!is_string($mode) || !in_array($mode, ['all', 'include', 'exclude'], true)) {
            throw new AppException('Некорректный режим выбора направлений.');
        }
        if (!is_string($json)) {
            throw new AppException('Некорректный выбор направлений.');
        }
        $indexes = $this->destinationIndexes($json);
        if ('all' === $mode && [] !== $indexes) {
            throw new AppException('Некорректный выбор направлений.');
        }

        return ['mode' => $mode, 'indexes' => $indexes, 'signature' => $signature];
    }

    /** @param array<string, mixed> $input
     *  @return array{mode: 'all'|'include'|'exclude', indexes: list<int>, signature: string} */
    private function fallbackSelection(array $input, string $signature): array
    {
        $mode = $input['destinationFallbackMode'];
        if (!is_string($mode) || !in_array($mode, ['all', 'none', 'include', 'exclude'], true)) {
            throw new AppException('Некорректный режим выбора направлений.');
        }
        if (!is_array($input['destinationFallback'] ?? [])) {
            throw new AppException('Некорректный выбор направлений.');
        }
        $checked = [];
        foreach ($input['destinationFallback'] ?? [] as $value) {
            if (!is_string($value) || !ctype_digit($value)) {
                throw new AppException('Некорректный выбор направлений.');
            }
            $index = filter_var($value, FILTER_VALIDATE_INT);
            if (false === $index) {
                throw new AppException('Некорректный выбор направлений.');
            }
            if (in_array($index, $checked, true)) {
                throw new AppException('Направление выбрано повторно.');
            }
            $checked[] = $index;
        }

        return match ($mode) {
            'all' => ['mode' => 'all', 'indexes' => [], 'signature' => $signature],
            'none' => ['mode' => 'include', 'indexes' => [], 'signature' => $signature],
            'include' => ['mode' => 'include', 'indexes' => $checked, 'signature' => $signature],
            'exclude' => ['mode' => 'exclude', 'indexes' => $checked, 'signature' => $signature],
        };
    }

    /** @return list<int> */
    private function destinationIndexes(string $json): array
    {
        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new AppException('Некорректный выбор направлений.', previous: $exception);
        }
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new AppException('Некорректный выбор направлений.');
        }

        $indexes = [];
        foreach ($decoded as $value) {
            if (!is_int($value) || $value < 0) {
                throw new AppException('Некорректный выбор направлений.');
            }
            if (in_array($value, $indexes, true)) {
                throw new AppException('Направление выбрано повторно.');
            }
            $indexes[] = $value;
        }

        return $indexes;
    }

    /**
     * @param array<string, array<string, mixed>>|null $previousRows
     *
     * @param list<array<string, mixed>> $newRows
     *
     * @return list<array<string, string|null>>
     */
    private function tripRows(Route $route, ?array $previousRows = null, array $newRows = []): array
    {
        $rows = [];
        $pairId = null;
        foreach ($route->logs() as $trip) {
            $automatic = RouteLogOrigin::Automatic === $trip->origin;
            if ($automatic) {
                if (null === $pairId) {
                    $pairId = $trip->id;
                    $currentPairId = $pairId;
                } else {
                    $currentPairId = $pairId;
                    $pairId = null;
                }
            } else {
                $currentPairId = null;
                $pairId = null;
            }
            $location = $trip->destination->location;
            $previous = $previousRows[(string) $trip->id] ?? [];
            $newManual = null !== $previousRows && RouteLogOrigin::Manual === $trip->origin && !isset($previousRows[(string) $trip->id]);
            if ($newManual && null !== $location->id) {
                foreach ($newRows as $key => $row) {
                    if (($row['locationId'] ?? '') === (string) $location->id && ($row['linked'] ?? '') === '1') {
                        $previous = $row;
                        unset($newRows[$key]);
                        break;
                    }
                }
            }
            $samePreviousLocation = null !== $location->id && ($previous['locationId'] ?? '') === (string) $location->id;
            $coordinatesOmitted = $samePreviousLocation && !array_key_exists('latitude', $previous) && !array_key_exists('longitude', $previous);
            $rows[] = [
                'id' => $newManual ? '' : (string) $trip->id,
                'date' => $trip->date->format('Y-m-d'),
                'locationId' => null === $location->id ? '' : (string) $location->id,
                'locationProof' => null !== $location->id && ($previous['locationId'] ?? '') === (string) $location->id ? ($previous['locationProof'] ?? '') : null,
                'coordinateOriginal' => null !== $location->id && ($previous['locationId'] ?? '') === (string) $location->id && array_key_exists('coordinateOriginal', $previous)
                    ? $previous['coordinateOriginal'] : json_encode($location->jsonSerialize(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'coordinatesOmitted' => $coordinatesOmitted ? '1' : ($previous['coordinatesOmitted'] ?? ''),
                'editCoordinates' => $previous['editCoordinates'] ?? '',
                'seenAddress' => $this->addressKey($location),
                'linked' => null === $location->id ? '0' : '1',
                'country' => $location->country,
                'city' => null === $location->city ? '' : $location->city->name,
                'cityType' => null === $location->city || null === $location->city->type ? '' : $location->city->type->value,
                'streetType' => $location->streetType->value ?? '',
                'street' => $location->street,
                'house' => $location->house,
                'enterprise' => $trip->destination->enterprise ?? '',
                'latitude' => $coordinatesOmitted ? '' : ($samePreviousLocation && array_key_exists('coordinateOriginal', $previous) ? ($previous['latitude'] ?? '') : (null === $location->latitude ? '' : (string) $location->latitude)),
                'longitude' => $coordinatesOmitted ? '' : ($samePreviousLocation && array_key_exists('coordinateOriginal', $previous) ? ($previous['longitude'] ?? '') : (null === $location->longitude ? '' : (string) $location->longitude)),
                'distance' => (string) $trip->distanceInKilometers(),
                'origin' => $trip->origin->value,
                'pairId' => $automatic ? (string) $currentPairId : ($previous['pairId'] ?? ''),
                'originalDate' => $automatic ? $trip->date->format('Y-m-d') : ($previous['originalDate'] ?? ''),
                'originalDistance' => $automatic ? (string) $trip->distanceInKilometers() : ($previous['originalDistance'] ?? ''),
                'originalLocationId' => $automatic ? (null === $location->id ? '' : (string) $location->id) : ($previous['originalLocationId'] ?? ''),
                'originalCountry' => $automatic ? $location->country : ($previous['originalCountry'] ?? ''),
                'originalCity' => $automatic ? (null === $location->city ? '' : $location->city->name) : ($previous['originalCity'] ?? ''),
                'originalCityType' => $automatic ? (null === $location->city || null === $location->city->type ? '' : $location->city->type->value) : ($previous['originalCityType'] ?? ''),
                'originalStreetType' => $automatic ? ($location->streetType->value ?? '') : ($previous['originalStreetType'] ?? ''),
                'originalStreet' => $automatic ? $location->street : ($previous['originalStreet'] ?? ''),
                'originalHouse' => $automatic ? $location->house : ($previous['originalHouse'] ?? ''),
                'originalEnterprise' => $automatic ? ($trip->destination->enterprise ?? '') : ($previous['originalEnterprise'] ?? ''),
                'originalLatitude' => $automatic ? (null === $location->latitude ? '' : (string) $location->latitude) : ($previous['originalLatitude'] ?? ''),
                'originalLongitude' => $automatic ? (null === $location->longitude ? '' : (string) $location->longitude) : ($previous['originalLongitude'] ?? ''),
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function createInput(VehicleDTO $vehicle): array
    {
        if (null === $vehicle->odometer || null === $vehicle->fuelRemaining) {
            throw new AppException('Начальные показания автомобиля недоступны.');
        }

        return [
            'from' => '', 'to' => '',
            'number' => '',
            'suggestedNumber' => null !== $vehicle->suggestedWaybillNumber && $vehicle->suggestedWaybillNumber <= Waybill::MAX_NUMBER ? $vehicle->suggestedWaybillNumber : null,
            'numberSequenceExhausted' => null !== $vehicle->suggestedWaybillNumber && $vehicle->suggestedWaybillNumber > Waybill::MAX_NUMBER,
            'initialLocation' => $this->locationMapper->present($vehicle->routeStartLocation ?? $vehicle->currentLocation ?? $vehicle->initialLocation),
            'predecessorDate' => $vehicle->routeStartDate?->format('Y-m-d') ?? '',
            'blankTrip' => $this->blankTrip(),
            'initialOdometer' => (string) $vehicle->odometer,
            'initialFuel' => (string) $vehicle->fuelRemaining,
            'consumptionRate' => null === $vehicle->consumptionRate ? '' : (string) $vehicle->consumptionRate,
            'currentVehicleOdometer' => (string) $vehicle->odometer,
            'currentVehicleFuel' => (string) $vehicle->fuelRemaining,
            'vehicleModel' => $vehicle->model,
            'vehicleType' => $vehicle->type ?? '',
            'vehicleRegistrationNumber' => $vehicle->registrationNumber,
            'driverName' => $vehicle->driverName ?? 'Не указан',
            'availableFuelTypes' => $vehicle->fuelTypes,
            'defaultFuelType' => $vehicle->defaultFuelType,
            'legacyRefuelingTotal' => null,
            'odometerEnd' => '',
            'fuelType' => $vehicle->defaultFuelType,
            'refuelings' => [], 'fuelRemaining' => '', 'trips' => [], 'absences' => [],
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array{title: string, fields: array<string, string>}>
     */
    public function submittedValues(array $input): array
    {
        $sections = [[
            'title' => 'Путевой лист',
            'fields' => $this->submittedFields($input, [
                'number' => 'Номер путевого листа', 'from' => 'Начало периода', 'to' => 'Окончание периода',
                'odometerEnd' => 'Конечный одометр, км', 'fuelRemaining' => 'Конечный остаток топлива, л',
            ]),
        ]];
        foreach ([
            'trips' => ['Поездка', ['date' => 'Дата', 'distance' => 'Расстояние, км', 'country' => 'Страна', 'cityType' => 'Тип населённого пункта', 'city' => 'Населённый пункт', 'streetType' => 'Тип улицы', 'street' => 'Улица', 'house' => 'Дом', 'enterprise' => 'Предприятие', 'latitude' => 'Широта', 'longitude' => 'Долгота']],
            'refuelings' => ['Заправка', ['date' => 'Дата', 'fuelType' => 'Вид топлива', 'quantity' => 'Количество, л']],
            'absences' => ['Период без поездок', ['from' => 'Начало', 'to' => 'Окончание']],
        ] as $key => [$title, $fields]) {
            $rows = $input[$key] ?? [];
            if (!is_array($rows)) {
                continue;
            }
            $number = 0;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $submitted = $this->submittedFields($row, $fields);
                if ([] !== $submitted) {
                    $sections[] = ['title' => $title.' '.++$number, 'fields' => $submitted];
                }
            }
        }

        return $sections;
    }

    /**
     * @param array<string, mixed>  $input
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private function submittedFields(array $input, array $fields): array
    {
        $values = [];
        foreach ($fields as $key => $label) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $values[$label] = $input[$key];
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $input */
    public function createCommand(string $vehicleId, array $input): CreateWaybillCommand
    {
        $period = WaybillPeriod::fromDates(
            $this->periodDate($this->text($input, 'from')),
            $this->periodDate($this->text($input, 'to'), endOfDay: true),
        );
        $initialOdometer = filter_var($this->text($input, 'initialOdometer'), FILTER_VALIDATE_INT);
        if (false === $initialOdometer) {
            throw new AppException('Начальное показание одометра не указано.');
        }
        $initialFuel = $this->text($input, 'initialFuel');
        if ('' === trim($initialFuel)) {
            throw new AppException('Начальный остаток топлива не указан.');
        }
        $trips = $this->trips($input);

        return new CreateWaybillCommand($vehicleId, $period, $this->odometerEnd($input), $this->fuel($initialFuel, null, $input),
            true, $initialOdometer, $initialFuel, $this->refuelings($input), $this->absences($input), $this->waybillNumber($input), ...$trips);
    }

    /** @param array<string, mixed> $input */
    public function updateCommand(Waybill $waybill, array $input): UpdateWaybillCommand
    {
        $period = WaybillPeriod::fromDates(
            $this->periodDate($this->text($input, 'from'), $waybill->period()->from()),
            $this->periodDate($this->text($input, 'to'), $waybill->period()->to(), endOfDay: true),
        );
        $trips = $this->trips($input, $waybill);
        $version = filter_var($this->text($input, 'version'), FILTER_VALIDATE_INT);
        if (false === $version || $version < 1) {
            throw new AppException('Версия путевого листа не указана. Обновите страницу.');
        }

        return new UpdateWaybillCommand($waybill->getId(), $version, $period, $this->odometerEnd($input), $this->fuel((string) $waybill->fuelStart(), $waybill->fuelOrNull(), $input),
            true, $this->absences($input, $waybill), $this->refuelings($input, $waybill), $this->waybillNumber($input, $waybill->getNumber()), ...$trips);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<TripInput>
     */
    private function trips(array $input, ?Waybill $waybill = null): array
    {
        $known = [];
        foreach ($waybill?->trips() ?? [] as $trip) {
            $known[(string) $trip->id] = $trip;
        }
        $rows = $input['trips'] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new AppException('Некорректный список поездок.');
        }
        $trips = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные поездки.');
            }
            $id = trim($this->text($row, 'id'));
            if ('' !== $id && !Uuid::isValid($id)) {
                throw new AppException('Некорректный идентификатор поездки.');
            }
            $distance = filter_var(trim($this->text($row, 'distance')), FILTER_VALIDATE_INT);
            if (false === $distance) {
                throw new AppException('Укажите целое расстояние поездки в километрах.');
            }
            $originValue = $this->text($row, 'origin');
            $origin = '' === $originValue ? RouteLogOrigin::Manual : RouteLogOrigin::tryFrom($originValue);
            if (null === $origin) {
                throw new AppException('Некорректное происхождение поездки.');
            }
            $pairId = trim($this->text($row, 'pairId'));
            if ('' !== $pairId && !Uuid::isValid($pairId)) {
                throw new AppException('Некорректный идентификатор автоматической пары.');
            }
            $originalDate = null;
            $originalDestination = null;
            if ('' !== $this->text($row, 'originalDate')) {
                $originalDistance = filter_var(trim($this->text($row, 'originalDistance')), FILTER_VALIDATE_INT);
                if (false === $originalDistance) {
                    throw new AppException('Укажите исходное расстояние автоматической поездки.');
                }
                $originalDate = $this->tripDate($this->text($row, 'originalDate'));
                $originalDestination = new Destination($this->location($row, 'original'), $originalDistance);
            }
            $original = $known[$id] ?? null;
            $dateInput = $this->text($row, 'date');
            $location = $this->location($row);
            if (null !== $original) {
                $location = $location->withCoordinatesFromUnchangedAddress($original->destination->location);
            }
            $trips[] = new TripInput(
                '' === $id ? null : Uuid::fromString($id),
                $this->tripDate($dateInput, $original?->date),
                new Destination($location, $distance),
                $origin,
                '' === $pairId ? null : Uuid::fromString($pairId),
                $originalDate,
                $originalDestination,
                $this->coordinateUpdate($row, $location),
                $this->text($row, 'locationProof'),
                $this->coordinateOriginal($row, $location),
            );
        }

        return $trips;
    }

    /** @param array<string, mixed> $row */
    private function coordinateOriginal(array $row, Location $location): ?Location
    {
        $encoded = $this->text($row, 'coordinateOriginal');
        if ('' === $encoded || !$location->isReference()) {
            return null;
        }
        try {
            $data = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new AppException('Некорректный исходный снимок точки.', previous: $exception);
        }
        if (!is_array($data)) {
            throw new AppException('Некорректный исходный снимок точки.');
        }

        return Location::fromArray($data);
    }

    /** @param array<string, mixed> $row */
    private function coordinateUpdate(array $row, Location $location): ?Location
    {
        if (!$location->isReference() || (!array_key_exists('latitude', $row) && !array_key_exists('longitude', $row))) {
            return null;
        }
        if (array_key_exists('latitude', $row) !== array_key_exists('longitude', $row)) {
            throw new AppException('Укажите и широту, и долготу.');
        }
        if ('1' === $this->text($row, 'coordinatesOmitted') && '1' !== $this->text($row, 'editCoordinates')
            && '' === trim($this->text($row, 'latitude')) && '' === trim($this->text($row, 'longitude'))) {
            return null;
        }

        return $this->locationMapper->fromArray([
            'id' => (string) $location->id,
            'country' => '', 'city' => null, 'street' => '', 'house' => '',
            'latitude' => $this->text($row, 'latitude'),
            'longitude' => $this->text($row, 'longitude'),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function location(array $row, string $prefix = ''): Location
    {
        $field = static fn (string $name): string => '' === $prefix ? lcfirst($name) : $prefix.$name;
        $id = trim($this->text($row, $field('LocationId')));
        $addressData = [
            'country' => $this->text($row, $field('Country')),
            'city' => $this->text($row, $field('City')),
            'cityType' => $this->text($row, $field('CityType')),
            'streetType' => $this->text($row, $field('StreetType')),
            'street' => $this->text($row, $field('Street')),
            'house' => $this->text($row, $field('House')),
            'enterprise' => $this->text($row, $field('Enterprise')),
            'latitude' => $this->text($row, $field('Latitude')),
            'longitude' => $this->text($row, $field('Longitude')),
        ];
        if ('' !== $id && '1' === $this->text($row, $field('Linked'))) {
            if (!Uuid::isValid($id)) {
                throw new AppException('Некорректный идентификатор точки маршрута.');
            }
            $seen = $this->text($row, $field('SeenAddress'));
            if ('' !== $seen) {
                $address = $this->locationMapper->fromArray(['id' => ''] + $addressData);
                $matchesSeen = $this->matchesSeenAddress($seen, $this->locationMapper->present($address), array_key_exists($field('StreetType'), $row));
                if (!$matchesSeen) {
                    // Адрес изменили вручную без JS — это новая точка, а не правка справочника.
                    return $address;
                }
            }

            return Location::reference(Uuid::fromString($id));
        }

        return $this->locationMapper->fromArray(['id' => $this->text($row, $field('LocationId'))] + $addressData);
    }

    public function addressKey(Location $location): string
    {
        return implode('|', [
            $location->country,
            null === $location->city ? '' : $location->city->name,
            null === $location->city || null === $location->city->type ? '' : $location->city->type->value,
            $location->streetType->value ?? '',
            $location->street,
            $location->house,
            $location->enterprise ?? '',
        ]);
    }

    /** @param array<string, mixed> $address */
    public function matchesSeenAddress(string $seen, array $address, bool $streetTypeProvided): bool
    {
        $text = static fn (string $key): string => is_string($address[$key] ?? null) ? $address[$key] : '';
        $prefix = [$text('country'), $text('city'), $text('cityType')];
        $suffix = [$text('street'), $text('house'), $text('enterprise')];

        return $seen === implode('|', [...$prefix, $text('streetType'), ...$suffix])
            || (!$streetTypeProvided && $seen === implode('|', [...$prefix, ...$suffix]));
    }

    /** @return array<string, string> */
    public function blankTrip(): array
    {
        return [
            'id' => '', 'date' => '', 'locationId' => '', 'locationProof' => '', 'coordinateOriginal' => '', 'coordinatesOmitted' => '', 'editCoordinates' => '', 'linked' => '', 'seenAddress' => '', 'country' => '', 'city' => '', 'cityType' => '', 'streetType' => '', 'street' => '', 'house' => '', 'enterprise' => '',
            'latitude' => '', 'longitude' => '', 'distance' => '', 'origin' => RouteLogOrigin::Manual->value, 'pairId' => '',
            'originalDate' => '', 'originalDistance' => '', 'originalLocationId' => '', 'originalCountry' => '', 'originalCity' => '', 'originalCityType' => '', 'originalStreetType' => '', 'originalStreet' => '', 'originalHouse' => '', 'originalEnterprise' => '',
            'originalLatitude' => '', 'originalLongitude' => '',
        ];
    }

    /** @return array<string, string> */
    public function blankRefueling(): array
    {
        return ['id' => '', 'date' => '', 'fuelType' => '', 'quantity' => ''];
    }

    /** @param array<string, mixed> $input */
    private function refuelings(array $input, ?Waybill $waybill = null): RefuelingInputs
    {
        $known = [];
        foreach ($waybill?->refuelingOperations()->all() ?? [] as $operation) {
            $known[(string) $operation->id] = $operation;
        }
        $rows = $input['refuelings'] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new AppException('Некорректный список заправок.');
        }
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные заправки.');
            }
            $id = trim($this->text($row, 'id'));
            if ('' !== $id && !Uuid::isValid($id)) {
                throw new AppException('Некорректный идентификатор заправки.');
            }
            $type = FuelType::tryFrom($this->text($row, 'fuelType'));
            if (null === $type) {
                throw new AppException('Укажите вид топлива заправки.');
            }
            try {
                $quantity = BigDecimal::of(trim($this->text($row, 'quantity')));
            } catch (MathException $exception) {
                throw new AppException('Укажите корректное количество топлива.', previous: $exception);
            }
            $result[] = new RefuelingInput('' === $id ? null : Uuid::fromString($id), $this->date($this->text($row, 'date'), ($known[$id] ?? null)?->date), $type, $quantity);
        }

        return new RefuelingInputs(...$result);
    }

    /** @return array<string, string> */
    public function blankAbsence(): array
    {
        return ['from' => '', 'to' => ''];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<WaybillPeriod>
     */
    private function absences(array $input, ?Waybill $waybill = null): array
    {
        $rows = $input['absences'] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new AppException('Некорректный список периодов без поездок.');
        }
        $unchanged = [];
        $unchangedWithTime = [];
        foreach ($waybill?->absences() ?? [] as $absence) {
            $unchanged[$absence->from()->format('Y-m-d').'/'.$absence->to()->format('Y-m-d')] = $absence;
            $unchangedWithTime[$absence->from()->format('Y-m-d\TH:i:s').'/'.$absence->to()->format('Y-m-d\TH:i:s')] = $absence;
        }
        $absences = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные периода без поездок.');
            }
            $from = $this->text($row, 'from');
            $to = $this->text($row, 'to');
            $original = $unchanged[$from.'/'.$to] ?? $unchangedWithTime[$this->dateWithSeconds($from).'/'.$this->dateWithSeconds($to)] ?? null;
            if (null !== $original) {
                $absences[] = WaybillPeriod::fromDates(
                    $original->from()->setTime(0, 0),
                    $original->to()->setTime(23, 59, 59, 999999),
                );
                continue;
            }
            $absences[] = WaybillPeriod::fromDates(
                $this->periodDate($from),
                $this->periodDate($to, endOfDay: true),
            );
        }

        return $absences;
    }

    /** @param array<string, mixed> $input */
    private function fuel(string $initial, ?Fuel $existing, array $input): ?Fuel
    {
        $remaining = trim($this->text($input, 'fuelRemaining'));
        $type = $this->text($input, 'fuelType');
        if ('' === $remaining && null === $existing) {
            return null;
        }
        $remainingValue = '' === $remaining ? null : $this->number($remaining);
        $refuelings = $existing?->refuelingsOrNull() ?? new Refuelings();

        return new Fuel($initial, $remainingValue, $refuelings, $type);
    }

    /** @param array<string, mixed> $input */
    private function waybillNumber(array $input, ?int $current = null): ?int
    {
        $value = $this->text($input, 'number');
        if ('' === $value) {
            return $current;
        }
        if (1 !== preg_match('/\A[+-]?[0-9]+\z/', $value)) {
            throw new AppException('Укажите номер путевого листа целым числом.');
        }
        $digits = ltrim($value, '+-0');
        $normalized = (str_starts_with($value, '-') ? '-' : '').('' === $digits ? '0' : $digits);
        $number = filter_var($normalized, FILTER_VALIDATE_INT);
        if (false === $number) {
            throw new AppException('Номер путевого листа выходит за пределы представления целого числа.');
        }

        return $number;
    }

    /** @param array<string, mixed> $input */
    private function odometerEnd(array $input): ?int
    {
        $odometer = trim($this->text($input, 'odometerEnd'));
        $value = '' === $odometer ? null : filter_var($odometer, FILTER_VALIDATE_INT);
        if (false === $value) {
            throw new AppException('Укажите целое конечное показание одометра.');
        }

        return $value;
    }

    private function periodDate(string $input, ?\DateTimeImmutable $existing = null, bool $endOfDay = false): \DateTimeImmutable
    {
        if (null !== $existing && $existing->format('Y-m-d') === $input) {
            return $endOfDay ? $existing->setTime(23, 59, 59, 999999) : $existing->setTime(0, 0);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);
        if (false === $date || $date->format('Y-m-d') !== $input) {
            throw new AppException('Укажите корректную дату периода.');
        }

        return $endOfDay ? $date->setTime(23, 59, 59, 999999) : $date;
    }

    private function dateWithSeconds(string $input): string
    {
        return 1 === preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $input) ? $input.':00' : $input;
    }

    private function tripDate(string $input, ?\DateTimeImmutable $existing = null): \DateTimeImmutable
    {
        return $this->date($input, $existing)->setTime(0, 0);
    }

    private function date(string $input, ?\DateTimeImmutable $existing = null): \DateTimeImmutable
    {
        if (null !== $existing) {
            $sameDay = $existing->format('Y-m-d') === $input;
            $sameSecond = $existing->format('Y-m-d\TH:i:s') === $input;
            $sameMinute = '00' === $existing->format('s') && $existing->format('Y-m-d\TH:i') === $input;
            if ($sameDay || $sameSecond || $sameMinute) {
                return $existing;
            }
        }
        foreach (['Y-m-d', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $input);
            if (false !== $date && $date->format($format) === $input) {
                return $date;
            }
        }

        throw new AppException('Укажите корректную дату.');
    }

    private function number(string $input): float
    {
        try {
            $decimal = BigDecimal::of(trim($input));
        } catch (MathException $exception) {
            throw new AppException('Укажите корректное количество топлива.', previous: $exception);
        }
        $value = (float) (string) $decimal;
        if (!is_finite($value) || !$decimal->isEqualTo((string) $value)) {
            throw new AppException('Точность количества топлива не поддерживается без потери данных.');
        }

        return $value;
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
}
