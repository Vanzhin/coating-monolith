<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Security;

use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Infrastructure\Security\HmacLocationSnapshotSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class HmacLocationSnapshotSignerTest extends TestCase
{
    public function test_sign_is_deterministic_and_verify_returns_the_seen_map(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $first = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $second = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '2', null, null, null, Uuid::v7());

        $receipt = $signer->sign('context', $first, $second);

        self::assertSame($receipt, $signer->sign('context', $first, $second));
        self::assertSame(
            [(string) $first->id => $first->snapshotHash(), (string) $second->id => $second->snapshotHash()],
            $signer->verify('context', $receipt),
        );
    }

    public function test_verify_rejects_another_context_changed_data_and_tampered_receipt(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $receipt = $signer->sign('context', $location);

        self::assertNull($signer->verify('other-context', $receipt));
        self::assertNull($signer->verify('context', 'tampered'));
        self::assertSame([(string) $location->id => $location->snapshotHash()], $signer->verify('context', $receipt));
    }

    public function test_sign_accepts_identical_snapshots_of_the_same_location(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $copy = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, $location->id);

        self::assertSame($signer->sign('context', $location), $signer->sign('context', $location, $copy));
    }

    public function test_sign_rejects_different_snapshots_of_the_same_location(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $different = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Новая', '1', null, null, null, $location->id);

        $this->expectException(LocationSnapshotConflictException::class);
        $signer->sign('context', $location, $different);
    }

    public function test_refresh_transition_updates_only_a_matching_snapshot(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $before = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $after = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Новая', '1', null, null, null, $before->id);
        $other = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Другая', '2', null, null, null, Uuid::v7());
        $receipt = $signer->sign('context', $before, $other);

        self::assertSame($signer->sign('context', $after, $other), $signer->refreshTransition('context', $receipt, $before, $after));
        self::assertSame($receipt, $signer->refreshTransition('context', $receipt, $before, $before));
        self::assertSame($signer->sign('context', $before, $other), $receipt);
    }

    public function test_refresh_transition_rejects_unverified_or_incompatible_snapshots(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $before = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $after = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Новая', '1', null, null, null, $before->id);
        $other = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Другая', '2', null, null, null, Uuid::v7());
        $withoutId = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1');
        $receipt = $signer->sign('context', $before);

        self::assertNull($signer->refreshTransition('other-context', $receipt, $before, $after));
        self::assertNull($signer->refreshTransition('context', 'invalid', $before, $after));
        self::assertNull($signer->refreshTransition('context', $receipt, $withoutId, $after));
        self::assertNull($signer->refreshTransition('context', $receipt, $before, $withoutId));
        self::assertNull($signer->refreshTransition('context', $receipt, $before, $other));
        self::assertNull($signer->refreshTransition('context', $receipt, $other, $other));
        self::assertNull($signer->refreshTransition('context', $receipt, $after, $before));
    }

    public function test_verify_accepts_a_payload_whose_length_is_a_multiple_of_four(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());

        $receipt = $signer->sign('context', $location);

        self::assertSame([(string) $location->id => $location->snapshotHash()], $signer->verify('context', $receipt));
    }

    public function test_signing_skips_locations_without_a_catalog_identity(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');

        $location = new Location('Россия', new Settlement('Точка', SettlementType::City), 'Транспортная', '1');
        self::assertSame([], $signer->verify('context', $signer->sign('context', $location)));
    }
}
