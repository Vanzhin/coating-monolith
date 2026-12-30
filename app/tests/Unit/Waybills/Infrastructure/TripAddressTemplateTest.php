<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure;

use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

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

    public function test_incomplete_manual_address_after_error_is_not_disabled_as_a_reference(): void
    {
        $source = file_get_contents(__DIR__.'/../../../../src/Shared/Infrastructure/Templates/cabinet/waybill/sheet/_trip_row.html.twig');
        self::assertIsString($source);
        $header = strstr($source, '<div class="wb-trip-wrap', true);
        self::assertIsString($header);
        $twig = new Environment(new ArrayLoader(['row' => $header.'{{ manualAddress ? "manual" : "reference" }}|{{ locationId }}|{{ trip.street|default("") }}']), ['strict_variables' => true]);
        $departure = ['country' => '', 'city' => '', 'street' => '', 'house' => ''];
        $trip = ['date' => '', 'distance' => '', 'locationId' => 'point', 'linked' => '1', 'seenAddress' => 'Россия|Москва|city||Лесная|1|', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'streetType' => '', 'street' => 'Новая', 'house' => ''];

        self::assertSame('manual|point|Новая', trim($twig->render('row', compact('departure', 'trip'))));
        $trip['street'] = 'Лесная';
        $trip['house'] = '1';
        self::assertSame('reference|point|Лесная', trim($twig->render('row', compact('departure', 'trip'))));
    }

    public function test_rendered_row_prevents_editing_linked_coordinates_without_javascript(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $id = '12345678-1234-1234-1234-123456789012';
        $trip = ['id' => '', 'date' => '', 'distance' => '', 'locationId' => $id, 'linked' => '1', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'streetType' => '', 'street' => 'Лесная', 'house' => '1', 'latitude' => '55', 'longitude' => '37', 'seenAddress' => 'Россия|Москва|city||Лесная|1|'];
        $context = ['trip' => $trip, 'departure' => ['country' => '', 'city' => '', 'street' => '', 'house' => ''], 'index' => 0, 'number' => 1, 'insertable' => false, 'locked' => false, 'settlementTypes' => SettlementType::cases(), 'routeIndexByLocationId' => [], 'locationPermissions' => [$id => true], 'locationProofs' => []];
        $row = new Crawler($twig->render('cabinet/waybill/sheet/_trip_row.html.twig', $context));
        self::assertCount(1, $row->filter('[data-location-card="departure"] > .address-card'));
        self::assertCount(1, $row->filter('[data-location-card="destination"] > .address-card'));
        self::assertSame('Откуда', $row->filter('[data-location-card="departure"] .address-card__title')->text());
        self::assertSame('Куда', $row->filter('[data-location-card="destination"] .address-card__title')->text());
        self::assertCount(1, $row->filter('[data-location-card="destination"] .address-card__more[hidden]'));
        self::assertCount(1, $row->filter('[data-location-card="destination"] .address-card__menu [data-role="location-replace"]'));
        self::assertCount(1, $row->filter('[data-location-card="destination"] .address-card__menu [data-role="location-edit"]'));
        self::assertCount(1, $row->filter('input[name="trips[0][latitude]"][readonly]'));
        self::assertCount(1, $row->filter('input[name="trips[0][longitude]"][readonly]'));
        self::assertCount(1, $row->filter('fieldset[disabled] input[name="trips[0][latitude]"]'));
        self::assertCount(1, $row->filter('noscript a[href="/app_cabinet_waybill_location_edit_page"]'));
        $context['trip']['street'] = 'Новая';
        $row = new Crawler($twig->render('cabinet/waybill/sheet/_trip_row.html.twig', $context));
        self::assertCount(1, $row->filter('input[name="trips[0][latitude]"]:not([readonly])'));
        self::assertSame($id, $row->filter('input[name="trips[0][locationId]"]')->attr('value'));
        self::assertSame('Новая', $row->filter('input[name="trips[0][street]"]')->attr('value'));

        $context['locked'] = true;
        $row = new Crawler($twig->render('cabinet/waybill/sheet/_trip_row.html.twig', $context));
        self::assertCount(2, $row->filter('.address-card'));
        self::assertCount(0, $row->filter('.address-card__more, [data-role="location-replace"], [data-role="location-edit"]'));
    }
}
