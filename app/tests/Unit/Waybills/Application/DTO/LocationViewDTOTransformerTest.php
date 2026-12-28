<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\DTO;

use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationViewDTOTransformerTest extends TestCase
{
    public function test_location_view_contains_scalar_address_and_preserves_zero_coordinates(): void
    {
        $id = Uuid::v7();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', 'Склад', 0.0, 0.0, $id, StreetType::Street);

        $dto = (new LocationViewDTOTransformer())->fromLocation($location);

        self::assertSame((string) $id, $dto->id);
        self::assertSame('Москва', $dto->city);
        self::assertSame('city', $dto->cityType);
        self::assertSame('street', $dto->streetType);
        self::assertSame($location->toString(), $dto->address);
        self::assertSame($location->title(), $dto->title);
        self::assertSame(0.0, $dto->latitude);
        self::assertSame(0.0, $dto->longitude);
        foreach (get_object_vars($dto) as $value) {
            self::assertTrue(null === $value || is_scalar($value));
        }
    }
}
