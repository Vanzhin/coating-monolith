<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;

final class DestinationTest extends TestCase
{
    public function test_stores_location_distance_and_trimmed_enterprise(): void
    {
        $location = $this->location();
        $distance = 15;
        $destination = new Destination($location, $distance, '  Предприятие  ');

        self::assertSame($location->name, $destination->location->name);
        self::assertSame($distance, $destination->distance);
        self::assertSame('Предприятие', $destination->enterprise);
        self::assertSame('Предприятие', $destination->location->enterprise);
        self::assertTrue((new \ReflectionClass($destination))->isReadOnly());
    }

    public function test_uses_enterprise_from_location(): void
    {
        $location = $this->location('Предприятие');
        $destination = new Destination($location, 15);

        self::assertSame($location, $destination->location);
        self::assertSame('Предприятие', $destination->enterprise);
    }

    public function test_fractional_kilometres_are_not_accepted(): void
    {
        $this->expectException(\TypeError::class);
        new Destination($this->location(), 1.5); // @phpstan-ignore-line
    }

    public function test_distance_must_be_positive(): void
    {
        $this->expectException(AppException::class);
        new Destination($this->location(), 0);
    }

    public function test_negative_distance_is_rejected(): void
    {
        $this->expectException(AppException::class);
        new Destination($this->location(), -1);
    }

    public function test_empty_enterprise_becomes_null(): void
    {
        self::assertNull((new Destination($this->location(), 1))->enterprise);
        self::assertNull((new Destination($this->location(), 1, " \t\n"))->enterprise);
    }

    private function location(?string $enterprise = null): Location
    {
        return new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', '1', $enterprise);
    }
}
