<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\UseCase\Query\GetWaybillForEdit\GetWaybillForEditQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DownloadAction extends AbstractController
{
    public function __construct(
        private readonly QueryBusInterface $queries,
        private readonly WaybillXlsxRenderer $renderer,
        private readonly string $waybillTemplatePath,
    ) {
    }

    #[Route('/cabinet/waybill/sheets/{id}/download', name: 'app_cabinet_waybill_sheet_download', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $result = $this->queries->execute(new GetWaybillForEditQuery($id));
        if (!$result->isSuccess()) {
            $error = $result->getError();
            if (Response::HTTP_FORBIDDEN === $error->code) {
                throw new ForbiddenException($error->message);
            }
            throw new AppException($error->message, $error->code ?? Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            return $this->renderer->render($result->getBody(), $this->waybillTemplatePath);
        } catch (AppException $exception) {
            $this->addFlash('danger', 'Не удалось сформировать XLSX: '.$exception->getMessage());

            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
        }
    }
}
