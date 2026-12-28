<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateWaybill;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\Service\WaybillDraftSaver;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;

final readonly class UpdateWaybillCommandHandler implements CommandHandlerInterface
{
    public function __construct(private WaybillRepositoryInterface $waybills, private WaybillDraftSaver $saver)
    {
    }

    public function __invoke(UpdateWaybillCommand $command): UpdateWaybillResult
    {
        $this->waybills->transactional(function () use ($command): void {
            $this->saver->save($command);
        });

        return new UpdateWaybillResult(new WaybillOperationDTO($command->waybillId));
    }
}
