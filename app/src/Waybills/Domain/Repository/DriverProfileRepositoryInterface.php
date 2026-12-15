<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Repository;

use App\Shared\Domain\Repository\PaginationResult;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;

interface DriverProfileRepositoryInterface
{
    public function findOneById(string $id): ?DriverProfile;

    /** @template T
     * @param callable(DriverProfile|null): T $operation
     *
     *  @return T */
    public function withLocked(string $id, callable $operation): mixed;

    /** @template T
     * @param callable(DriverProfile|null): T $operation
     *
     *  @return T */
    public function withLockedOwner(string $ownerId, callable $operation): mixed;

    public function findByFilter(ProfileFilter $filter): PaginationResult;

    public function add(DriverProfile $profile): void;
}
