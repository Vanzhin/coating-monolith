<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;

final readonly class SuggestAddressResult implements ServiceResultInterface
{
    public function __construct(private AddressSuggestionCollection|ServiceError $result)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof AddressSuggestionCollection;
    }

    public function getBody(): ?AddressSuggestionCollection
    {
        return $this->result instanceof AddressSuggestionCollection ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
