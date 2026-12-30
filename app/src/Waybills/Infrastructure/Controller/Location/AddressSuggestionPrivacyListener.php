<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Location;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Profiler\Profiler;

final readonly class AddressSuggestionPrivacyListener
{
    private const PATHS = [
        '/cabinet/waybill/locations/address/suggest',
        '/cabinet/waybill/locations/party/suggest',
        '/cabinet/route/build',
    ];

    public function __construct(private ?Profiler $profiler = null)
    {
    }

    #[AsEventListener(event: 'kernel.request', priority: 256)]
    public function onRequest(RequestEvent $event): void
    {
        if ($this->isSuggestionRequest($event->getRequest())) {
            $this->profiler?->disable();
        }
    }

    #[AsEventListener(event: 'kernel.response', priority: -256)]
    public function onResponse(ResponseEvent $event): void
    {
        if ($this->isSuggestionRequest($event->getRequest())) {
            $event->getResponse()->headers->set('Cache-Control', 'no-store');
        }
    }

    private function isSuggestionRequest(Request $request): bool
    {
        return in_array(rawurldecode($request->getPathInfo()), self::PATHS, true);
    }
}
