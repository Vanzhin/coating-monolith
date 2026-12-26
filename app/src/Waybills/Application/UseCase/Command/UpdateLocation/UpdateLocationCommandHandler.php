<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateLocation;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;

final readonly class UpdateLocationCommandHandler implements CommandHandlerInterface
{
    private LocationCatalog $locations;
    private LocationRepositoryInterface $repository;

    public function __construct(LocationRepositoryInterface $locations, LocationAccessControl $access, LocationSnapshotSigner $signer, ?LocationCatalog $catalog = null)
    {
        // Старые вызывающие коды создают хендлер напрямую; Symfony внедряет общий сервис.
        $this->locations = $catalog ?? new LocationCatalog($locations, $access, $signer);
        $this->repository = $locations;
    }

    public function __invoke(UpdateLocationCommand $command): UpdateLocationCommandResult
    {
        if (null !== $command->address->id && !$command->address->id->equals($command->id)) {
            throw new AppException('Некорректный идентификатор точки маршрута.');
        }
        $seen = $this->locations->seenLocations((string) $command->expectedSnapshotProof);

        return $this->repository->transactional(function () use ($command, $seen): UpdateLocationCommandResult {
            [$before, $after] = $this->locations->updateExistingWithTransition($command->address->withId($command->id), $seen, $command->coordinatesProvided);

            return new UpdateLocationCommandResult($after, $before);
        });
    }
}
