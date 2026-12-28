<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Waybill;

use App\Waybills\Application\Service\WaybillValuesBuilder;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillControllerLegacyAddressTest extends TestCase
{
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
        $posted = [
            'from' => '', 'to' => '', 'odometerEnd' => '', 'fuelRemaining' => '', 'version' => '1',
            'tripsSubmitted' => '1', 'refuelingsSubmitted' => '1', 'absencesSubmitted' => '1',
            'trips' => [$row, $edited, $explicitType],
        ];
        $locationMapper = new LocationFormMapper();
        $mapper = new WaybillFormMapper($locationMapper);
        $input = [];
        $mapper->postedInput($posted, $input);

        self::assertArrayNotHasKey('streetType', $input['trips'][0]);
        self::assertSame('', $input['trips'][2]['streetType']);
        self::assertSame('1', $input['trips'][0]['linked']);
        self::assertSame((string) $locationId, $input['trips'][0]['locationId']);
        self::assertSame('Россия|Москва|city|Лесная|1|', $input['trips'][0]['seenAddress']);
        self::assertSame('invalid', $input['trips'][0]['latitude']);
        self::assertSame('original-proof', $input['trips'][0]['locationProof']);
        self::assertSame('2', $input['trips'][1]['house']);

        $locations = [];
        foreach ($input['trips'] as $trip) {
            // На повторном показе ошибка не исправляется автоматически; для проверки
            // отвязки отдельно подаём корректную пару координат.
            $trip['latitude'] = '';
            $trip['date'] = '2026-01-10';
            $trip['distance'] = '5';
            $command = $mapper->createCommand((string) Uuid::v7(), [
                'from' => '2026-01-01', 'to' => '2026-01-31', 'trips' => [$trip],
            ]);
            $locations[] = (new WaybillValuesBuilder())->build($command->input, '30')->trips[0]->destination->location;
        }
        self::assertTrue($locations[0]->isReference());
        self::assertSame((string) $locationId, (string) $locations[0]->id);
        self::assertNull($locations[1]->id);
        self::assertSame('2', $locations[1]->house);
        self::assertNull($locations[2]->id);
    }
}
