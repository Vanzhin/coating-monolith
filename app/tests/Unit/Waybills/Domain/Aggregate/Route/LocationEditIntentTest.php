<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\LocationEditIntent;
use PHPUnit\Framework\TestCase;

final class LocationEditIntentTest extends TestCase
{
    /** @param array<string, mixed> $changes */
    private function location(array $changes = []): Location
    {
        return Location::fromArray(array_replace([
            'country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'],
            'streetType' => 'street', 'street' => 'Лесная', 'house' => '1',
            'enterprise' => 'Склад', 'latitude' => 55.0, 'longitude' => 37.0,
        ], $changes));
    }

    public function test_unchanged_coordinates_and_street_type_follow_current_version(): void
    {
        $original = $this->location();
        $input = Location::fromInputArray(['enterprise' => 'Моё предприятие', 'latitude' => 55.0, 'longitude' => 37.0, 'streetType' => 'street']);
        $current = $this->location(['latitude' => 0.0, 'longitude' => 0.0, 'streetType' => 'avenue', 'house' => '2']);
        $result = (new LocationEditIntent($original, $input))->applyTo($current);
        self::assertSame('Моё предприятие', $result->enterprise);
        self::assertSame(0.0, $result->latitude);
        self::assertSame(0.0, $result->longitude);
        self::assertSame('avenue', $result->streetType?->value);
        self::assertSame('2', $result->house);
    }

    public function test_explicit_clear_and_changed_fields_override_current_version(): void
    {
        $original = $this->location();
        $input = Location::fromInputArray(['streetType' => null, 'latitude' => null, 'longitude' => null, 'house' => '3']);
        $current = $this->location(['streetType' => 'avenue', 'latitude' => 1.0, 'longitude' => 2.0, 'enterprise' => 'Новый склад']);
        $result = (new LocationEditIntent($original, $input))->applyTo($current);
        self::assertNull($result->streetType);
        self::assertNull($result->latitude);
        self::assertNull($result->longitude);
        self::assertSame('3', $result->house);
        self::assertSame('Новый склад', $result->enterprise);
    }
}
