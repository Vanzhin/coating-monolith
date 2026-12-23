<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Security;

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

    public function test_refresh_replaces_only_the_saved_location(): void
    {
        $signer = new HmacLocationSnapshotSigner('secret');
        $edited = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '1', null, null, null, Uuid::v7());
        $other = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Тверская', '2', null, null, null, Uuid::v7());
        $receipt = $signer->sign('context', $edited, $other);

        $updated = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Новая', '9', null, null, null, $edited->id);
        $refreshed = $signer->refresh('context', $receipt, $updated);

        self::assertNotNull($refreshed);
        self::assertSame(
            [(string) $edited->id => $updated->snapshotHash(), (string) $other->id => $other->snapshotHash()],
            $signer->verify('context', $refreshed),
        );
        self::assertSame([(string) $edited->id => $edited->snapshotHash(), (string) $other->id => $other->snapshotHash()], $signer->verify('context', $receipt));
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
