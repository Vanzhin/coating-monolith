<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;

final readonly class SuggestPartyResult implements ServiceResultInterface
{
    public function __construct(private PartySuggestionCollection|ServiceError $result)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof PartySuggestionCollection;
    }

    public function getBody(): ?PartySuggestionCollection
    {
        return $this->result instanceof PartySuggestionCollection ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
