<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

require_once __DIR__.'/location_form_render_fixture.php';

final class LocationFormSubmitTemplateTest extends TestCase
{
    public function test_base_form_has_one_shared_controller_and_preserves_plain_post(): void
    {
        $page = new Crawler(\renderLocationFormFixture('base'));
        $form = $page->filter('form[data-location-fields-skip-selected-coordinates-value="true"]');
        self::assertCount(1, $form);
        self::assertSame('post', strtolower((string) $form->attr('method')));
        self::assertNotEmpty($form->attr('action'));
        self::assertStringContainsString('location-fields', (string) $form->attr('data-controller'));
        self::assertStringContainsString('submit->location-fields#submitWithCoordinates', (string) $form->attr('data-action'));
        self::assertCount(1, $form->filter('[data-controller~="location-fields"]'));
        foreach (['locationId', 'city', 'street', 'house', 'latitude', 'longitude'] as $target) {
            self::assertCount(1, $form->filter('[data-location-fields-target="'.$target.'"]'), $target);
        }
    }

    public function test_edit_page_and_conflict_confirmation_remain_distinct_post_forms(): void
    {
        $page = new Crawler(\renderLocationFormFixture('edit', true, ['latitude' => '55.1', 'longitude' => '73.2'], ['house' => '2']));
        $form = $page->filter('form#location-page-form');
        self::assertSame('post', strtolower((string) $form->attr('method')));
        self::assertStringContainsString('location-fields', (string) $form->attr('data-controller'));
        self::assertStringContainsString('submit->location-fields#submitWithCoordinates', (string) $form->attr('data-action'));
        self::assertCount(1, $form->filter('[data-controller~="location-fields"]'));
        foreach (['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'] as $field) {
            self::assertCount(1, $form->filter('[name="location['.$field.']"]'), $field);
        }
        foreach (['_token', 'locationProof', 'originalToken'] as $field) {
            self::assertCount(1, $form->filter('[name="'.$field.'"]'), $field);
        }
        $confirm = $page->filter('form#location-conflict-confirm');
        self::assertSame('post', strtolower((string) $confirm->attr('method')));
        self::assertSame('location-fields', $confirm->attr('data-controller'));
        self::assertSame('submit->location-fields#confirmReview', $confirm->attr('data-action'));
        $result = json_decode((string) $confirm->attr('data-location-fields-review-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2', $result['house']);
        self::assertSame('55.1', (string) $result['latitude']);
        self::assertCount(1, $confirm->filter('[data-location-fields-target="reviewWarning"]'));
        self::assertCount(1, $confirm->filter('[data-location-fields-target="reviewSubmit"][type="submit"]'));
        self::assertCount(1, $confirm->filter('input[name="location[house]"][value="1"]'));
    }
}
