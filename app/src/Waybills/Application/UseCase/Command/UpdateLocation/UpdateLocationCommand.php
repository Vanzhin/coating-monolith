<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateLocation;

use App\Shared\Application\Command\Command;
use App\Waybills\Domain\Aggregate\Route\Location;
use Symfony\Component\Uid\Uuid;

/**
 * Немедленное сохранение точки справочника. Не зависит от сохранения открытого
 * путевого листа и не меняет расстояния в «Моих маршрутах».
 */
final readonly class UpdateLocationCommand extends Command
{
    public function __construct(public Uuid $id, public Location $address, public ?string $expectedSnapshotProof = null, public ?bool $coordinatesProvided = null)
    {
    }
}
