<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\DeleteWaybill;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class DeleteWaybillCommandHandler implements CommandHandlerInterface
{
    public function __construct(private WaybillRepositoryInterface $waybills, private VehicleRepositoryInterface $vehicles, private WaybillAccessControl $access)
    {
    }

    public function __invoke(DeleteWaybillCommand $command): DeleteWaybillResult
    {
        $waybill = $this->waybills->findOneById($command->waybillId)
            ?? throw new AppException('Путевой лист не найден.', Response::HTTP_NOT_FOUND);
        if (null === $this->vehicles->findOneById($waybill->vehicleId(), forUpdate: true)) {
            throw new AppException('Автомобиль путевого листа не найден.', Response::HTTP_NOT_FOUND);
        }
        $this->access->assertCanDelete($waybill);
        if ($this->waybills->versionOf($waybill) !== $command->expectedVersion) {
            throw new AppException('Путевой лист изменился. Обновите данные и повторите операцию.');
        }
        $this->waybills->remove($waybill);

        return new DeleteWaybillResult(new WaybillOperationDTO($command->waybillId));
    }
}
