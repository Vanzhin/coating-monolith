<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateLocation;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;

final readonly class UpdateLocationCommandHandler implements CommandHandlerInterface
{
    public function __construct(private LocationRepositoryInterface $repository, private LocationCatalog $locations)
    {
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
