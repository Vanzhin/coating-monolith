<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Waybills\Domain\Aggregate\Route\Location;

/**
 * Техническая подпись увиденных пользователем точек: при утверждении листа
 * подтверждает, что справочные записи, показанные на форме, не изменились
 * между открытием страницы и сохранением. Не доменное поле и не авторизация.
 */
interface LocationSnapshotSigner
{
    public const string SELECTION_CONTEXT = 'waybill-location-v1|';

    public function sign(string $context, Location ...$locations): string;

    /**
     * Заменяет ранее подписанный снимок только по подтверждённому сервером переходу.
     * Снимки должны быть получены вызывающим кодом при сохранении под блокировкой.
     * При недействительном receipt или несовпадении снимка возвращает null.
     */
    public function refreshTransition(string $context, string $receipt, Location $before, Location $after): ?string;

    /**
     * @return array<string, string>|null карта id → хеш снимка, либо null при подделке/повреждении
     */
    public function verify(string $context, string $receipt): ?array;
}
