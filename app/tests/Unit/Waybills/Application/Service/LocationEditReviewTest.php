<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationEditReview;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Infrastructure\Security\HmacLocationSnapshotSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class LocationEditReviewTest extends TestCase
{
    private function review(): LocationEditReview
    {
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $user->method('getAuthUserId')->willReturn('actor');
        $guard = new AccessGuard(new AuthChecker($this->createStub(AuthorizationCheckerInterface::class)));

        return new LocationEditReview(new HmacLocationSnapshotSigner('test-secret'), new LocationAccessControl($guard, $user));
    }

    /** @param array<string, mixed> $changes */
    private function location(array $changes = []): Location
    {
        return Location::fromArray(array_replace([
            'id' => '018f2a1d-9838-7c7d-9a45-2df9063bfe12', 'country' => 'Россия',
            'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1',
            'enterprise' => 'Склад', 'latitude' => 55.0, 'longitude' => 37.0,
        ], $changes));
    }

    public function test_review_merges_only_changed_fields_and_binds_both_snapshots(): void
    {
        $signer = new HmacLocationSnapshotSigner('test-secret');
        $review = $this->review();
        $original = $this->location();
        $current = $this->location(['latitude' => 0.0, 'longitude' => 0.0]);
        $input = Location::fromInputArray(['enterprise' => 'Моё']);
        $proof = $signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'actor', $original);
        $result = $review->propose($original, $proof, $input, $current);
        self::assertSame(0.0, $result->latitude);
        self::assertSame(0.0, $result->longitude);
        self::assertSame('Моё', $result->enterprise);
        $review->assertReviewed($current, $signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'actor', $current), $result, $review->signResult($result));
        $this->expectException(LocationSnapshotConflictException::class);
        $review->assertReviewed($this->location(['latitude' => 1.0, 'longitude' => 2.0]), $signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'actor', $current), $result, $review->signResult($result));
    }

    public function test_forged_original_snapshot_is_rejected(): void
    {
        $signer = new HmacLocationSnapshotSigner('test-secret');
        $this->expectException(AppException::class);
        $this->review()->propose($this->location(['latitude' => 1.0]), $signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'actor', $this->location()), Location::fromInputArray(['enterprise' => 'Моё']), $this->location());
    }

    public function test_changed_result_cannot_reuse_review_confirmation(): void
    {
        $signer = new HmacLocationSnapshotSigner('test-secret');
        $review = $this->review();
        $current = $this->location();
        $shown = $this->location(['enterprise' => 'Показанное']);
        $changed = $this->location(['enterprise' => 'Подменённое']);
        $this->expectException(AppException::class);
        $review->assertReviewed($current, $signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.'actor', $current), $changed, $review->signResult($shown));
    }
}
