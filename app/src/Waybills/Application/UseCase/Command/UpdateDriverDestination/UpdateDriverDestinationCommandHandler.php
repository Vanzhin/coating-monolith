<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateDriverDestination;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\DestinationChangeResult;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;

final readonly class UpdateDriverDestinationCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
        private LocationCatalog $locations,
    ) {
    }

    public function __invoke(UpdateDriverDestinationCommand $command): ?DestinationChangeResult
    {
        $result = $this->profiles->withLockedOwner($this->access->currentUserId(), fn (?DriverProfile $profile): DestinationChangeResult => $this->write($profile, $command));

        return $command->withTransitions ? $result : null;
    }

    private function write(?DriverProfile $profile, UpdateDriverDestinationCommand $command): DestinationChangeResult
    {
        $profile = $profile ?? throw new AppException('Сначала заполните карточку водителя.');
        if (!$this->access->canEdit($profile)) {
            throw new ForbiddenException();
        }

        $id = $command->originalLocationId ?? throw new AppException('Укажите исходную точку направления.');
        $location = $this->locations->resolveForProfile($command->destination->location);
        $profile->changeDestination($id, $location, new PositiveNumber($command->destination->distance));
        $this->profiles->add($profile);

        return new DestinationChangeResult('', []);
    }
}
