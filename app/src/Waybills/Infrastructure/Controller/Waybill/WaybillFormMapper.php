<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\LocationViewDTO;
use App\Waybills\Application\DTO\VehicleDTO;
use App\Waybills\Application\DTO\WaybillDestinationDTO;
use App\Waybills\Application\DTO\WaybillEditData;
use App\Waybills\Application\DTO\WaybillPreviewTripDTO;
use App\Waybills\Application\DTO\WaybillRoutePreviewDTO;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesResult;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Uid\Uuid;

final class WaybillFormMapper
{
    public function __construct(
        private readonly LocationFormMapper $locationMapper,
        private readonly WaybillInputMapper $inputMapper = new WaybillInputMapper(),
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
    public function input(WaybillEditData $waybill): array
    {
        return [
            'version' => (string) $waybill->version,
            'number' => (string) $waybill->number,
            'initialOdometer' => (string) $waybill->odometerStart,
            'initialFuel' => $waybill->fuelStart,
            'consumptionRate' => null === $waybill->consumptionRate ? '' : (string) $waybill->consumptionRate,
            'vehicleModel' => $waybill->vehicleModel,
            'vehicleType' => $waybill->vehicleType ?? '',
            'vehicleRegistrationNumber' => $waybill->registrationNumber,
            'driverName' => $waybill->driverName ?? 'Не указан',
            'availableFuelTypes' => $waybill->fuelTypes,
            'defaultFuelType' => $waybill->defaultFuelType,
            'legacyRefuelingTotal' => $waybill->legacyRefuelingTotal,
            'initialLocation' => get_object_vars($waybill->departure),
            'predecessorDate' => $waybill->predecessorDate?->format('Y-m-d') ?? '',
            'blankTrip' => $this->blankTrip(),
            'from' => $waybill->period->from->format('Y-m-d'),
            'to' => $waybill->period->to->format('Y-m-d'),
            'odometerEnd' => null === $waybill->odometerEnd ? '' : (string) $waybill->odometerEnd,
            'fuelType' => $waybill->fuelType ?? $waybill->defaultFuelType,
            'refuelings' => array_map(static fn ($operation): array => [
                'id' => (string) $operation->id,
                'date' => $operation->date->format('Y-m-d\TH:i:s'),
                'fuelType' => $operation->fuelType,
                'quantity' => $operation->quantity,
            ], $waybill->refuelings),
            'fuelRemaining' => null === $waybill->fuelRemaining ? '' : (string) $waybill->fuelRemaining,
            'trips' => $this->tripRowsFromViews($waybill->trips, null, []),
            'absences' => array_map(static fn ($absence): array => [
                'from' => $absence->from->format('Y-m-d'),
                'to' => $absence->to->format('Y-m-d'),
            ], $waybill->absences),
        ];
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

    /** @param array<string, mixed> $input
     *  @return list<string> */
    public function linkedTripLocationIds(array $input): array
    {
        $ids = [];
        $rows = $input['trips'] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        foreach ($rows as $row) {
            if (is_array($row) && '1' === ($row['linked'] ?? '') && is_string($row['locationId'] ?? null) && '' !== $row['locationId']) {
                $ids[] = $row['locationId'];
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $input */
    public function manualTripIndex(string $index, array $input): int
    {
        if (!preg_match('/^(0|[1-9][0-9]*)$/D', $index) || !isset($input['trips'][(int) $index])) {
            throw new AppException('Некорректная поездка для ручного ввода адреса.');
        }

        return (int) $index;
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed> */
    public function switchTripToManual(array $input, int $index, bool $coordinatesProvided): array
    {
        $input['trips'][$index]['locationId'] = '';
        $input['trips'][$index]['linked'] = '0';
        $input['trips'][$index]['seenAddress'] = '';
        $input['trips'][$index]['locationProof'] = '';
        if (!$coordinatesProvided) {
            $input['trips'][$index]['latitude'] = '';
            $input['trips'][$index]['longitude'] = '';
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
        return new CreateWaybillCommand($vehicleId, $this->inputMapper->map($input));
    }

    /** @param array<string, mixed> $input */
    public function updateCommand(string $waybillId, array $input): UpdateWaybillCommand
    {
        return new UpdateWaybillCommand($waybillId, $this->version($this->text($input, 'version')), $this->inputMapper->mapForUpdate($input));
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

    /** @return array<string, string> */
    public function blankAbsence(): array
    {
        return ['from' => '', 'to' => ''];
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
