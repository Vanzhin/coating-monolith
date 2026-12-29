<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\SuggestLocationParties;

use App\Shared\Application\DaData\PartySuggestion;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\AddressSuggestionMapper;

final readonly class PartySuggestionMapper
{
    public function __construct(private AddressSuggestionMapper $addresses)
    {
    }

    /** @return array<string, string|float|null>|null */
    public function map(PartySuggestion $suggestion): ?array
    {
        $name = $suggestion->value;
        $label = $suggestion->address?->value;
        if (null === $name || null === $label || !$this->hasText($name) || !$this->hasText($label)) {
            return null;
        }

        return $this->addresses->mapAddress($label, $suggestion->address?->data) + ['enterprise' => $name];
    }

    private function hasText(string $value): bool
    {
        return 1 === preg_match('/[^\s\p{Z}]/u', $value);
    }
}
