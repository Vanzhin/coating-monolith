<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Profile;

use App\Waybills\Infrastructure\Controller\Profile\DriverProfileController;
use PHPUnit\Framework\TestCase;

final class DriverProfileReviewFingerprintTest extends TestCase
{
    public function test_csrf_mask_changes_do_not_change_reviewed_values_but_coordinates_do(): void
    {
        $controller = (new \ReflectionClass(DriverProfileController::class))->newInstanceWithoutConstructor();
        $fingerprint = new \ReflectionMethod(DriverProfileController::class, 'reviewInputFingerprint');
        $input = ['_token' => 'first-mask', 'base' => ['latitude' => '0', 'longitude' => '0'], 'action' => 'review_conflict'];
        $reviewed = $fingerprint->invoke($controller, $input);
        $input['_token'] = 'second-mask';
        $input['action'] = 'confirm_conflict';
        self::assertSame($reviewed, $fingerprint->invoke($controller, $input));
        $input['base']['latitude'] = '1';
        self::assertNotSame($reviewed, $fingerprint->invoke($controller, $input));
    }
}
