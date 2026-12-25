<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Location;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Profiler\Profiler;

final readonly class AddressSuggestionPrivacyListener
{
    private const PATH = '/cabinet/waybill/locations/address/suggest';

    public function __construct(private ?Profiler $profiler = null)
    {
    }

    #[AsEventListener(event: 'kernel.request', priority: 256)]
    public function onRequest(RequestEvent $event): void
    {
        if (self::PATH === $event->getRequest()->getPathInfo()) {
            $this->profiler?->disable();
        }
    }

    #[AsEventListener(event: 'kernel.response', priority: -256)]
    public function onResponse(ResponseEvent $event): void
    {
        if (self::PATH === $event->getRequest()->getPathInfo()) {
            $event->getResponse()->headers->set('Cache-Control', 'no-store');
        }
    }
}
