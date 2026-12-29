<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Infrastructure\Exception\AppException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class WaybillFormRecovery
{
    public function __construct(
        private CsrfTokenManagerInterface $csrf,
        private WaybillFormMapper $mapper,
        private Environment $twig,
        private LoggerInterface $logger,
    ) {
    }

    public function checkToken(Request $request, string $id): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($id, $request->request->getString('_token')))) {
            throw new AppException('Сессия устарела, попробуйте ещё раз.', Response::HTTP_FORBIDDEN);
        }
    }

    public function unavailable(Request $request, string $tokenId, \Throwable $exception): Response
    {
        if (!$request->isMethod('POST') || $exception instanceof AccessDeniedException || $exception instanceof AuthenticationException) {
            throw $exception;
        }
        $status = match (true) {
            $exception instanceof RequestExceptionInterface => Response::HTTP_BAD_REQUEST,
            $exception instanceof AppException => $exception->getCode(),
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            default => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
        if ($status >= 500) {
            $this->logger->error('Не удалось проверить доступ к путевому листу.', ['exception' => $exception]);
        }
        try {
            $this->checkToken($request, $tokenId);
        } catch (AppException|RequestExceptionInterface) {
            $status = Response::HTTP_FORBIDDEN;
        }
        $message = match ($status) {
            Response::HTTP_FORBIDDEN => 'Недостаточно прав для этого действия или сессия устарела.',
            Response::HTTP_NOT_FOUND => 'Путевой лист или автомобиль не найден.',
            default => 'Не удалось обработать путевой лист. Попробуйте ещё раз.',
        };
        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];
        $headers['Cache-Control'] = 'no-store';

        return new Response($this->twig->render('cabinet/waybill/sheet/unavailable.html.twig', [
            'message' => $message,
            'sections' => $this->mapper->submittedValues($request->request->all()),
        ]), $status, $headers);
    }
}
