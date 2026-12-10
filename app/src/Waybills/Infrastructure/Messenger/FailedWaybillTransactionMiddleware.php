<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Messenger;

use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

final readonly class FailedWaybillTransactionMiddleware implements MiddlewareInterface
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if (!$message instanceof CreateWaybillCommand && !$message instanceof UpdateWaybillCommand) {
            return $stack->next()->handle($envelope, $stack);
        }

        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $exception) {
            $manager = $this->registry->getManager();
            if ($manager instanceof EntityManagerInterface && $manager->isOpen()) {
                $manager->clear();
            }
            throw $exception;
        }
    }
}
