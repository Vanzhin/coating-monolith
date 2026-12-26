<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Profile;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

final class DestinationErrorTemplateTest extends TestCase
{
    public function test_visible_alert_contains_error_even_when_base_has_toast_template(): void
    {
        $template = file_get_contents(dirname(__DIR__, 6).'/src/Shared/Infrastructure/Templates/cabinet/waybill/profile/destination_conflict.html.twig');
        self::assertIsString($template);
        $twig = new Environment(new ArrayLoader([
            '/cabinet/waybill/base.html.twig' => '<template><div role="alert"></div></template>{% block title %}{% endblock %}{% block content %}{% endblock %}',
            'page' => $template,
            'cabinet/waybill/location/_conflict_values.html.twig' => '',
            'cabinet/waybill/location/_address_fields.html.twig' => '',
        ]));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (): string => 'token'));
        $twig->addFunction(new TwigFunction('path', static fn (): string => '/destinations'));
        $html = $twig->render('page', ['error' => 'Точка уже есть в «Моих маршрутах».', 'data' => [], 'settlementTypes' => []]);
        $alert = (new Crawler($html))->filter('#destination-error[role="alert"]');
        self::assertCount(1, $alert);
        self::assertStringContainsString('Точка уже есть', $alert->text());
        self::assertSame(0, $alert->filterXPath('ancestor::template')->count());
    }
}
