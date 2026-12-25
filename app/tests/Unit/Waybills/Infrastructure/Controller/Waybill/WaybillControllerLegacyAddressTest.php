<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Waybills\Infrastructure\Controller\Waybill\WaybillController;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Shared\Infrastructure\Exception\AppException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final class WaybillControllerLegacyAddressTest extends TestCase
{
    public function test_new_automatic_row_cannot_replace_disappeared_edited_row(): void
    {
        $controller = (new \ReflectionClass(WaybillController::class))->newInstanceWithoutConstructor();
        $id = (string) Uuid::v7();
        $after = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 1.0, longitude: 2.0, id: Uuid::fromString($id));
        $pending = [$id => ['proofs' => ['same-deterministic-proof'], 'after' => $after]];
        $guard = new \ReflectionMethod($controller, 'assertPendingChangesRetained');
        $newRow = ['locationId' => $id, 'locationProof' => null, 'latitude' => '1', 'longitude' => '2'];

        $guard->invoke($controller, [array_replace($newRow, ['locationProof' => 'same-deterministic-proof'])], $pending);
        $this->expectException(AppException::class);
        $guard->invoke($controller, [$newRow], $pending);
    }

    public function test_old_form_survives_post_and_error_rerender_but_edits_are_detached(): void
    {
        $locationId = Uuid::v7();
        $row = [
            'linked' => '1', 'locationId' => (string) $locationId, 'locationProof' => 'original-proof',
            'seenAddress' => 'Россия|Москва|city|Лесная|1|', 'country' => 'Россия',
            'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1',
            'latitude' => 'invalid', 'longitude' => '',
        ];
        $edited = $row;
        $edited['house'] = '2';
        $explicitType = $row;
        $explicitType['streetType'] = '';
        $request = new Request([], [
            'from' => '', 'to' => '', 'odometerEnd' => '', 'fuelRemaining' => '', 'version' => '1',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [$row, $edited, $explicitType],
        ]);
        $locationMapper = new LocationFormMapper();
        $class = new \ReflectionClass(WaybillController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $mapper = new WaybillFormMapper($locationMapper);
        $class->getProperty('mapper')->setValue($controller, $mapper);
        $input = $this->postedInput($controller, $request);

        self::assertArrayNotHasKey('streetType', $input['trips'][0]);
        self::assertSame('', $input['trips'][2]['streetType']);
        self::assertSame('1', $input['trips'][0]['linked']);
        self::assertSame((string) $locationId, $input['trips'][0]['locationId']);
        self::assertSame('Россия|Москва|city|Лесная|1|', $input['trips'][0]['seenAddress']);
        self::assertSame('invalid', $input['trips'][0]['latitude']);
        self::assertSame('original-proof', $input['trips'][0]['locationProof']);
        self::assertSame('2', $input['trips'][1]['house']);

        $locationMethod = new \ReflectionMethod($mapper, 'location');
        $locations = [];
        foreach ($input['trips'] as $trip) {
            // На повторном показе ошибка не исправляется автоматически; для проверки
            // отвязки отдельно подаём корректную пару координат.
            $trip['latitude'] = '';
            $locations[] = $locationMethod->invoke($mapper, $trip);
        }
        self::assertTrue($locations[0]->isReference());
        self::assertSame((string) $locationId, (string) $locations[0]->id);
        self::assertNull($locations[1]->id);
        self::assertSame('2', $locations[1]->house);
        self::assertNull($locations[2]->id);
    }

    /** @return array<string, mixed> */
    private function postedInput(WaybillController $controller, Request $request): array
    {
        $input = [];
        (new \ReflectionMethod($controller, 'postedInput'))->invokeArgs($controller, [$request, &$input]);

        return $input;
    }

}
