<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class TripAddressTemplateTest extends TestCase
{
    public function test_server_card_addresses_include_street_type_and_preserve_old_addresses(): void
    {
        $source = file_get_contents(__DIR__.'/../../../../src/Shared/Infrastructure/Templates/cabinet/waybill/sheet/_trip_row.html.twig');
        self::assertIsString($source);
        $header = strstr($source, '{% set hasContent', true);
        self::assertIsString($header);
        $twig = new Environment(new ArrayLoader(['card' => $header.'{{ departureText }}|{{ destinationText }}']), ['strict_variables' => true]);
        $departure = ['country' => 'Россия', 'city' => 'Омск', 'streetType' => 'avenue', 'street' => 'Мира', 'house' => '1'];
        $trip = ['country' => 'Россия', 'city' => 'Омск', 'streetType' => 'street', 'street' => 'ул. Ленина', 'house' => '2'];

        self::assertSame('Россия, Омск, просп. Мира, 1|Россия, Омск, ул. Ленина, 2', $twig->render('card', compact('departure', 'trip')));
        unset($departure['streetType'], $trip['streetType']);
        self::assertSame('Россия, Омск, Мира, 1|Россия, Омск, ул. Ленина, 2', $twig->render('card', compact('departure', 'trip')));
    }
}
