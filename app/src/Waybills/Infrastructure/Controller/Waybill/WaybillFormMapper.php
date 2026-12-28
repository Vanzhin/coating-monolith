<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\LocationViewDTO;
use App\Waybills\Application\DTO\RefuelingInput;
use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\VehicleDTO;
use App\Waybills\Application\DTO\WaybillDestinationDTO;
use App\Waybills\Application\DTO\WaybillPreviewTripDTO;
use App\Waybills\Application\DTO\WaybillRoutePreviewDTO;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesResult;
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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Uid\Uuid;

final class WaybillFormMapper
{
    public function __construct(
        private readonly LocationFormMapper $locationMapper,
        private readonly WaybillCreationInputMapper $creationInputMapper = new WaybillCreationInputMapper(),
    ) {
    }

    public function version(string $value): int
    {
        $version = filter_var($value, FILTER_VALIDATE_INT);
        if (false === $version || $version < 1) {
            throw new AppException('Версия путевого листа не указана. Обновите страницу.');
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $posted
     * @param array<string, mixed> $input
     */
    public function postedInput(array $posted, array &$input, bool $creating = false): void
    {
        $request = new InputBag($posted);
        $keys = ['from', 'to', 'odometerEnd', 'fuelRemaining'];
        if ($request->has('number')) {
            $input['number'] = $request->getString('number');
        }
        if (!$creating) {
            $keys[] = 'version';
        }
        $missing = false;
        foreach ($keys as $key) {
            if (!$request->has($key)) {
                $missing = true;
                continue;
            }
            $input[$key] = $request->getString($key);
        }
        $input['trips'] = [];
        foreach ($request->all('trips') as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные поездки.');
            }
            $trip = [];
            foreach ($this->blankTrip() as $key => $unused) {
                if (in_array($key, ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'], true) && !array_key_exists($key, $row)) {
                    continue;
                }
                $value = $row[$key] ?? '';
                if (!is_string($value)) {
                    throw new AppException('Некорректные данные поездки.');
                }
                $trip[$key] = $value;
            }
            $input['trips'][] = $trip;
        }
        $input['refuelings'] = [];
        foreach ($request->all('refuelings') as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные заправки.');
            }
            $refueling = [];
            foreach ($this->blankRefueling() as $key => $unused) {
                $value = $row[$key] ?? '';
                if (!is_string($value)) {
                    throw new AppException('Некорректные данные заправки.');
                }
                $refueling[$key] = $value;
            }
            $input['refuelings'][] = $refueling;
        }
        $input['absences'] = [];
        foreach ($request->all('absences') as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные периода без поездок.');
            }
            $absence = [];
            foreach ($this->blankAbsence() as $key => $unused) {
                $value = $row[$key] ?? '';
                if (!is_string($value)) {
                    throw new AppException('Некорректные данные периода без поездок.');
                }
                $absence[$key] = $value;
            }
            $input['absences'][] = $absence;
        }
        foreach (['destinationSelectionSubmitted', 'destinationSelectionFormat', 'destinationSelectionMode', 'destinationSelection', 'destinationFallbackMode', 'destinationFallback'] as $key) {
            if (array_key_exists($key, $posted)) {
                $input[$key] = $posted[$key];
            }
        }
        $input['fillReceipt'] = $request->getString('fillReceipt');
        if ($missing) {
            throw new AppException('Форма заполнена не полностью. Обновите страницу и повторите операцию.');
        }
        if ('1' !== $request->getString('tripsSubmitted')) {
            throw new AppException('Список поездок не был передан. Обновите страницу и повторите операцию.');
        }
        if ('1' !== $request->getString('refuelingsSubmitted')) {
            throw new AppException('Список заправок не был передан. Обновите страницу и повторите операцию.');
        }
        if ('1' !== $request->getString('absencesSubmitted')) {
            throw new AppException('Список периодов без поездок не был передан. Обновите страницу и повторите операцию.');
        }
        if ('1' === $request->getString('waybillFormStart')) {
            if ('1' !== $request->getString('waybillFormComplete')) {
                throw new AppException('Форма передана не полностью. Обновите страницу и повторите операцию.');
            }
        }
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
        return $this->withTripViews(
            $input,
            $this->tripViews($route),
            $this->locationMapper->view($route->predecessor()?->destination->location ?? $route->vehicle()->currentLocation()),
        );
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed> */
    public function withRoutePreview(array $input, WaybillRoutePreviewDTO $preview): array
    {
        return $this->withTripViews($input, $preview->trips, $preview->departure);
    }

    /**
     * @param array<string, mixed>        $input
     * @param list<WaybillPreviewTripDTO> $trips
     *
     * @return array<string, mixed>
     */
    private function withTripViews(array $input, array $trips, LocationViewDTO $departure): array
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
        $input['trips'] = $this->tripRowsFromViews($trips, $previousRows, $newRows);
        $input['initialLocation'] = get_object_vars($departure);

        return $input;
    }

