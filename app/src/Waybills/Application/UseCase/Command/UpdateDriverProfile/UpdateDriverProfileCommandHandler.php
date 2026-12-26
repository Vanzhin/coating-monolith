<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateDriverProfile;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\DriverProfileAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class UpdateDriverProfileCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private DriverProfileRepositoryInterface $profiles,
        private DriverProfileAccessControl $access,
        private LocationCatalog $locations,
    ) {
    }

    public function __invoke(UpdateDriverProfileCommand $command): void
    {
        $this->profiles->withLocked((string) $command->id, fn (?DriverProfile $profile) => $this->write($profile, $command));
    }

    private function write(?DriverProfile $profile, UpdateDriverProfileCommand $command): void
    {
        if (null === $profile) {
            throw new AppException('Карточка водителя не найдена.', Response::HTTP_NOT_FOUND);
        }
        if (!$this->access->canEdit($profile)) {
            throw new ForbiddenException();
        }
        $currentSettings = $this->locations->actualizeSettings($profile->getRouteSettings());
        $route = $this->locations->synchronizeSettings(DriverProfile::routeWithLocationReferences($command->routeSettings), $currentSettings);
        $profile->changeRouteSettings($route->base, ...$route->destinations());
        $profile->changeDriverDetails($command->driverDetails);
        $this->profiles->add($profile);
    }
}
