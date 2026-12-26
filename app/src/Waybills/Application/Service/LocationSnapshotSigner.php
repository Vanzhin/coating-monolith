<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Waybills\Domain\Aggregate\Route\Location;

/**
 * Техническая подпись снимков точек для операций выбора и редактирования.
 * Не доменное поле и не авторизация.
 */
interface LocationSnapshotSigner
{
    public const string SELECTION_CONTEXT = 'waybill-location-v1|';

    public function sign(string $context, Location ...$locations): string;

    /**
     * @return array<string, string>|null карта id → хеш снимка, либо null при подделке/повреждении
     */
    public function verify(string $context, string $receipt): ?array;
}