    /** @param array<string, mixed> $input
     * @param array<string, Location> $locations
     *
     *  @return array<string, mixed> */
    public function hydrateLinkedTrips(array $input, array $locations): array
    {
        return $this->hydrateLinkedTripViews($input, array_map($this->locationMapper->view(...), $locations));
    }

    /**
     * @param array<string, mixed>           $input
     * @param array<string, LocationViewDTO> $locations
     *
     * @return array<string, mixed>
     */
    public function hydrateLinkedTripViews(array $input, array $locations): array
    {
        foreach ($input['trips'] ?? [] as $index => $row) {
            if (!is_array($row) || '1' !== ($row['linked'] ?? '') || !isset($locations[$row['locationId'] ?? ''])) {
                continue;
            }
            if (array_key_exists('country', $row) || array_key_exists('city', $row) || array_key_exists('street', $row) || array_key_exists('house', $row)) {
                continue;
            }
            $location = $locations[$row['locationId']];
            $fields = array_intersect_key(get_object_vars($location), array_flip(['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']));
            $input['trips'][$index] = array_replace($fields, $row);
            $input['trips'][$index]['seenAddress'] = implode('|', [
                $location->country, $location->city ?? '', $location->cityType ?? '', $location->streetType ?? '',
                $location->street, $location->house, $location->enterprise ?? '',
            ]);
        }

        return $input;
    }

