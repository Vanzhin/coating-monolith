<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Security;

use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class HmacRouteSnapshotSigner implements RouteSnapshotSigner
{
    public function __construct(
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    public function sign(string $driverId, RouteSettings $settings): string
    {
        return hash_hmac('sha256', $this->payload($driverId, $settings), $this->secret);
    }

    public function verify(string $driverId, RouteSettings $settings, string $signature): bool
    {
        return hash_equals($this->sign($driverId, $settings), $signature);
    }

    private function payload(string $driverId, RouteSettings $settings): string
    {
        $destinations = array_map(
            static fn (Destination $destination): array => [
                'location' => $destination->location->jsonSerialize(),
                'distance' => $destination->distance,
            ],
            $settings->destinations(),
        );

        return json_encode([
            'driver' => $driverId,
            'base' => $settings->base->jsonSerialize(),
            'destinations' => $destinations,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
