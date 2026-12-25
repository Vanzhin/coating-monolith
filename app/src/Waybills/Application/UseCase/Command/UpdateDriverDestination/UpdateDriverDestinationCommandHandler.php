<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateDriverDestination;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\DestinationChangeResult;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;

final readonly class UpdateDriverDestinationCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
        private LocationCatalog $locations,
        private RouteSnapshotSigner $signer,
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

        $settings = $this->locations->actualizeSettings($profile->getRouteSettings());
        if (null === $command->snapshotSignature || '' === $command->snapshotSignature || !$this->signer->verify($profile->getId(), $settings, $command->snapshotSignature)) {
            $changed = $this->locations->changedSeenLocation([(string) $command->locationProof], $settings);
            if (null !== $changed) {
                throw new LocationSnapshotConflictException($changed);
            }
            throw new AppException('Направления изменились. Обновите страницу и повторите операцию.');
        }
        $seen = $this->locations->seenLocations((string) $command->locationProof);
        $destinations = $settings->destinations();
        if (!isset($destinations[$command->index])) {
            throw new AppException('Точка маршрута не найдена.');
        }
        $destinations[$command->index] = $command->destination;

        $transitions = [];
        $route = $this->locations->synchronizeSettings(new RouteSettings($settings->base, ...$destinations), $settings, $seen, destinationCoordinatesProvided: [$command->index => $command->coordinatesProvided], transitions: $transitions);
        $profile->replaceDestinations(...$route->destinations());
        $this->profiles->add($profile);

        $signature = $command->withTransitions ? $this->signer->sign($profile->getId(), $this->locations->actualizeSettings($profile->getRouteSettings())) : '';

        return new DestinationChangeResult($signature, $transitions);
    }
}
