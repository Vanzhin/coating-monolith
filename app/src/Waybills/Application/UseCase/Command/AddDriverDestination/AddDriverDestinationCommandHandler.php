<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\AddDriverDestination;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\DestinationChangeResult;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;

final readonly class AddDriverDestinationCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
        private LocationCatalog $locations,
    ) {
    }

    public function __invoke(AddDriverDestinationCommand $command): string|DestinationChangeResult
    {
        $result = $this->profiles->withLockedOwner($this->access->currentUserId(), fn (?DriverProfile $profile): DestinationChangeResult => $this->write($profile, $command));

        return $command->withTransitions ? $result : $result->signature;
    }

    private function write(?DriverProfile $profile, AddDriverDestinationCommand $command): DestinationChangeResult
    {
        $profile = $profile ?? throw new AppException('Сначала заполните карточку водителя.');
        if (!$this->access->canEdit($profile)) {
            throw new ForbiddenException();
        }

        $location = $this->locations->resolveForProfile($command->destination->location);
        $profile->addDestination($location, new PositiveNumber($command->destination->distance));
        $this->profiles->add($profile);

        return new DestinationChangeResult('', []);
    }
}
