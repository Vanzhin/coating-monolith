<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\UseCase\Command\FillWaybillRoute\FillWaybillRouteCommandHandler;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class FillWaybillRoutePreviewTest extends TestCase
{
    public function test_overlay_preserves_an_explicit_clear_and_the_original_evidence(): void
    {
        $id = Uuid::v7();
        $original = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.0, longitude: 37.0, id: $id);
        $cleared = Location::fromArray([...$original->jsonSerialize(), 'latitude' => null, 'longitude' => null]);
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-10'), new Destination($original, 10), coordinateUpdate: $cleared, locationProof: 'proof', coordinateOriginal: $original);
        $handler = (new \ReflectionClass(FillWaybillRouteCommandHandler::class))->newInstanceWithoutConstructor();
        $result = (new \ReflectionMethod($handler, 'overlayTripCoordinates'))->invoke($handler, [$trip], [(string) $id => ['after' => $cleared]]);

        self::assertNull($result[0]->destination->location->latitude);
        self::assertNull($result[0]->destination->location->longitude);
        self::assertSame($original, $result[0]->coordinateOriginal);
        self::assertSame('proof', $result[0]->locationProof);
        self::assertSame(55.0, $original->latitude);
    }
}
