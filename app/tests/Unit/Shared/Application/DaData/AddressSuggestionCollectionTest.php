<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\DaData;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\AddressSuggestion;
use App\Shared\Application\DaData\AddressSuggestionCollection;
use PHPUnit\Framework\TestCase;

final class AddressSuggestionCollectionTest extends TestCase
{
    public function test_empty_collection_has_no_first_item(): void
    {
        $collection = new AddressSuggestionCollection();

        self::assertTrue($collection->isEmpty());
        self::assertCount(0, $collection);
        self::assertNull($collection->first());
        self::assertSame([], iterator_to_array($collection));
    }

    public function test_repeated_iteration_preserves_order_and_normalizes_keys(): void
    {
        $street = new AddressSuggestion('ул Примерная', 'г Тестоград, ул Примерная', new AddressData(sourceLevel: '7'));
        $house = new AddressSuggestion(
            'ул Примерная, д 002',
            'г Тестоград, ул Примерная, д 002',
            new AddressData(house: new AddressPart('002'), sourceLevel: '8'),
        );
        $collection = new AddressSuggestionCollection(street: $street, house: $house);

        self::assertFalse($collection->isEmpty());
        self::assertCount(2, $collection);
        self::assertSame($street, $collection->first());
        self::assertSame([$street, $house], iterator_to_array($collection));

        $numbers = [];
        foreach ($collection as $suggestion) {
            $numbers[] = $suggestion->data->house?->name;
        }
        self::assertSame([null, '002'], $numbers);
    }

    public function test_rejects_an_object_of_another_type_at_runtime(): void
    {
        $constructor = new \ReflectionClass(AddressSuggestionCollection::class);

        $this->expectException(\TypeError::class);
        $constructor->newInstanceArgs([new AddressData()]);
    }
}
