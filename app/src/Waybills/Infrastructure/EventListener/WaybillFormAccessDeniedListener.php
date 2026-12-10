<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\EventListener;

use App\Shared\Infrastructure\Http\RequestFormat;
use App\Waybills\Infrastructure\Controller\Waybill\WaybillFormMapper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Twig\Environment;

#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 220)]
final readonly class WaybillFormAccessDeniedListener
{
    public function __construct(private Environment $twig, private WaybillFormMapper $mapper)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof AccessDeniedException && !$exception instanceof AuthenticationException) {
            return;
        }
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST') || !RequestFormat::isHtml($request)) {
            return;
        }
        if (!in_array($request->attributes->get('_route'), ['app_cabinet_waybill_sheet_create', 'app_cabinet_waybill_sheet_edit'], true)) {
            return;
        }

        $content = $this->twig->render('cabinet/waybill/sheet/unavailable.html.twig', [
            'message' => 'Недостаточно прав для этого действия или сессия устарела.',
            'sections' => $this->mapper->submittedValues($request->request->all()),
        ]);
        $event->setResponse(new Response($content, Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']));
    }
}
