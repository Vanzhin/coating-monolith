<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Templating\TemplateFile;
use App\Shared\Domain\Templating\TextValue;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Service\TemplateRendering;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetWaybillRenderData\GetWaybillRenderDataQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/cabinet/waybill/sheets')]
final class WaybillController extends AbstractController
{
    public function __construct(private readonly QueryBusInterface $queries, private readonly CommandBusInterface $commands, private readonly WaybillFormMapper $mapper, private readonly TemplateRendering $rendering, private readonly string $waybillTemplatePath, private readonly WaybillFormRecovery $recovery)
    {
    }

    #[Route('/{id}/approve', name: 'app_cabinet_waybill_sheet_approve', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function approve(Request $request, string $id): Response
    {
        try {
            $this->recovery->checkToken($request, 'waybill_approve_'.$id);
            $result = $this->commands->execute(new ApproveWaybillCommand($id, $this->mapper->version($request->request->getString('version'))));
            if ($result->approved) {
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
