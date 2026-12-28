<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Domain\Templating\TemplateFile;
use App\Shared\Domain\Templating\TextValue;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Service\TemplateRendering;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillRenderData\GetWaybillRenderDataQuery;
use App\Waybills\Domain\Repository\WaybillFilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/cabinet/waybill/sheets')]
final class WaybillController extends AbstractController
{
    private const int PER_PAGE = 10;

    public function __construct(private readonly QueryBusInterface $queries, private readonly CommandBusInterface $commands, private readonly WaybillFormMapper $mapper, private readonly TemplateRendering $rendering, private readonly string $waybillTemplatePath, private readonly WaybillFormRecovery $recovery)
    {
    }

    #[Route('', name: 'app_cabinet_waybill_sheet_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $vehicleId = $request->query->getString('vehicleId');
        $status = $request->query->getString('status');
        if (!in_array($status, ['draft', 'done'], true)) {
            $status = '';
        }
        $from = $request->query->getString('from');
        $to = $request->query->getString('to');
        $page = max(1, $request->query->getInt('page', 1));
        $filter = new WaybillFilter(
            vehicleId: '' === $vehicleId ? null : $vehicleId,
            pager: Pager::fromPage($page, self::PER_PAGE),
            locked: match ($status) {
                'draft' => false, 'done' => true, default => null,
            },
            from: '' === $from ? null : $from,
            to: '' === $to ? null : $to,
        );
        $result = $this->queries->execute(new GetPagedWaybillsQuery($filter));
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
            'items' => $result->items, 'total' => $result->total, 'vehicleId' => $vehicleId,
            'status' => $status, 'from' => $from, 'to' => $to, 'selectedVehicle' => $selectedVehicle,
            'page' => $page, 'perPage' => self::PER_PAGE,
        ]);
    }

    #[Route('/{id}/approve', name: 'app_cabinet_waybill_sheet_approve', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function approve(Request $request, string $id): Response
    {
        try {
            $this->recovery->checkToken($request, 'waybill_approve_'.$id);
            $result = $this->commands->execute(new ApproveWaybillCommand($id, $this->mapper->version($request->request->getString('version'))));
            if (!$result->isSuccess()) {
                $this->addFlash('danger', $result->getError()->message);
            } elseif ($result->getBody()->approved) {
                $this->addFlash('success', 'Путевой лист утверждён. Изменение и удаление больше недоступны.');
            } else {
                $this->addFlash('warning', 'Путевой лист не утверждён.');
            }
        } catch (AppException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
    }

    #[Route('/{id}/download', name: 'app_cabinet_waybill_sheet_download', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function download(string $id): Response
    {
        $data = $this->queries->execute(new GetWaybillRenderDataQuery($id));
        $number = $data->get('number');
        $number = $number instanceof TextValue ? $number->value : '';
        try {
            $document = $this->rendering->render(new TemplateFile($this->waybillTemplatePath), $data);
        } catch (AppException $exception) {
            $this->addFlash('danger', 'Не удалось сформировать XLSX: '.$exception->getMessage());

            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
        }
        $response = new Response($document->content, headers: ['Content-Type' => $document->mimeType()]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'путевой-лист-'.$number.'.'.$document->extension(),
            'waybill-'.$number.'.'.$document->extension(),
        ));

        return $response;
    }
}
