<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class NewAction extends AbstractController
{
    public function __construct(private readonly QueryBusInterface $queries)
    {
    }

    #[Route('/cabinet/waybill/sheets/new', name: 'app_cabinet_waybill_sheet_new', methods: ['GET'])]
    public function __invoke(): Response
    {
        $result = $this->queries->execute(new GetPagedVehiclesQuery(limit: 1, currentDriverOnly: true));
        if (!$result->isSuccess()) {
            throw new ForbiddenException($result->getError()->message);
        }
        $vehicleId = $result->getBody()->items[0]->id ?? null;
        if (null === $vehicleId) {
            $this->addFlash('warning', 'Чтобы создать путевой лист, сначала сядьте в автомобиль.');

            return $this->redirectToRoute('app_cabinet_waybill_vehicle_list');
        }

        return $this->redirectToRoute('app_cabinet_waybill_sheet_create', ['vehicleId' => $vehicleId]);
    }
}
