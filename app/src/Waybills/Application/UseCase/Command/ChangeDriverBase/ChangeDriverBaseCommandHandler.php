<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\ChangeDriverBase;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;

final readonly class ChangeDriverBaseCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
        private LocationCatalog $locations,
    ) {
    }

    public function __invoke(ChangeDriverBaseCommand $command): void
    {
        $this->profiles->withLockedOwner($this->access->currentUserId(), function (?DriverProfile $profile) use ($command): void {
            $profile ??= throw new AppException('Сначала заполните карточку водителя.');
            if (!$this->access->canEdit($profile)) {
                throw new ForbiddenException();
            }

            $id = $command->base->id;
            if (null !== $id && $profile->getBase()?->id?->equals($id)) {
                return;
            }

            $address = null === $id ? $command->base : Location::reference($id);
            $profile->changeBase($this->locations->resolveForProfile($address));
            $this->profiles->add($profile);
        });
    }
}
