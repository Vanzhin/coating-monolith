<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Command\CreateWaybill;

use App\Shared\Application\Service\ServiceError;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillResult;
use PHPUnit\Framework\TestCase;

final class CreateWaybillResultTest extends TestCase
{
    public function test_success_and_error_are_mutually_exclusive(): void
    {
        $body = new WaybillOperationDTO('waybill-id');
        $success = new CreateWaybillResult($body);
        self::assertTrue($success->isSuccess());
        self::assertSame($body, $success->getBody());
        self::assertNull($success->getError());

        $error = new ServiceError('Нет доступа.', 403);
        $failure = new CreateWaybillResult($error);
        self::assertFalse($failure->isSuccess());
        self::assertNull($failure->getBody());
        self::assertSame($error, $failure->getError());
    }
}
