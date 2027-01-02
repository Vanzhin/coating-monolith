<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\DeleteDriverDestination;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;

final readonly class DeleteDriverDestinationCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
    ) {
    }

    public function __invoke(DeleteDriverDestinationCommand $command): int
    {
        return $this->profiles->withLockedOwner($this->access->currentUserId(), fn (?DriverProfile $profile): int => $this->write($profile, $command));
    }

    private function write(?DriverProfile $profile, DeleteDriverDestinationCommand $command): int
    {
        $profile = $profile ?? throw new AppException('Сначала заполните карточку водителя.');
        if (!$this->access->canEdit($profile)) {
            throw new ForbiddenException();
        }

        $id = $command->locationId ?? throw new AppException('Укажите точку направления.');
        $index = $profile->removeDestination($id);
        $this->profiles->add($profile);

        return $index;
    }
}
