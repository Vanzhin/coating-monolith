<?php

declare(strict_types=1);

use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

require_once __DIR__.'/../../../../vendor/autoload.php';

/**
 * @param array<string, mixed> $dataOverrides
 * @param array<string, mixed> $resultOverrides
 */
function renderLocationFormFixture(string $kind, bool $review = false, array $dataOverrides = [], array $resultOverrides = []): string
{
    $twig = new Environment(new ChainLoader([
        new ArrayLoader(['/cabinet/waybill/base.html.twig' => '<!doctype html><html><head><title>{% block title %}Test{% endblock %}</title></head><body>{% block content %}{% endblock %}</body></html>']),
        new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'),
    ]), ['strict_variables' => true]);
    $twig->addFunction(new TwigFunction('path', static fn (string $route, array $parameters = []): string => '/'.$route));
    $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'test-'.$id));

    $address = array_replace(['country' => 'Россия', 'cityType' => 'city', 'city' => 'Омск', 'streetType' => 'street', 'street' => 'Лесная', 'house' => '1', 'enterprise' => '', 'latitude' => '', 'longitude' => ''], $dataOverrides);
    $context = ['settlementTypes' => SettlementType::cases(), 'error' => null];
    if ('base' === $kind) {
        return $twig->render('cabinet/waybill/profile/form.html.twig', $context + [
            'tab' => 'base', 'editingBase' => true, 'profile' => ['id' => 'profile', 'routeSettings' => ['base' => null]],
            'data' => ['base' => $address], 'locationPermissions' => [],
        ]);
    }

    return $twig->render('cabinet/waybill/location/edit_page.html.twig', $context + [
        'id' => '00000000-0000-0000-0000-000000000001', 'data' => $address, 'proof' => 'proof', 'originalToken' => 'original',
        'review' => $review ? ['current' => $address, 'result' => array_replace($address, $resultOverrides), 'token' => 'review'] : null,
    ]);
}
