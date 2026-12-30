<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Routing;

use App\Shared\Application\Routing\BuildRouteResult;
use App\Shared\Application\Routing\RouteError;
use App\Shared\Application\Routing\RouteLeg;
use App\Shared\Application\Routing\RouteOption;
use App\Shared\Application\Routing\RouteOptions;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use PHPUnit\Framework\TestCase;

final class BuildRouteResultTest extends TestCase
{
    public function test_success_returns_route_options(): void
    {
        $options = new RouteOptions([new RouteOption(1200, null, [new RouteLeg(1200, null)])]);
        $result = new BuildRouteResult($options);

        self::assertInstanceOf(ServiceResultInterface::class, $result);
        self::assertTrue($result->isSuccess());
        self::assertSame($options, $result->getBody());
        self::assertNull($result->getError());
        self::assertNull($result->getReason());
    }

    public function test_errors_return_their_typed_reason_independently_of_service_code(): void
    {
        foreach (RouteError::cases() as $reason) {
            $error = new ServiceError('Ошибка маршрутизации', 503);
            $result = new BuildRouteResult($error, $reason);

            self::assertFalse($result->isSuccess());
            self::assertNull($result->getBody());
            self::assertSame($error, $result->getError());
            self::assertSame($reason, $result->getReason());
        }
    }

    public function test_reason_is_optional(): void
    {
        $error = new ServiceError('Ошибка маршрутизации');
        $result = new BuildRouteResult($error);

        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertSame($error, $result->getError());
        self::assertNull($result->getReason());
    }
}
