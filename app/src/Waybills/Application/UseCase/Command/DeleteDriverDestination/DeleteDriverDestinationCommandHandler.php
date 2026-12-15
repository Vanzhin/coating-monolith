<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\DeleteDriverDestination;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;

final readonly class DeleteDriverDestinationCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
        private LocationCatalog $locations,
        private RouteSnapshotSigner $signer,
    ) {
    }

    public function __invoke(DeleteDriverDestinationCommand $command): string
    {
        return $this->profiles->withLockedOwner($this->access->currentUserId(), fn (?DriverProfile $profile): string => $this->write($profile, $command));
    }

    private function write(?DriverProfile $profile, DeleteDriverDestinationCommand $command): string
    {
        $profile = $profile ?? throw new AppException('Сначала заполните карточку водителя.');
        if (!$this->access->canEdit($profile)) {
            throw new ForbiddenException();
        }

        $settings = $this->locations->actualizeSettings($profile->getRouteSettings());
        if (null === $command->snapshotSignature || '' === $command->snapshotSignature || !$this->signer->verify($profile->getId(), $settings, $command->snapshotSignature)) {
            throw new AppException('Направления изменились. Обновите страницу и повторите операцию.');
        }
        $destinations = $settings->destinations();
        if (!isset($destinations[$command->index])) {
            throw new AppException('Точка маршрута не найдена.');
        }
        unset($destinations[$command->index]);

        $route = $this->locations->synchronizeSettings(new RouteSettings($settings->base, ...array_values($destinations)), $settings);
        $profile->replaceDestinations(...$route->destinations());
        $this->profiles->add($profile);

        return $this->signer->sign($profile->getId(), $this->locations->actualizeSettings($profile->getRouteSettings()));
    }
}
