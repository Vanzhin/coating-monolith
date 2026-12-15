<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Twig;

use Brick\Math\BigInteger;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class WaybillSheetExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('waybill_mileage', $this->mileage(...)),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{distance: ?string, calculated: ?string, target: ?string, remaining: ?string, remainingSigned: ?string, remainingNegative: bool, dayTotals: array<string, string>}
     */
    private function mileage(array $input): array
    {
        $initial = $this->integer($input['initialOdometer'] ?? null);
        $end = $this->integer($input['odometerEnd'] ?? null);
        $distance = null;
        $distancesValid = true;
        /** @var array<string, BigInteger|null> $dayTotals */
        $dayTotals = [];
        foreach ($input['trips'] ?? [] as $trip) {
            $value = $this->integer(is_array($trip) ? ($trip['distance'] ?? null) : null);
            $valid = null !== $value && $value->isPositive();
            $distancesValid = $distancesValid && $valid;
            $day = is_array($trip) && is_string($trip['date'] ?? null) ? substr($trip['date'], 0, 10) : '';
            $current = array_key_exists($day, $dayTotals) ? $dayTotals[$day] : BigInteger::zero();
            $dayTotals[$day] = null !== $current && $valid ? $current->plus($value) : null;
            if ($valid) {
                $distance = (null === $distance ? BigInteger::zero() : $distance)->plus($value);
            }
        }
        if (!$distancesValid) {
            $distance = null;
        }
        $range = null !== $initial && null !== $end ? $end->minus($initial) : null;
        if (null !== $range && $range->isNegative()) {
            $range = null;
        }
        $remaining = null !== $range && $range->isPositive() && null !== $distance ? $range->minus($distance) : null;

        $formattedDays = [];
        foreach ($dayTotals as $day => $total) {
            $formattedDays[$day] = null === $total ? '—' : $this->format($total).' км';
        }
        $remainingNegative = null !== $remaining && $remaining->isNegative();
        $remainingDistance = null === $remaining ? null : $remaining->abs();
        // В строке «Одометр start → ...» показываем введённую конечную цель,
        // а при пустой или некорректной цели — расчётный одометр по поездкам.
        $calculated = $end ?? (null === $distance || null === $initial ? null : $initial->plus($distance));

        return [
            'distance' => null === $distance ? null : $this->format($distance).' км',
            'calculated' => null === $calculated ? null : $this->format($calculated).' км',
            'target' => null === $range ? null : $this->format($range).' км',
            'remaining' => null === $remainingDistance ? null : $this->format($remainingDistance).' км',
            'remainingSigned' => null === $remainingDistance ? null : ($remainingNegative ? '+' : '').$this->format($remainingDistance).' км',
            'remainingNegative' => $remainingNegative,
            'dayTotals' => $formattedDays,
        ];
    }

    private function integer(mixed $value): ?BigInteger
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = (string) $value;

        return 1 === preg_match('/^[0-9]+$/', $value) ? BigInteger::of($value) : null;
    }

    private function format(BigInteger $value): string
    {
        $digits = $value->abs()->__toString();

        return ($value->isNegative() ? '-' : '').preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', $digits);
    }
}
