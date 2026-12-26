<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\LocationEditIntent;

/** Проверяет исходный снимок и подписывает показанный результат разрешения конфликта. */
final readonly class LocationEditReview
{
    private const string RESULT_CONTEXT = 'waybill-location-review-result-v1|';

    public function __construct(private LocationSnapshotSigner $signer, private LocationAccessControl $access)
    {
    }

    public function propose(Location $original, string $originalProof, Location $input, Location $current): Location
    {
        if (null === $current->id || null === $original->id || !$current->id->equals($original->id)
            || (null !== $input->id && !$current->id->equals($input->id))
            || !$this->matches(LocationSnapshotSigner::SELECTION_CONTEXT, $originalProof, $original)) {
            throw new AppException('Не удалось подтвердить исходные данные точки. Откройте её заново.');
        }

        return (new LocationEditIntent($original, $input))->applyTo($current)->validated();
    }

    public function signResult(Location $result): string
    {
        return $this->signer->sign(self::RESULT_CONTEXT.$this->access->currentUserId(), $result);
    }

    public function assertReviewed(Location $current, string $currentProof, Location $result, string $resultProof): void
    {
        if (!$this->matches(LocationSnapshotSigner::SELECTION_CONTEXT, $currentProof, $current)) {
            throw new LocationSnapshotConflictException($current);
        }
        if (!$this->matches(self::RESULT_CONTEXT, $resultProof, $result)) {
            throw new AppException('Введённые данные изменились после просмотра. Проверьте их ещё раз.');
        }
    }

    private function matches(string $context, string $proof, Location $location): bool
    {
        if (null === $location->id) {
            return false;
        }
        $seen = $this->signer->verify($context.$this->access->currentUserId(), $proof);
        $hash = $seen[(string) $location->id] ?? null;

        return is_string($hash) && hash_equals($hash, $location->snapshotHash());
    }
}
