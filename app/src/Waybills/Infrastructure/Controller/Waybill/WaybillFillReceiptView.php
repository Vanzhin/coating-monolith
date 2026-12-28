<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Infrastructure\Security\HmacFillReceiptSigner;

final readonly class WaybillFillReceiptView
{
    public function __construct(private HmacFillReceiptSigner $signer, private WaybillAccessControl $access)
    {
    }

    /** @param list<array{index: int, location: array<string, mixed>, distance: int, enterprise: ?string}> $destinations */
    public function forCreation(string $vehicleId, array $destinations): string
    {
        return $this->forPreview($vehicleId, null, $destinations);
    }

    /** @param list<array{index: int, location: array<string, mixed>, distance: int, enterprise: ?string}> $destinations */
    public function forPreview(string $vehicleId, ?string $waybillId, array $destinations): string
    {
        return $this->signer->mint([
            'purpose' => 'waybill-fill-receipt-v1',
            'actor' => $this->access->currentUserId(),
            'vehicle' => $vehicleId,
            'waybill' => $waybillId,
            'destinations' => $destinations,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array{index: int, location: array<string, mixed>, distance: int, enterprise: ?string}>|null
     */
    public function forForm(array $input, string $vehicleId, ?string $waybillId): ?array
    {
        $token = $input['fillReceipt'] ?? '';
        if (!is_string($token) || '' === $token) {
            return null;
        }
        $payload = $this->signer->verify($token);
        if (null === $payload
            || 'waybill-fill-receipt-v1' !== ($payload['purpose'] ?? null)
            || $this->access->currentUserId() !== ($payload['actor'] ?? null)
            || $vehicleId !== ($payload['vehicle'] ?? null)
            || $waybillId !== ($payload['waybill'] ?? null)
            || !is_array($payload['destinations'] ?? null)) {
            return null;
        }

        return $payload['destinations'];
    }
}
