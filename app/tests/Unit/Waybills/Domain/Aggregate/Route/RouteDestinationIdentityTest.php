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
use Symfony\Component\Uid\Uuid;

final class RouteDestinationIdentityTest extends TestCase
{
    public function test_reordering_keeps_selected_identity(): void
    {
        $a = Uuid::v7();
        $b = Uuid::v7();
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('Б')->withId($b), 20), new Destination($this->location('А')->withId($a), 10));
        self::assertSame([1, 0], $settings->destinationPositionsById((string) $a, (string) $b));
    }

    public function test_unknown_and_repeated_ids_are_rejected(): void
    {
        $id = Uuid::v7();
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А')->withId($id), 10));
        foreach ([[(string) Uuid::v7()], [(string) $id, strtoupper((string) $id)]] as $ids) {
            try {
                $settings->destinationPositionsById(...$ids);
                self::fail('Неоднозначный выбор должен быть отклонён.');
            } catch (AppException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_duplicate_location_identity_is_rejected(): void
    {
        $id = Uuid::v7();
        $location = $this->location('А')->withId($id);
        $settings = new RouteSettings($this->location('База'), new Destination($location, 10), new Destination($location, 20));
        $this->expectException(AppException::class);
        $settings->destinationPositionsById((string) $id);
    }

    public function test_selected_destinations_with_unique_ids_are_accepted_after_exclusion(): void
    {
        $a = Uuid::v7();
        $b = Uuid::v7();
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А')->withId($a), 10), new Destination($this->location('Б')->withId($b), 20));

        $settings->assertSelectedDestinationsHaveUniqueIds($settings);
        $settings->assertSelectedDestinationsHaveUniqueIds($settings->exceptDestinations(0));
        $settings->assertSelectedDestinationsHaveUniqueIds($settings->onlyDestinations());
        self::assertSame([1], $settings->destinationPositionsById((string) $b));
    }

    public function test_selected_destination_without_id_is_rejected(): void
    {
        $settings = new RouteSettings($this->location('База'), new Destination($this->location('А'), 10));

        $this->expectException(AppException::class);
        $settings->assertSelectedDestinationsHaveUniqueIds($settings);
    }

    public function test_exclusion_rejects_a_remaining_destination_without_id(): void
    {
        $settings = new RouteSettings(
            $this->location('База'),
            new Destination($this->location('А')->withId(Uuid::v7()), 10),
            new Destination($this->location('Б'), 20),
        );

        $this->expectException(AppException::class);
        $settings->assertSelectedDestinationsHaveUniqueIds($settings->exceptDestinations(0));
    }

    public function test_unselected_destination_without_id_does_not_block_selection(): void
    {
        $destination = new Destination($this->location('А')->withId(Uuid::v7()), 10);
        $settings = new RouteSettings($this->location('База'), $destination, new Destination($this->location('Б'), 20));
        $selected = $settings->onlyDestinations(0);

        $settings->assertSelectedDestinationsHaveUniqueIds($selected);

        self::assertSame([$destination], $selected->destinations());
    }

    public function test_selected_duplicate_ids_are_rejected(): void
    {
        $location = $this->location('А')->withId(Uuid::v7());
        $settings = new RouteSettings($this->location('База'), new Destination($location, 10), new Destination($location, 20));

        $this->expectException(AppException::class);
        $settings->assertSelectedDestinationsHaveUniqueIds($settings);
    }

    public function test_selection_rejects_an_id_duplicated_in_the_original_settings(): void
    {
        $location = $this->location('А')->withId(Uuid::v7());
        $settings = new RouteSettings($this->location('База'), new Destination($location, 10), new Destination($location, 20));

        $this->expectException(AppException::class);
        $settings->assertSelectedDestinationsHaveUniqueIds($settings->exceptDestinations(0));
    }

    private function location(string $name): Location
    {
        return new Location('Россия', new Settlement($name, SettlementType::City), 'Ленина', '1');
    }
}
