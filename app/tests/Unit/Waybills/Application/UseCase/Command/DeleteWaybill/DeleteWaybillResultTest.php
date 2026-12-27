<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Command\DeleteWaybill;

use App\Shared\Application\Service\ServiceError;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillResult;
use PHPUnit\Framework\TestCase;

final class DeleteWaybillResultTest extends TestCase
{
    public function test_success_contains_only_operation_dto(): void
    {
        $body = new WaybillOperationDTO('sheet-id');
        $result = new DeleteWaybillResult($body);

        self::assertTrue($result->isSuccess());
        self::assertSame($body, $result->getBody());
        self::assertNull($result->getError());
    }

    public function test_failure_contains_only_error(): void
    {
        $error = new ServiceError('Нет доступа.', 403);
        $result = new DeleteWaybillResult($error);

        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertSame($error, $result->getError());
    }
}
