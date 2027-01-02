<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;

final class RouteSettingsTest extends TestCase
{
    public function test_restores_destination_coordinates_without_base(): void
    {
        $settings = new RouteSettings(null, new Destination($this->location('Завод', latitude: 56.9, longitude: 60.7), 10));

        self::assertNull($settings->base);
        self::assertSame(56.9, $settings->restoreCoordinatesForUnchangedLocation($this->location('Завод'))->latitude);
    }

    public function test_stores_configured_destination_and_distance(): void
    {
        $destination = new Destination($this->location('А'), 14, 'Предприятие');
        $settings = new RouteSettings(
            $this->location('База'),
            $destination,
        );

        self::assertSame([$destination], $settings->destinations());
        self::assertSame(14, $settings->destinations()[0]->distance);
        self::assertSame('Предприятие', $settings->destinations()[0]->enterprise);
    }

    public function test_destination_cannot_be_base(): void
    {
        $this->expectException(AppException::class);
        new RouteSettings($this->location('База'), new Destination($this->location('База'), 1));
    }

    public function test_restores_coordinates_from_a_single_matching_route_location(): void
    {
        $settings = new RouteSettings(
            $this->location('База', latitude: 56.8, longitude: 60.6),
            new Destination($this->location('Завод', latitude: 56.9, longitude: 60.7), 10),
        );

        self::assertSame(56.8, $settings->restoreCoordinatesForUnchangedLocation($this->location('База'))->latitude);
        self::assertSame(56.9, $settings->restoreCoordinatesForUnchangedLocation($this->location('Завод'))->latitude);
        self::assertNull($settings->restoreCoordinatesForUnchangedLocation($this->location('Гостиница'))->latitude);
    }

    public function test_does_not_guess_coordinates_when_route_settings_are_ambiguous(): void
    {
        $settings = new RouteSettings(
            $this->location('База'),
            new Destination($this->location('Завод', latitude: 56.9, longitude: 60.7), 10),
            new Destination($this->location('Завод', latitude: 57.0, longitude: 61.0), 12),
        );

        self::assertNull($settings->restoreCoordinatesForUnchangedLocation($this->location('Завод'))->latitude);
    }

    public function test_distinguishes_enterprises_at_the_same_legacy_address(): void
    {
        $settings = new RouteSettings(
            $this->location('База'),
            new Destination($this->location('Завод', enterprise: 'Первое', latitude: 56.9, longitude: 60.7), 10),
            new Destination($this->location('Завод', enterprise: 'Второе', latitude: 57.0, longitude: 61.0), 12),
        );

        self::assertSame(57.0, $settings->restoreCoordinatesForUnchangedLocation($this->location('Завод', enterprise: 'Второе'))->latitude);
        self::assertNull($settings->restoreCoordinatesForUnchangedLocation($this->location('Завод', enterprise: 'Третье'))->latitude);
    }

    public function test_uses_consistent_coordinates_from_duplicate_legacy_locations(): void
    {
        $settings = new RouteSettings(
            $this->location('База'),
            new Destination($this->location('Завод', latitude: 56.9, longitude: 60.7), 10),
            new Destination($this->location('Завод', latitude: 56.9, longitude: 60.7), 12),
        );

        self::assertSame(56.9, $settings->restoreCoordinatesForUnchangedLocation($this->location('Завод'))->latitude);
    }

    public function test_only_destinations_returns_selected_subset_in_given_order(): void
    {
        $first = new Destination($this->location('А'), 10);
        $second = new Destination($this->location('Б'), 20);
        $third = new Destination($this->location('В'), 30);
        $settings = new RouteSettings($this->location('База'), $first, $second, $third);

        $limited = $settings->onlyDestinations(2, 0);

        self::assertSame([$third, $first], $limited->destinations());
        self::assertSame($settings->base, $limited->base);
    }

    public function test_only_destinations_empty_selection_returns_empty_pool(): void
    {
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А'), 10));

        self::assertSame([], $settings->onlyDestinations()->destinations());
    }

    public function test_only_destinations_does_not_mutate_original_settings(): void
    {
        $first = new Destination($this->location('А'), 10);
        $second = new Destination($this->location('Б'), 20);
        $settings = new RouteSettings($this->location('База'), $first, $second);

        $settings->onlyDestinations(1);

        self::assertSame([$first, $second], $settings->destinations());
    }

    public function test_only_destinations_rejects_unknown_index(): void
    {
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А'), 10));

        $this->expectException(AppException::class);
        $settings->onlyDestinations(1);
    }

    public function test_only_destinations_rejects_negative_index(): void
    {
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А'), 10));

        $this->expectException(AppException::class);
        $settings->onlyDestinations(-1);
    }

    public function test_only_destinations_rejects_duplicate_index(): void
    {
        $settings = new RouteSettings(
            $this->location('База'),
            new Destination($this->location('А'), 10),
            new Destination($this->location('Б'), 20),
        );

        $this->expectException(AppException::class);
        $settings->onlyDestinations(1, 1);
    }

    public function test_except_destinations_removes_listed_indexes_preserving_original_order(): void
    {
        $first = new Destination($this->location('А'), 10);
        $second = new Destination($this->location('Б'), 20);
        $third = new Destination($this->location('В'), 30);
        $settings = new RouteSettings($this->location('База'), $first, $second, $third);

        $limited = $settings->exceptDestinations(1);

        self::assertSame([$first, $third], $limited->destinations());
        self::assertSame($settings->base, $limited->base);
    }

    public function test_except_destinations_empty_selection_keeps_all(): void
    {
        $first = new Destination($this->location('А'), 10);
        $second = new Destination($this->location('Б'), 20);
        $settings = new RouteSettings($this->location('База'), $first, $second);

        self::assertSame([$first, $second], $settings->exceptDestinations()->destinations());
    }

    public function test_except_destinations_does_not_mutate_original_settings(): void
    {
        $first = new Destination($this->location('А'), 10);
        $second = new Destination($this->location('Б'), 20);
        $settings = new RouteSettings($this->location('База'), $first, $second);

        $settings->exceptDestinations(0);

        self::assertSame([$first, $second], $settings->destinations());
    }

    public function test_except_destinations_rejects_unknown_index(): void
    {
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А'), 10));

        $this->expectException(AppException::class);
        $settings->exceptDestinations(1);
    }

    public function test_except_destinations_rejects_negative_index(): void
    {
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А'), 10));

        $this->expectException(AppException::class);
        $settings->exceptDestinations(-1);
    }

    public function test_except_destinations_rejects_duplicate_index(): void
    {
        $settings = new RouteSettings(
            $this->location('База'),
            new Destination($this->location('А'), 10),
            new Destination($this->location('Б'), 20),
        );

        $this->expectException(AppException::class);
        $settings->exceptDestinations(1, 1);
    }

    private function location(string $name, ?string $enterprise = null, ?float $latitude = null, ?float $longitude = null): Location
    {
        return new Location('Россия', new Settlement($name, SettlementType::City), 'Ленина', '1', $enterprise, $latitude, $longitude);
    }
}