    /**
     * @param array<string, mixed>        $input
     * @param list<WaybillDestinationDTO> $destinations
     *
     * @return list<string>
     */
    public function formLocationIds(array $input, array $destinations): array
    {
        $ids = [];
        $initial = $input['initialLocation']['id'] ?? null;
        if (is_string($initial) && Uuid::isValid($initial)) {
            $ids[(string) Uuid::fromString($initial)] = true;
        }
        foreach (is_array($input['trips'] ?? null) ? $input['trips'] : [] as $row) {
            $id = is_array($row) && '1' === ($row['linked'] ?? '') ? ($row['locationId'] ?? null) : null;
            if (is_string($id) && Uuid::isValid($id)) {
                $ids[(string) Uuid::fromString($id)] = true;
            }
        }
        foreach ($destinations as $destination) {
            if (null !== $destination->location->id) {
                $ids[$destination->location->id] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return array{routeDestinations: list<WaybillDestinationDTO>, destinationIds: list<string>, canEditRoutes: bool} */
    public function routeSelectionContext(GetWaybillDriverRoutesResult $routes): array
    {
        $destinations = $routes->routeSettings->destinations ?? [];

        return [
            'routeDestinations' => $destinations,
            'destinationIds' => array_values(array_filter(array_map(
                static fn (WaybillDestinationDTO $destination): ?string => $destination->location->id,
                $destinations,
            ))),
            'canEditRoutes' => $routes->canEditRoutes,
        ];
    }

    /**
     * @param list<WaybillDestinationDTO> $destinations
     *
     * @return array<string, int>
     */
    public function routeIndexes(array $destinations): array
    {
        $indexes = [];
        foreach ($destinations as $index => $destination) {
            if (null !== $destination->location->id) {
                $indexes[$destination->location->id] = $index;
            }
        }

        return $indexes;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{mode: 'all'|'include'|'exclude', ids: list<string>}|null
     */
    public function destinationSelection(array $input): ?array
    {
        $submitted = $input['destinationSelectionSubmitted'] ?? '';
        $format = $input['destinationSelectionFormat'] ?? '';
        $hasCompact = array_key_exists('destinationSelectionMode', $input) || array_key_exists('destinationSelection', $input);
        $hasFallback = array_key_exists('destinationFallbackMode', $input) || array_key_exists('destinationFallback', $input);
        if ('1' !== $submitted) {
            if ('' === $submitted && '' === $format && !$hasCompact && !$hasFallback) {
                return null;
            }
            throw new AppException('Некорректный выбор направлений.');
        }
        if ('fallback' === $format && !$hasCompact && array_key_exists('destinationFallbackMode', $input)) {
            $mode = $input['destinationFallbackMode'];
            $values = $input['destinationFallback'] ?? [];
            if (!is_string($mode) || !in_array($mode, ['all', 'none', 'include', 'exclude'], true) || !is_array($values) || !array_is_list($values)) {
                throw new AppException('Некорректный выбор направлений.');
            }
            $ids = in_array($mode, ['all', 'none'], true) ? [] : $this->destinationIds($values);

            return ['mode' => 'none' === $mode ? 'include' : $mode, 'ids' => $ids];
        }
        if ('compact' !== $format || $hasFallback || !$hasCompact) {
            throw new AppException('Некорректный формат выбора направлений.');
        }
        $mode = $input['destinationSelectionMode'] ?? null;
        $json = $input['destinationSelection'] ?? null;
        if (!is_string($mode) || !in_array($mode, ['all', 'include', 'exclude'], true) || !is_string($json)) {
            throw new AppException('Некорректный выбор направлений.');
        }
        try {
            $values = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new AppException('Некорректный выбор направлений.', previous: $exception);
        }
        if (!is_array($values) || !array_is_list($values)) {
            throw new AppException('Некорректный выбор направлений.');
        }
        $ids = $this->destinationIds($values);
        if ('all' === $mode && [] !== $ids) {
            throw new AppException('Некорректный выбор направлений.');
        }

        return ['mode' => $mode, 'ids' => $ids];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $availableIds
     *
     * @return array{list<string>|null, string, string, ?string}
     */
    public function destinationSelectionForRender(array $input, array $availableIds): array
    {
        try {
            $selection = $this->destinationSelection($input);
        } catch (AppException $exception) {
            return [[], '', '[]', $exception->getMessage()];
        }
        if (null === $selection) {
            return [null, 'all', '[]', null];
        }
        $selected = match ($selection['mode']) {
            'all' => null,
            'include' => array_values(array_intersect($availableIds, $selection['ids'])),
            'exclude' => array_values(array_diff($availableIds, $selection['ids'])),
        };

        return [$selected, $selection['mode'], json_encode($selection['ids']), null];
    }

    public function mergeFormErrors(?string $error, ?string $selectionError): ?string
    {
        if (null === $selectionError || $selectionError === $error) {
            return $error;
        }

        return null === $error ? $selectionError : $selectionError.' '.$error;
    }

    /** @param list<mixed> $values
     * @return list<string> */
    private function destinationIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (!is_string($value) || !Uuid::isValid($value)) {
                throw new AppException('Некорректный идентификатор направления.');
            }
            $id = (string) Uuid::fromString($value);
            if (isset($ids[$id])) {
                throw new AppException('Направление выбрано повторно.');
            }
            $ids[$id] = true;
        }

        return array_keys($ids);
    }

    /**
     * @param array<string, array<string, mixed>>|null $previousRows
     * @param list<array<string, mixed>>               $newRows
     *
     * @return list<array<string, string|null>>
     */
    private function tripRows(Route $route, ?array $previousRows = null, array $newRows = []): array
    {
        return $this->tripRowsFromViews($this->tripViews($route), $previousRows, $newRows);
    }

    /** @return list<WaybillPreviewTripDTO> */
    private function tripViews(Route $route): array
    {
        $views = [];
        foreach ($route->logs() as $trip) {
            $views[] = new WaybillPreviewTripDTO(
                (string) $trip->id, $trip->date, $this->locationMapper->view($trip->destination->location),
                $trip->distanceInKilometers(), $trip->origin->value, null,
            );
        }

        return $views;
    }

    /**
     * @param list<WaybillPreviewTripDTO>              $trips
     * @param array<string, array<string, mixed>>|null $previousRows
     * @param list<array<string, mixed>>               $newRows
     *
     * @return list<array<string, string|null>>
     */
    private function tripRowsFromViews(array $trips, ?array $previousRows, array $newRows): array
    {
        $rows = [];
        $pairId = null;
        foreach ($trips as $trip) {
            $automatic = RouteLogOrigin::Automatic->value === $trip->origin;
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
            $location = $trip->location;
            $previous = $previousRows[(string) $trip->id] ?? [];
            $newManual = null !== $previousRows && RouteLogOrigin::Manual->value === $trip->origin && !isset($previousRows[$trip->id]);
            if ($newManual && null !== $location->id) {
                foreach ($newRows as $key => $row) {
                    if (($row['locationId'] ?? '') === (string) $location->id && ($row['linked'] ?? '') === '1') {
                        $previous = $row;
                        unset($newRows[$key]);
                        break;
                    }
                }
            }
            $rows[] = [
                'id' => $newManual ? '' : (string) $trip->id,
                'date' => $trip->date->format('Y-m-d'),
                'locationId' => null === $location->id ? '' : (string) $location->id,
                'locationProof' => null !== $location->id && ($previous['locationId'] ?? '') === $location->id ? ($previous['locationProof'] ?? '') : $trip->locationProof,
                'seenAddress' => implode('|', [$location->country, $location->city ?? '', $location->cityType ?? '', $location->streetType ?? '', $location->street, $location->house, $location->enterprise ?? '']),
                'linked' => null === $location->id ? '0' : '1',
                'country' => $location->country,
                'city' => $location->city ?? '',
                'cityType' => $location->cityType ?? '',
                'streetType' => $location->streetType ?? '',
                'street' => $location->street,
                'house' => $location->house,
                'enterprise' => $location->enterprise ?? '',
                'latitude' => null === $location->latitude ? '' : (string) $location->latitude,
                'longitude' => null === $location->longitude ? '' : (string) $location->longitude,
                'distance' => (string) $trip->distance,
                'origin' => $trip->origin,
                'pairId' => $automatic ? (string) $currentPairId : ($previous['pairId'] ?? ''),
                'originalDate' => $automatic ? $trip->date->format('Y-m-d') : ($previous['originalDate'] ?? ''),
                'originalDistance' => $automatic ? (string) $trip->distance : ($previous['originalDistance'] ?? ''),
                'originalLocationId' => $automatic ? (null === $location->id ? '' : (string) $location->id) : ($previous['originalLocationId'] ?? ''),
                'originalCountry' => $automatic ? $location->country : ($previous['originalCountry'] ?? ''),
                'originalCity' => $automatic ? ($location->city ?? '') : ($previous['originalCity'] ?? ''),
                'originalCityType' => $automatic ? ($location->cityType ?? '') : ($previous['originalCityType'] ?? ''),
                'originalStreetType' => $automatic ? ($location->streetType ?? '') : ($previous['originalStreetType'] ?? ''),
                'originalStreet' => $automatic ? $location->street : ($previous['originalStreet'] ?? ''),
                'originalHouse' => $automatic ? $location->house : ($previous['originalHouse'] ?? ''),
                'originalEnterprise' => $automatic ? ($location->enterprise ?? '') : ($previous['originalEnterprise'] ?? ''),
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
            'initialLocation' => get_object_vars($vehicle->routeStartLocation ?? $vehicle->currentLocation ?? $vehicle->initialLocation),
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
        return new CreateWaybillCommand($vehicleId, $this->creationInputMapper->map($input));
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
            );
        }

        return $trips;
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
            $hasAddress = array_key_exists($field('Country'), $row) || array_key_exists($field('City'), $row)
                || array_key_exists($field('Street'), $row) || array_key_exists($field('House'), $row);
            if ('' !== $seen && $hasAddress) {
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
            'id' => '', 'date' => '', 'locationId' => '', 'locationProof' => '', 'linked' => '', 'seenAddress' => '', 'country' => '', 'city' => '', 'cityType' => '', 'streetType' => '', 'street' => '', 'house' => '', 'enterprise' => '',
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
