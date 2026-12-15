<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Location;

/**
 * Подписанный снимок точки не подтверждает то, что пользователь видел на экране,
 * либо справочник изменился после открытия формы. Несёт актуальную версию, если она
 * была прочитана под блокировкой, чтобы интерфейс мог показать её пользователю.
 */
final class LocationSnapshotConflictException extends AppException
{
    public function __construct(private readonly ?Location $currentLocation = null, ?string $message = null)
    {
        parent::__construct($message ?? (null === $currentLocation
            ? 'Точка изменилась. Откройте её заново и проверьте данные.'
            : 'Точка изменилась. Актуальная версия: '.$currentLocation->title().'. Откройте её заново и проверьте данные.'));
    }

    public function currentLocation(): ?Location
    {
        return $this->currentLocation;
    }
}
