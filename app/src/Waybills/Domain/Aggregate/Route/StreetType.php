<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

enum StreetType: string
{
    case Street = 'street';
    case Avenue = 'avenue';
    case Lane = 'lane';
    case Passage = 'passage';
    case Square = 'square';
    case Highway = 'highway';
    case Boulevard = 'boulevard';
    case Alley = 'alley';
    case Tract = 'tract';

    public static function fromLabel(string $label): ?self
    {
        $label = mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u', ' ', $label) ?? ''));
        $label = rtrim($label, '.');

        foreach (self::cases() as $type) {
            if (in_array($label, [$type->label(), rtrim($type->abbreviation(), '.')], true)) {
                return $type;
            }
        }

        return match ($label) {
            'пр-кт', 'пр-т' => self::Avenue,
            'пр-д' => self::Passage,
            'бул', 'бульв' => self::Boulevard,
            'алл' => self::Alley,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Street => 'улица',
            self::Avenue => 'проспект',
            self::Lane => 'переулок',
            self::Passage => 'проезд',
            self::Square => 'площадь',
            self::Highway => 'шоссе',
            self::Boulevard => 'бульвар',
            self::Alley => 'аллея',
            self::Tract => 'тракт',
        };
    }

    public function abbreviation(): string
    {
        return match ($this) {
            self::Street => 'ул.',
            self::Avenue => 'просп.',
            self::Lane => 'пер.',
            self::Passage => 'пр.',
            self::Square => 'пл.',
            self::Highway => 'ш.',
            self::Boulevard => 'б-р',
            self::Alley => 'ал.',
            self::Tract => 'тракт',
        };
    }
}
