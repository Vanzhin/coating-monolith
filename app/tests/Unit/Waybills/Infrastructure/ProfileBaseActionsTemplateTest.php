<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class ProfileBaseActionsTemplateTest extends TestCase
{
    public function test_base_card_has_separate_accessible_actions(): void
    {
        $template = file_get_contents(__DIR__.'/../../../../src/Shared/Infrastructure/Templates/cabinet/waybill/profile/form.html.twig');
        self::assertNotFalse($template);
        $start = strpos($template, "{% embed 'components/address_card.html.twig'");
        $innerEnd = strpos($template, '{% endembed %}', $start);
        self::assertIsInt($innerEnd);
        $end = strpos($template, '{% endembed %}', $innerEnd + strlen('{% endembed %}'));
        self::assertIsInt($start);
        self::assertIsInt($end);
        $twig = new Environment(new ChainLoader([
            new ArrayLoader(['base' => substr($template, $start, $end - $start + strlen('{% endembed %}'))]),
            new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'),
        ]), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string => '/'.$route));
        $id = '12345678-1234-1234-1234-123456789012';
        $base = ['id' => $id, 'title' => 'База', 'address' => 'Россия, Омск, ул. Лесная, 1', 'country' => 'Россия', 'cityType' => 'city', 'city' => 'Омск', 'streetType' => 'street', 'street' => 'Лесная', 'house' => '1'];
        $card = (new Crawler($twig->render('base', ['data' => ['base' => $base], 'locationPermissions' => [$id => true]])))->filter('.wb-route-row');

        self::assertCount(1, $card);
        self::assertCount(2, $card->filter('.address-card__menu .btn-outline-secondary.address-card__action'));
        self::assertCount(1, $card->filter('button.address-card__more[data-bs-toggle="dropdown"]'));
        self::assertCount(1, $card->filter('a[aria-label="Сменить базовый адрес"][title][href] .bi-arrow-repeat'));
        self::assertCount(1, $card->filter('button[aria-label="Изменить адрес"][title][data-action="click->route-destination-modal#editLocation"] .bi-pencil'));
        self::assertCount(2, $card->filter('noscript a[href]'));
    }

    public function test_common_address_card_displays_address_and_optional_metadata(): void
    {
        $twig = new Environment(new ChainLoader([
            new ArrayLoader(['with_meta' => '{% embed "components/address_card.html.twig" with {address_title: "Склад", address_text: "Тестовый адрес"} only %}{% block address_card_meta %}<small class="test-meta">25 км</small>{% endblock %}{% endembed %}']),
            new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'),
        ]), ['strict_variables' => true]);
        $card = new Crawler($twig->render('with_meta'));

        self::assertSame('Склад', $card->filter('.address-card__title')->text());
        self::assertSame('Тестовый адрес', $card->filter('.address-card__address')->text());
        self::assertSame('25 км', $card->filter('.test-meta')->text());
        $card = new Crawler($twig->render('components/address_card.html.twig'));
        self::assertCount(0, $card->filter('.test-meta'));
    }

    public function test_route_addresses_use_common_card_and_keep_permissions_and_indexes(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string => '/'.$route));
        $location = [
            'id' => '12345678-1234-1234-1234-123456789012', 'country' => 'Россия', 'cityType' => 'city',
            'city' => 'Омск', 'streetType' => 'street', 'street' => 'Лесная', 'house' => '1',
            'address' => 'Россия, Омск, ул. Лесная, 1', 'latitude' => 55.0, 'longitude' => 73.0,
        ];
        $context = [
            'routeDestinations' => [
                ['enterprise' => 'Склад', 'location' => $location, 'distance' => 25],
                ['enterprise' => null, 'location' => $location, 'distance' => 30],
            ],
            'canEditRoutes' => true, 'locked' => false,
            'locationPermissions' => [$location['id'] => true], 'locationProofs' => [],
        ];

        $cards = (new Crawler($twig->render('cabinet/waybill/sheet/_route_destinations.html.twig', $context)))->filter('.address-card');
        self::assertCount(2, $cards);
        self::assertSame('0', $cards->eq(0)->attr('data-route-index'));
        self::assertSame('1', $cards->eq(1)->attr('data-route-index'));
        self::assertSame('Склад', $cards->eq(0)->filter('.address-card__title')->text());
        self::assertSame('Россия, Омск, ул. Лесная, 1', $cards->eq(0)->filter('.address-card__address')->text());
        self::assertSame('25 км', $cards->eq(0)->filter('.wb-route-km')->text());
        self::assertCount(1, $cards->eq(0)->filter('button[data-action="route-destination-modal#editLocation"]'));

        $context['locationPermissions'] = [];
        $cards = (new Crawler($twig->render('cabinet/waybill/sheet/_route_destinations.html.twig', $context)))->filter('.address-card');
        self::assertCount(0, $cards->eq(0)->filter('button[data-action="route-destination-modal#editLocation"]'));
        self::assertNull($cards->eq(0)->attr('role'));

        $context['locked'] = true;
        $cards = (new Crawler($twig->render('cabinet/waybill/sheet/_route_destinations.html.twig', $context)))->filter('.address-card');
        self::assertCount(0, $cards->eq(0)->filter('button'));
    }

    public function test_destinations_tab_uses_shared_address_list(): void
    {
        $template = file_get_contents(__DIR__.'/../../../../src/Shared/Infrastructure/Templates/cabinet/waybill/profile/form.html.twig');
        self::assertNotFalse($template);
        self::assertStringContainsString("{% include 'cabinet/waybill/sheet/_route_destinations.html.twig'", $template);
        self::assertStringNotContainsString('draftCardTemplate', $template);
    }
}
