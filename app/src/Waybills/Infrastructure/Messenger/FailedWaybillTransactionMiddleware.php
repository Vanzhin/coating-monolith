<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Messenger;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Infrastructure\Repository\PendingLocationChangesException;
use App\Waybills\Infrastructure\Repository\WaybillRepository;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

final readonly class FailedWaybillTransactionMiddleware implements MiddlewareInterface
{
    public function __construct(private ManagerRegistry $registry, private WaybillRepository $waybills)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if (!$message instanceof CreateWaybillCommand && !$message instanceof UpdateWaybillCommand && !$message instanceof DeleteWaybillCommand && !$message instanceof ApproveWaybillCommand) {
            return $stack->next()->handle($envelope, $stack);
        }

        try {
            if (!$message instanceof DeleteWaybillCommand) {
                $this->waybills->assertNoPendingLocationChanges();
            }

            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $exception) {
            $wrapped = $exception instanceof HandlerFailedException ? $exception->getWrappedExceptions() : [];
            $cause = 1 === count($wrapped) ? reset($wrapped) : $exception;
            $manager = $this->registry->getManager();
            if (!$cause instanceof PendingLocationChangesException) {
                $this->waybills->clearTracking();
                if ($manager instanceof EntityManagerInterface && $manager->isOpen()) {
                    $manager->clear();
                }
            }
            if ($cause instanceof DeadlockException) {
                throw new AppException('Не удалось сохранить путевой лист из-за одновременного изменения. Попробуйте ещё раз.', previous: $cause);
            }

            throw $exception;
        }
    }
}
