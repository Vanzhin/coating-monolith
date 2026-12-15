<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Twig;

use App\Shared\Application\Query\QueryBusInterface;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQuery;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQueryResult;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Карточка водителя для шапки модуля путевых листов: в модуле «пользователь» —
 * это водитель из карточки, а не аккаунт приложения.
 */
final class DriverProfileExtension extends AbstractExtension
{
    public function __construct(private readonly QueryBusInterface $queries)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('waybill_driver', $this->driver(...)),
        ];
    }

    private function driver(): ?GetOwnDriverProfileQueryResult
    {
        try {
            return $this->queries->execute(new GetOwnDriverProfileQuery());
        } catch (\Throwable) {
            // Шапка модуля не должна ломать страницу, если карточку получить нельзя
            // (например, на странице восстановления после потери доступа).
            return null;
        }
    }
}
