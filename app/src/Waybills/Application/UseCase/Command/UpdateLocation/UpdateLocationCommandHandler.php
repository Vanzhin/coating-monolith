<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateLocation;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class UpdateLocationCommandHandler implements CommandHandlerInterface
{
    public function __construct(private LocationRepositoryInterface $locations, private LocationAccessControl $access, private LocationSnapshotSigner $signer)
    {
    }

    public function __invoke(UpdateLocationCommand $command): UpdateLocationCommandResult
    {
        $seen = $this->signer->verify(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), (string) $command->expectedSnapshotProof);
        if (null === $seen || !isset($seen[(string) $command->id])) {
            throw new LocationSnapshotConflictException();
        }
        $location = $this->locations->findOneById((string) $command->id, forUpdate: true)
            ?? throw new AppException('Точка маршрута не найдена.', Response::HTTP_NOT_FOUND);
        if (!$this->access->canEdit($location)) {
            throw new ForbiddenException();
        }
        if (!hash_equals($seen[(string) $command->id], $location->snapshot()->snapshotHash())) {
            throw new LocationSnapshotConflictException($location->snapshot());
        }
        if (!$command->address->hasAddress()) {
            throw new AppException('Укажите адрес точки маршрута.');
        }

        $address = $command->address->withId($command->id);
        $location->change($address->withCoordinatesFromUnchangedAddress($location->snapshot()), new \DateTimeImmutable());
        $this->locations->add($location);

        return new UpdateLocationCommandResult($location->snapshot());
    }
}
