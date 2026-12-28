<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\PreviewWaybillRoute;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\WaybillPreviewTripDTO;
use App\Waybills\Application\DTO\WaybillRoutePreviewDTO;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\FillWaybillRoute\FillWaybillRouteCommand;
use App\Waybills\Application\UseCase\Command\FillWaybillRoute\FillWaybillRouteCommandResult;
use App\Waybills\Domain\Aggregate\Route\DestinationSelectionOutdatedException;

final readonly class PreviewWaybillRouteQueryHandler implements QueryHandlerInterface
{
    public function __construct(
        private CommandBusInterface $commands,
        private LocationViewDTOTransformer $locations,
        private LocationSnapshotSigner $signer,
        private WaybillAccessControl $access,
    ) {
    }

    public function __invoke(PreviewWaybillRouteQuery $query): PreviewWaybillRouteResult
    {
        try {
            /** @var FillWaybillRouteCommandResult $result */
            $result = $this->commands->execute(new FillWaybillRouteCommand(
                $query->input, $query->destinationMode, $query->destinationIds, $query->vehicleId,
            ));
            if (!$result->isSuccessful()) {
                return new PreviewWaybillRouteResult(new ServiceError($result->error() ?? 'Не удалось заполнить маршрут.', 422));
            }
            $route = $result->route();
            if (null === $route) {
                throw new \LogicException('Успешный результат заполнения не содержит маршрут.');
            }
            $context = LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId();
            $trips = [];
            foreach ($route->logs() as $trip) {
                $location = $trip->destination->location;

                $trips[] = new WaybillPreviewTripDTO(
                    (string) $trip->id, $trip->date, $this->locations->fromLocation($location),
                    $trip->distanceInKilometers(), $trip->origin->value,
                    null === $location->id ? null : $this->signer->sign($context, $location),
                );
            }
            $used = array_map(static fn (array $item): array => [
                'index' => $item['index'],
                'location' => $item['destination']->location->jsonSerialize(),
                'distance' => $item['destination']->distance,
                'enterprise' => $item['destination']->enterprise,
            ], $result->usedDestinations());

            return new PreviewWaybillRouteResult(new WaybillRoutePreviewDTO(
                $this->locations->fromLocation($route->predecessor()?->destination->location ?? $route->vehicle()->currentLocation()),
                $trips,
                $used,
            ));
        } catch (DestinationSelectionOutdatedException $exception) {
            return new PreviewWaybillRouteResult(new ServiceError($exception->getMessage(), $exception->getCode()), selectionOutdated: true);
        } catch (AppException $exception) {
            return new PreviewWaybillRouteResult(new ServiceError($exception->getMessage(), $exception->getCode()));
        }
    }
}
