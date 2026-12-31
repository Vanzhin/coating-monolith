<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain;

use App\Tests\Support\WaybillDriverFixture;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Symfony\Component\Uid\Uuid;

final class CatalogLocationFixture
{
    public static function fromSnapshot(Location $location): CatalogLocation
    {
        return new CatalogLocation(
            $location->id ?? Uuid::v7(),
            WaybillDriverFixture::forOwner('owner'),
            $location,
            new \DateTimeImmutable('2025-01-01'),
        );
    }

    /** Имитирует загрузку ранее сохранённой точки, не прошедшей современные проверки. */
    public static function historical(Location $location): CatalogLocation
    {
        $valid = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', '1', id: $location->id);
        $catalog = self::fromSnapshot($valid);
        foreach (['country', 'street', 'streetType', 'house', 'enterprise', 'latitude', 'longitude'] as $field) {
            (new \ReflectionProperty(CatalogLocation::class, $field))->setValue($catalog, $location->{$field});
        }
        (new \ReflectionProperty(CatalogLocation::class, 'city'))->setValue($catalog, $location->city?->name ?? '');
        (new \ReflectionProperty(CatalogLocation::class, 'cityType'))->setValue($catalog, $location->city?->type);

        return $catalog;
    }
}
