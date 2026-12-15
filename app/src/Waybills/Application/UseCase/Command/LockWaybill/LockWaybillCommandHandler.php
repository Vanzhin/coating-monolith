<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\LockWaybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Command\CommandHandlerInterface;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;

final readonly class LockWaybillCommandHandler implements CommandHandlerInterface
{
    public function __construct(private CommandBusInterface $commands)
    {
    }

    public function __invoke(LockWaybillCommand $command): bool
    {
        $result = $this->commands->execute(new ApproveWaybillCommand($command->waybillId, $command->expectedVersion, locationsReceipt: $command->locationsReceipt));
        \assert(is_bool($result));

        return $result;
    }
}
