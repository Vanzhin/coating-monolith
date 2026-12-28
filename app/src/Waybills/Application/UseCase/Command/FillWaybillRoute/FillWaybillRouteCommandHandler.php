<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\WaybillInput;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\WaybillRouteBuilder;
use App\Waybills\Application\Service\WaybillValuesBuilder;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Domain\Aggregate\Waybill\OdometerRange;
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
        private WaybillValuesBuilder $values,
    ) {
    }

    public function __invoke(FillWaybillRouteCommand $command): FillWaybillRouteCommandResult
    {
        $source = $command->input instanceof UpdateWaybillCommand ? $command->input->input : $command->input;
        [$waybill, $odometerStart, $values] = $this->waybill($command->input, $command->vehicleId);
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
        $trips = $this->locations->restoreTripCoordinates($waybill, $settings, $previous, ...$values->trips);
        $period = $values->period;
        $absences = $values->absences;
        $fixedRoute = $this->routes->buildFixedWithDeparture($waybill, $period, $previous, $source->routePresent, $departure, ...$trips);
        if (null === $fixedRoute) {
            throw new AppException('Для автоматического заполнения укажите маршрут.');
        }

        $destinationCount = count($settings->destinations());
        $fullPositions = 0 === $destinationCount ? [] : range(0, $destinationCount - 1);
        $fillSettings = $settings;
        $restrictedPositions = $fullPositions;
        if (null !== $command->destinationMode) {
            $positions = $settings->destinationPositionsById(...$command->destinationIds);
            [$fillSettings, $restrictedPositions] = match ($command->destinationMode) {
                'all' => [$settings, $fullPositions],
                'include' => [$settings->onlyDestinations(...$positions), $positions],
                'exclude' => [$settings->exceptDestinations(...$positions), array_values(array_filter($fullPositions, static fn (int $position): bool => !in_array($position, $positions, true)))],
                default => throw new AppException('Некорректный режим выбора направлений.'),
            };
            $settings->assertSelectedDestinationsHaveUniqueIds($fillSettings);
        }
        $result = $this->filler->fill(
            $fillSettings,
            $period,
            $fixedRoute,
            new OdometerRange($odometerStart, $odometerEnd),
            $this->calendar,
            ...$absences,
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

    /** @return array{Waybill, int, \App\Waybills\Application\Service\WaybillValues} */
    private function waybill(WaybillInput|UpdateWaybillCommand $command, ?string $vehicleId): array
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

            return [$waybill, $waybill->odometerStart(), $this->values->buildForUpdate($command->input, $waybill)];
        }

        if (!$this->access->canCreate()) {
            throw new ForbiddenException();
        }
        $vehicle = null === $vehicleId ? null : $this->vehicles->findOneById($vehicleId);
        $vehicle = $vehicle
            ?? throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
        if (!$this->access->canCreateFor($vehicle)) {
            throw new ForbiddenException();
        }
        $values = $this->values->build($command, (string) $vehicle->fuelRemaining());
        $waybill = Waybill::createDraft(Uuid::v7(), $command->number ?? 1, $vehicle, new DateTimeInterval($values->period->from(), $values->period->to()));

        return [$waybill, $vehicle->currentOdometer(), $values];
    }
}
