<?php

declare(strict_types=1);

namespace App\Tests\Functional\Waybills\Infrastructure\Controller;

use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

final class WaybillTripHtmlTest extends KernelTestCase
{
    public function test_server_html_distinguishes_linked_and_manual_coordinates(): void
    {
        self::bootKernel();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get(RequestStack::class)->push($request);
        $id = '12345678-1234-1234-1234-123456789012';
        $trip = ['id' => '', 'date' => '', 'distance' => '', 'locationId' => $id, 'linked' => '1', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'streetType' => '', 'street' => 'Лесная', 'house' => '1', 'latitude' => '55', 'longitude' => '37', 'seenAddress' => 'Россия|Москва|city||Лесная|1|'];
        $context = ['trip' => $trip, 'departure' => ['country' => '', 'city' => '', 'street' => '', 'house' => ''], 'index' => 0, 'number' => 1, 'insertable' => false, 'locked' => false, 'settlementTypes' => SettlementType::cases(), 'routeIndexByLocationId' => [], 'locationPermissions' => [$id => true], 'locationProofs' => []];
        $twig = self::getContainer()->get(Environment::class);
        $row = new Crawler($twig->render('cabinet/waybill/sheet/_trip_row.html.twig', $context));

        self::assertCount(1, $row->filter('fieldset[disabled] input[name="trips[0][latitude]"][readonly]'));
        self::assertCount(1, $row->filter('fieldset[disabled] input[name="trips[0][longitude]"][readonly]'));
        self::assertCount(1, $row->filter('noscript a[href*="'.$id.'"]'));
        self::assertCount(0, $row->filter('input[name="trips[0][editCoordinates]"]'));

        $context['trip']['street'] = 'Новая';
        $row = new Crawler($twig->render('cabinet/waybill/sheet/_trip_row.html.twig', $context));
        self::assertCount(1, $row->filter('input[name="trips[0][latitude]"]:not([readonly])'));
        self::assertSame($id, $row->filter('input[name="trips[0][locationId]"]')->attr('value'));
        self::assertSame('Новая', $row->filter('input[name="trips[0][street]"]')->attr('value'));
    }
}
