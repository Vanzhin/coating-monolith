<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class ListAction extends AbstractController
{
    private const int PER_PAGE = 10;

    public function __construct(private readonly QueryBusInterface $queries)
    {
    }

    #[Route('/cabinet/waybill/sheets', name: 'app_cabinet_waybill_sheet_list', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $vehicleId = $request->query->getString('vehicleId');
        $status = $request->query->getString('status');
        if (!in_array($status, ['draft', 'done'], true)) {
            $status = '';
        }
        $from = $request->query->getString('from');
        $to = $request->query->getString('to');
        $page = max(1, $request->query->getInt('page', 1));
        $data = $this->queries->execute(new GetPagedWaybillsQuery(
            vehicleId: '' === $vehicleId ? null : $vehicleId,
            page: $page,
            limit: self::PER_PAGE,
            locked: match ($status) {
                'draft' => false, 'done' => true, default => null,
            },
            from: '' === $from ? null : $from,
            to: '' === $to ? null : $to,
        ));
        $selectedVehicle = null;
        if (Uuid::isValid($vehicleId)) {
            try {
                $vehicle = $this->queries->execute(new GetVehicleQuery($vehicleId));
                $selectedVehicle = ['id' => $vehicle->id, 'title' => $vehicle->model.' — '.strtoupper($vehicle->registrationNumber)];
            } catch (AppException $exception) {
                if (Response::HTTP_NOT_FOUND !== $exception->getCode()) {
                    throw $exception;
                }
            }
        }

        return $this->render('cabinet/waybill/sheet/list.html.twig', [
            'items' => $data->items, 'total' => $data->total, 'vehicleId' => $vehicleId,
            'status' => $status, 'from' => $from, 'to' => $to, 'selectedVehicle' => $selectedVehicle,
            'page' => $page, 'perPage' => self::PER_PAGE,
        ]);
    }
}
