<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommand;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DeleteAction extends AbstractController
{
    public function __construct(private readonly CommandBusInterface $commands, private readonly WaybillFormMapper $mapper)
    {
    }

    #[Route('/cabinet/waybill/sheets/{id}/delete', name: 'app_cabinet_waybill_sheet_delete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function __invoke(Request $request, string $id): Response
    {
        try {
            if (!$this->isCsrfTokenValid('waybill_delete_'.$id, $request->request->getString('_token'))) {
                throw new AppException('Сессия устарела, попробуйте ещё раз.', Response::HTTP_FORBIDDEN);
            }
            $version = $this->mapper->version($request->request->getString('version'));
            $result = $this->commands->execute(new DeleteWaybillCommand($id, $version));
            if (!$result->isSuccess()) {
                $this->addFlash('danger', $result->getError()->message);

                return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
            }
            $this->addFlash('success', 'Черновик путевого листа удалён.');

            return $this->redirectToRoute('app_cabinet_waybill_sheet_list');
        } catch (AppException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
        }
    }
}
