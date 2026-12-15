<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Waybills\Domain\Aggregate\Route\RouteSettings;

/**
 * Техническая подпись снимка настроек маршрута водителя: подтверждает, что выбор направлений
 * на форме относится к тем же водителю, базе и упорядоченному составу точек, что и показанный.
 * Не доменное поле и не авторизация — защита от подмены индексов после сдвига/изменения списка.
 */
interface RouteSnapshotSigner
{
    public function sign(string $driverId, RouteSettings $settings): string;

    public function verify(string $driverId, RouteSettings $settings, string $signature): bool;
}
