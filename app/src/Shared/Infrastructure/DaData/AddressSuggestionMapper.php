<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\AddressSuggestion;
use App\Shared\Application\DaData\AddressSuggestionCollection;
use App\Shared\Application\Service\ServiceError;

final readonly class AddressSuggestionMapper
{
    public function __construct(private AddressDataMapper $addressMapper)
    {
    }

    public function map(#[\SensitiveParameter] \stdClass $response, int $count): AddressSuggestionCollection|ServiceError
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
                $data = $this->optionalObject($suggestion->data ?? null) ?? throw new \UnexpectedValueException();
                $items[] = new AddressSuggestion(
                    value: $this->text($suggestion->value ?? null) ?? throw new \UnexpectedValueException(),
                    unrestrictedValue: $this->text($suggestion->unrestricted_value ?? null) ?? throw new \UnexpectedValueException(),
                    data: $this->addressMapper->map($data),
                );
            }
        } catch (\UnexpectedValueException) {
            return new ServiceError('Некорректный формат ответа DaData.');
        }

        return new AddressSuggestionCollection(...$items);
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
        if (null === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new \UnexpectedValueException();
        }

        return '' === mb_trim($value) ? null : $value;
    }
}
