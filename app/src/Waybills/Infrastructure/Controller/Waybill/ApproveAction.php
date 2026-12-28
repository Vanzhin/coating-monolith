<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApproveAction extends AbstractController
{
    public function __construct(
        private readonly CommandBusInterface $commands,
        private readonly WaybillFormMapper $mapper,
        private readonly WaybillFormRecovery $recovery,
    ) {
    }

    #[Route('/cabinet/waybill/sheets/{id}/approve', name: 'app_cabinet_waybill_sheet_approve', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function __invoke(Request $request, string $id): Response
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
}
