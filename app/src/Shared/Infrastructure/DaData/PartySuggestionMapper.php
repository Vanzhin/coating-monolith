<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\PartyAddress;
use App\Shared\Application\DaData\PartySuggestion;
use App\Shared\Application\DaData\PartySuggestionCollection;
use App\Shared\Application\Service\ServiceError;

final readonly class PartySuggestionMapper
{
    public function __construct(private AddressDataMapper $addressMapper)
    {
    }

    public function map(#[\SensitiveParameter] \stdClass $response, int $count): PartySuggestionCollection|ServiceError
    {
        try {
            $suggestions = $response->suggestions ?? null;
            if (!\is_array($suggestions) || !array_is_list($suggestions) || \count($suggestions) > $count) {
                throw new \UnexpectedValueException();
            }

            $items = [];
            foreach ($suggestions as $suggestion) {
                if (!$suggestion instanceof \stdClass) {
                    throw new \UnexpectedValueException();
                }
                $data = $this->optionalObject($suggestion->data ?? null);
                $address = $this->optionalObject($data->address ?? null);
                $addressData = $this->optionalObject($address->data ?? null);
                $items[] = new PartySuggestion(
                    value: $this->text($suggestion->value ?? null),
                    unrestrictedValue: $this->text($suggestion->unrestricted_value ?? null),
                    address: null === $address ? null : new PartyAddress(
                        value: $this->text($address->value ?? null),
                        unrestrictedValue: $this->text($address->unrestricted_value ?? null),
                        data: null === $addressData ? null : $this->addressMapper->map($addressData),
                    ),
                );
            }
        } catch (\UnexpectedValueException) {
            return new ServiceError('Некорректный формат ответа DaData.');
        }

        return new PartySuggestionCollection(...$items);
    }

    private function optionalObject(#[\SensitiveParameter] mixed $value): ?\stdClass
    {
        if (null !== $value && !$value instanceof \stdClass) {
            throw new \UnexpectedValueException();
        }

        return $value;
    }

    private function text(#[\SensitiveParameter] mixed $value): ?string
    {
        if (null !== $value && !\is_string($value)) {
            throw new \UnexpectedValueException();
        }

        return $value;
    }
}
