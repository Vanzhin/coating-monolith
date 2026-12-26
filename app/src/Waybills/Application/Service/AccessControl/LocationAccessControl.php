<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service\AccessControl;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;

final readonly class LocationAccessControl
{
    public function __construct(private AccessGuard $guard, private AuthUserFetcherInterface $userFetcher)
    {
    }

    public function currentUserId(): string
    {
        return $this->userFetcher->getAuthUserId();
    }

    public function canSuggestAddresses(): bool
    {
        return $this->userFetcher->isAuthenticated();
    }

    public function canEdit(Location $location): bool
    {
        return $this->guard->isManager() || $location->isOwnedBy($this->currentUserId());
    }

    /** Актуальные данные доступны владельцу и через ранее сохранённые связи листа. */
    public function canReadForWaybill(Location $location, Waybill $waybill, ?RouteLog $previous): bool
    {
        if ($this->canEdit($location)) {
            return true;
        }

        $id = (string) $location->getId();
        $settings = $waybill->vehicle()->driver()?->getRouteSettings();
        $linked = [$previous?->destination->location, $settings?->base];
        foreach ($settings?->destinations() ?? [] as $destination) {
            $linked[] = $destination->location;
        }
        foreach ($waybill->trips() as $trip) {
            $linked[] = $trip->destination->location;
        }
        foreach ($linked as $reference) {
            if (null !== $reference?->id && (string) $reference->id === $id) {
                return true;
            }
        }

        return false;
    }
}
