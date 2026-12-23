<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Street;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StreetTest extends TestCase
{
    #[DataProvider('validNames')]
    public function test_accepts_street_names(string $name, string $expected): void
    {
        self::assertSame($expected, (new Street($name))->name);
    }

    /** @return iterable<string, array{string, string}> */
    public static function validNames(): iterable
    {
        foreach (['Ленина', '50 лет Октября', 'Линия 12 / Квартал 5', 'им. В.И. Чапаева', 'Большая Садовая', '8 Марта', '1905 года', '1-я Линия', 'Rue de l\'Église', 'улица «Мира» (восток)'] as $name) {
            yield $name => [$name, $name];
        }
        yield 'spaces' => ["  Большая\u{00A0}  Садовая\t", 'Большая Садовая'];
        yield 'minimum length' => ['Аб', 'Аб'];
        yield 'maximum length' => [str_repeat('a', 80), str_repeat('a', 80)];
        yield 'numeric' => ['12', '12'];
    }

    #[DataProvider('invalidNames')]
    public function test_rejects_invalid_street_names(string $name): void
    {
        $this->expectException(AppException::class);
        new Street($name);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [" \t\u{00A0}"];
        yield 'short' => ['А'];
        yield 'long' => [str_repeat('a', 81)];
        yield 'joined letters and numbers' => ['вцкуа34а'];
        yield 'unsupported symbols' => ['Ленина @'];
        yield 'dots only' => ['...'];
        yield 'slashes only' => ['//'];
        yield 'punctuation and combining marks' => [".\u{0301}"];
    }
}
