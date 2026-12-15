<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Security;

use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Infrastructure\Security\HmacRouteSnapshotSigner;
use PHPUnit\Framework\TestCase;

final class HmacRouteSnapshotSignerTest extends TestCase
{
    public function test_sign_is_deterministic_and_verify_accepts_it(): void
    {
        $signer = new HmacRouteSnapshotSigner('secret');
        $settings = new RouteSettings(new Location('База'), new Destination(new Location('Точка'), 10));

        $signature = $signer->sign('driver-1', $settings);

        self::assertSame($signature, $signer->sign('driver-1', $settings));
        self::assertTrue($signer->verify('driver-1', $settings, $signature));
    }

    public function test_verify_detects_changed_driver_base_destination_and_order(): void
    {
        $signer = new HmacRouteSnapshotSigner('secret');
        $settings = new RouteSettings(
            new Location('База'),
            new Destination(new Location('А'), 10),
            new Destination(new Location('Б'), 20),
        );
        $signature = $signer->sign('driver-1', $settings);

        self::assertFalse($signer->verify('driver-2', $settings, $signature));
        self::assertFalse($signer->verify('driver-1', new RouteSettings(new Location('Другая база'), ...$settings->destinations()), $signature));

        $changed = new RouteSettings($settings->base, new Destination(new Location('А'), 99), new Destination(new Location('Б'), 20));
        self::assertFalse($signer->verify('driver-1', $changed, $signature));

        $reordered = new RouteSettings($settings->base, new Destination(new Location('Б'), 20), new Destination(new Location('А'), 10));
        self::assertFalse($signer->verify('driver-1', $reordered, $signature));

        self::assertFalse($signer->verify('driver-1', $settings, 'tampered'));
    }
}
