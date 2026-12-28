<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Command\ApproveWaybill;

use App\Shared\Application\Service\ServiceError;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillResult;
use PHPUnit\Framework\TestCase;

final class ApproveWaybillResultTest extends TestCase
{
    public function test_result_distinguishes_approval_outcome_and_error(): void
    {
        foreach ([true, false] as $approved) {
            $body = new WaybillOperationDTO('waybill-id', $approved);
            $result = new ApproveWaybillResult($body);
            self::assertTrue($result->isSuccess());
            self::assertSame($body, $result->getBody());
            self::assertSame($approved, $result->getBody()->approved);
            self::assertNull($result->getError());
        }

        $error = new ServiceError('Нет доступа.', 403);
        $result = new ApproveWaybillResult($error);
        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertSame($error, $result->getError());
    }
}
