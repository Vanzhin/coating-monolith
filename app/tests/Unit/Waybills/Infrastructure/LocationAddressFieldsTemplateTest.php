<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure;

use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class LocationAddressFieldsTemplateTest extends TestCase
{
    /** @param array<string, mixed> $options */
    private function renderFields(array $options): Crawler
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $html = $twig->render('cabinet/waybill/location/_address_fields.html.twig', $options + [
            'idPrefix' => 'location',
            'targetController' => 'location-fields',
            'styled' => true,
            'settlementTypes' => SettlementType::cases(),
        ]);

        return new Crawler($html);
    }

    public function test_new_location_defaults_to_city(): void
    {
        $fields = $this->renderFields(['newLocation' => true]);

        self::assertCount(1, $fields->filter('select[name="cityType"][data-default-city-type="city"] option[value="city"][selected]'));
        self::assertCount(7, $fields->filter('[data-location-fields-target]'));
    }

    public function test_existing_values_and_field_names_are_preserved(): void
    {
        $fields = $this->renderFields(['namePrefix' => 'initial', 'flatNames' => true, 'values' => ['city' => 'Курган', 'cityType' => '']]);

        self::assertCount(1, $fields->filter('input[name="initialCity"][value="Курган"]'));
        self::assertCount(1, $fields->filter('select[name="initialCityType"] option[value="city"]:not([selected])'));
        self::assertCount(0, $fields->filter('select[name="initialCityType"] option[selected]'));
        $fields = $this->renderFields(['namePrefix' => 'base', 'values' => ['cityType' => 'selo']]);
        self::assertCount(1, $fields->filter('select[name="base[cityType]"] option[value="selo"][selected]'));
    }

    public function test_coordinates_are_collapsed_without_disabling_or_losing_values(): void
    {
        $fields = $this->renderFields([
            'coordinates' => true,
            'namePrefix' => 'location',
            'values' => ['latitude' => 57.91, 'longitude' => 59.97],
        ]);

        $details = $fields->filter('details[data-location-fields-target="coordinatesDetails"]:not([open])');
        self::assertCount(1, $details);
        self::assertSame('Координаты', $details->filter('summary .wb-coordinate-title')->text());
        self::assertCount(1, $details->filter('summary .bi-chevron-down'));
        self::assertCount(1, $details->filter('input[name="location[latitude]"][value="57.91"]:not([disabled])'));
        self::assertCount(1, $details->filter('input[name="location[longitude]"][value="59.97"]:not([disabled])'));

        $readonly = $this->renderFields(['coordinates' => true, 'coordinatesReadonly' => true]);
        self::assertCount(2, $readonly->filter('details input[readonly]'));
    }

    public function test_all_location_forms_render_the_shared_fields(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $context = ['settlementTypes' => SettlementType::cases(), 'location' => ['country' => 'Россия'], 'name' => 'base', 'key' => 'base', 'editToken' => 'token'];

        foreach (['_fields', '_create_modal', '_edit_modal', '_route_destination_modal'] as $template) {
            $html = $twig->render('cabinet/waybill/location/'.$template.'.html.twig', $context);
            $fields = new Crawler($html);
            self::assertCount(1, $fields->filter('select[data-default-city-type="city"]'), $template);
            self::assertCount(1, $fields->filter('input[data-'.$this->targetFor($template).'-target="city"]'), $template);
        }
        $fields = new Crawler($twig->render('cabinet/waybill/location/_fields.html.twig', $context));
        self::assertCount(1, $fields->filter('select[name="base[cityType]"] option[value="city"][selected]'));
        $context['location']['cityType'] = '';
        $fields = new Crawler($twig->render('cabinet/waybill/location/_fields.html.twig', $context));
        self::assertCount(0, $fields->filter('select[name="base[cityType]"] option[selected]'));
        $context['newLocation'] = true;
        $fields = new Crawler($twig->render('cabinet/waybill/location/_fields.html.twig', $context));
        self::assertCount(1, $fields->filter('select[name="base[cityType]"] option[value="city"][selected]'));
    }

    public function test_all_search_contexts_use_the_same_location_picker(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $context = ['settlementTypes' => SettlementType::cases(), 'location' => [], 'name' => 'base', 'key' => 'base'];
        foreach (['_fields', '_create_modal', '_route_destination_modal'] as $template) {
            $fields = new Crawler($twig->render('cabinet/waybill/location/'.$template.'.html.twig', $context));
            self::assertCount(1, $fields->filter('input[data-controller="typeahead"][data-typeahead-create-url-value][data-typeahead-display-field-value="searchAddress"][data-typeahead-vertical-results-value="true"][data-typeahead-aux-fields-value]'), $template);
        }
        $fields = new Crawler($twig->render('cabinet/waybill/location/_fields.html.twig', $context + ['card' => true]));
        self::assertCount(1, $fields->filter('input[data-controller="typeahead"][data-typeahead-create-modal-value="location-create-modal"]'));
        self::assertCount(1, $fields->filter('input[name="base[id]"][data-location-fields-target="locationId"]'));
    }

    public function test_trip_search_uses_server_address_without_constructing_one_from_fields(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $context = [
            'settlementTypes' => SettlementType::cases(), 'name' => 'trips[0]', 'key' => 'trip-0', 'card' => true,
            'location' => ['country' => 'Россия', 'city' => 'Омск', 'street' => 'Мира', 'house' => '1'],
        ];

        $fields = new Crawler($twig->render('cabinet/waybill/location/_fields.html.twig', $context));
        self::assertSame('', $fields->filter('[data-location-fields-target="searchInput"]')->attr('value') ?? '');
        self::assertSame('address', $fields->filter('[data-location-fields-target="searchInput"]')->attr('data-typeahead-main-field-value'));
        self::assertSame('Мира', $fields->filter('[data-location-fields-target="street"]')->attr('value'));

        $context['location']['address'] = 'Россия, г. Омск, просп. Мира, д. 1';
        $fields = new Crawler($twig->render('cabinet/waybill/location/_fields.html.twig', $context));
        self::assertSame($context['location']['address'], $fields->filter('[data-location-fields-target="searchInput"]')->attr('value'));
    }

    public function test_route_modal_binds_search_address_and_proof_to_one_component(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $html = $twig->render('cabinet/waybill/location/_route_destination_modal.html.twig', ['settlementTypes' => SettlementType::cases()]);
        $form = (new Crawler($html))->filter('form[data-controller~="location-fields"]');

        self::assertCount(1, $form);
        self::assertStringContainsString('typeahead:selected->location-fields#select', (string) $form->attr('data-action'));
        self::assertStringContainsString('input->location-fields#refresh', (string) $form->attr('data-action'));
        foreach (['searchInput', 'locationId', 'locationProof', 'selectedIndicator', 'city', 'streetType', 'latitude', 'longitude'] as $target) {
            self::assertCount(1, $form->filter('[data-location-fields-target="'.$target.'"]'), $target);
        }
        self::assertCount(1, $form->filter('[data-controller~="location-fields"]'));
        self::assertCount(1, $form->filter('[data-route-destination-distance-target="distance"]'));
        self::assertCount(1, $form->filter('[data-route-destination-distance-target="suggestion"][hidden]'));
        self::assertLessThan(strpos($html, 'data-location-fields-target="coordinatesDetails"'), strpos($html, 'name="distance"'));
        self::assertCount(1, $form->filter('details[data-location-fields-target="coordinatesDetails"]'));
    }

    public function test_location_save_buttons_contain_pending_indicator(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../../../../src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/'.$route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id));
        $context = ['settlementTypes' => SettlementType::cases(), 'editToken' => 'token'];

        foreach (['_edit_modal' => 'submit', '_create_modal' => 'submitButton'] as $template => $target) {
            $controller = '_edit_modal' === $template ? 'location-edit' : 'location-create-modal';
            $html = $twig->render('cabinet/waybill/location/'.$template.'.html.twig', $context);
            $button = (new Crawler($html))->filter('button[data-'.$controller.'-target="'.$target.'"]');
            self::assertCount(1, $button->filter('.pending-button__label'), $template);
            self::assertCount(1, $button->filter('.pending-button__status[role="status"] .spinner-border'), $template);
        }
    }

    /** @param '_fields'|'_create_modal'|'_edit_modal'|'_route_destination_modal' $template */
    private function targetFor(string $template): string
    {
        return match ($template) {
            '_fields' => 'location-fields',
            '_create_modal' => 'location-create-modal',
            '_edit_modal' => 'location-edit',
            '_route_destination_modal' => 'route-destination-modal',
        };
    }
}
