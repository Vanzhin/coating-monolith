<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Messenger;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillResult;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommand;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillResult;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillResult;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final readonly class FailedWaybillTransactionMiddleware implements MiddlewareInterface
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if (!$message instanceof CreateWaybillCommand && !$message instanceof UpdateWaybillCommand && !$message instanceof DeleteWaybillCommand) {
            return $stack->next()->handle($envelope, $stack);
        }

        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $exception) {
            $manager = $this->registry->getManager();
            if ($manager instanceof EntityManagerInterface && $manager->isOpen()) {
                $manager->clear();
            }
            if ($exception instanceof HandlerFailedException) {
                $wrapped = $exception->getWrappedExceptions();
                $cause = 1 === count($wrapped) ? reset($wrapped) : $exception;
                if ($cause instanceof AppException && !$cause instanceof HttpExceptionInterface) {
                    $error = new ServiceError($cause->getMessage(), $cause->getCode());
                    $result = match (true) {
                        $message instanceof CreateWaybillCommand => new CreateWaybillResult($error),
                        $message instanceof UpdateWaybillCommand => new UpdateWaybillResult($error),
                        default => new DeleteWaybillResult($error),
                    };

                    return $envelope->with(new HandledStamp($result, $message::class));
                }
            }
            throw $exception;
        }
    }
}
