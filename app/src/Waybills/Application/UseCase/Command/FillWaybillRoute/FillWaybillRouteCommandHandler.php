<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Application\Service\WaybillRouteBuilder;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Domain\Aggregate\Waybill\OdometerRange;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use App\Waybills\Domain\Service\Calendar\ProductionCalendar;
use App\Waybills\Domain\Service\WaybillRouteFiller;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final readonly class FillWaybillRouteCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private VehicleRepositoryInterface $vehicles,
        private WaybillRepositoryInterface $waybills,
        private WaybillAccessControl $access,
        private WaybillRouteBuilder $routes,
        private WaybillRouteFiller $filler,
        private ProductionCalendar $calendar,
        private LocationCatalog $locations,
        private RouteSnapshotSigner $signer,
    ) {
    }

    public function __invoke(FillWaybillRouteCommand $command): FillWaybillRouteCommandResult
    {
        $source = $command->command;
        [$waybill, $odometerStart] = $this->waybill($source);
        if (null !== $source->number) {
            Waybill::assertNumberIsValid($source->number);
        }
        $vehicle = $waybill->vehicle();
        $driver = $vehicle->driver()
            ?? throw new AppException('Для автоматического заполнения укажите водителя автомобиля.');
        $settings = $this->locations->actualizeSettings($driver->getRouteSettings());
        $odometerEnd = $source->odometerEnd
            ?? throw new AppException('Для автоматического заполнения укажите конечный одометр.');

        $previous = $this->waybills->findPredecessor($waybill);
        $departure = null === $previous ? $this->locations->actualize($vehicle->initialLocation()) : null;
        $trips = $this->locations->restoreTripCoordinates($waybill, $settings, $previous, ...$source->trips);
        $changes = $this->locations->pendingTripCoordinateChanges(...$source->trips);
        $trips = $this->overlayTripCoordinates($trips, $changes);
        $fixedRoute = $this->routes->buildFixedWithDeparture($waybill, $source->period, $previous, $source->routePresent, $departure, ...$trips);
        if (null === $fixedRoute) {
            throw new AppException('Для автоматического заполнения укажите маршрут.');
        }

        $destinationCount = count($settings->destinations());
        $fullPositions = 0 === $destinationCount ? [] : range(0, $destinationCount - 1);
        $fillSettings = $settings;
        $restrictedPositions = $fullPositions;
        if (null !== $command->destinationMode) {
            $signature = $command->snapshotSignature;
            if (null === $signature || '' === $signature) {
                throw new AppException('Выбор направлений не подтверждён. Обновите страницу и повторите операцию.');
            }
            if (!$this->signer->verify($driver->getId(), $settings, $signature)) {
                throw new AppException('Направления изменились. Обновите страницу и выберите направления заново.');
            }
            [$fillSettings, $restrictedPositions] = match ($command->destinationMode) {
                'all' => [$settings, $fullPositions],
                'include' => [$settings->onlyDestinations(...$command->destinationIndexes), $command->destinationIndexes],
                'exclude' => [$settings->exceptDestinations(...$command->destinationIndexes), array_values(array_filter($fullPositions, static fn (int $position): bool => !in_array($position, $command->destinationIndexes, true)))],
                default => throw new AppException('Некорректный режим выбора направлений.'),
            };
        }

        $result = $this->filler->fill(
            $fillSettings,
            $source->period,
            $fixedRoute,
            new OdometerRange($odometerStart, $odometerEnd),
            $this->calendar,
            ...$source->absences,
        );
        if (!$result->isSuccessful()) {
            return FillWaybillRouteCommandResult::failure($result->error() ?? 'Не удалось заполнить маршрут.');
        }
        $route = $result->route();
        if (null === $route) {
            return FillWaybillRouteCommandResult::failure('Не удалось заполнить маршрут.');
        }

        $destinations = $settings->destinations();
        $usedDestinations = [];
        foreach ($result->usedDirections() ?? [] as $localIndex) {
            $position = $restrictedPositions[$localIndex] ?? null;
            if (null === $position || !isset($destinations[$position])) {
                continue;
            }
            $usedDestinations[] = ['index' => $position, 'destination' => $destinations[$position]];
        }

        return FillWaybillRouteCommandResult::success($route, $usedDestinations);
    }

    /**
     * @param list<TripInput> $trips
     * @param array<string, array{after: \App\Waybills\Domain\Aggregate\Route\Location}> $changes
     * @return list<TripInput>
     */
    private function overlayTripCoordinates(array $trips, array $changes): array
    {
        return array_map(static function (TripInput $trip) use ($changes): TripInput {
            $id = $trip->destination->location->id;
            $change = null === $id ? null : ($changes[(string) $id] ?? null);
            if (null === $change) {
                return $trip;
            }

            return new TripInput(
                $trip->id, $trip->date, new Destination($change['after'], $trip->destination->distance),
                $trip->origin, $trip->pairId, $trip->originalDate, $trip->originalDestination,
                $trip->coordinateUpdate, $trip->locationProof, $trip->coordinateOriginal,
            );
        }, $trips);
    }

    /** @return array{Waybill, int} */
    private function waybill(CreateWaybillCommand|UpdateWaybillCommand $command): array
    {
        if ($command instanceof UpdateWaybillCommand) {
            $waybill = $this->waybills->findOneById($command->waybillId)
                ?? throw new AppException('Путевой лист не найден.', Response::HTTP_NOT_FOUND);
            $vehicle = $this->vehicles->findOneById($waybill->vehicleId())
                ?? throw new AppException('Автомобиль путевого листа не найден.', Response::HTTP_NOT_FOUND);
            if (!$this->access->canEdit($vehicle)) {
                throw new ForbiddenException();
            }
            $waybill->assertCanSave($vehicle);
            $waybill->assertEditable();
            if ($this->waybills->versionOf($waybill) !== $command->expectedVersion) {
                throw new AppException('Путевой лист изменился. Обновите данные и повторите операцию.');
            }

            return [$waybill, $waybill->odometerStart()];
        }

        if (!$this->access->canCreate()) {
            throw new ForbiddenException();
        }
        $vehicle = $this->vehicles->findOneById($command->vehicleId)
            ?? throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
        if (!$this->access->canCreateFor($vehicle)) {
            throw new ForbiddenException();
        }
        $waybill = Waybill::createDraft(Uuid::v7(), $command->number ?? 1, $vehicle, new DateTimeInterval($command->period->from(), $command->period->to()));
        $waybill->assertInitialReadingsMatchEntered($command->expectedOdometerStart, $command->expectedFuelStart);

        return [$waybill, $vehicle->currentOdometer()];
    }
}
