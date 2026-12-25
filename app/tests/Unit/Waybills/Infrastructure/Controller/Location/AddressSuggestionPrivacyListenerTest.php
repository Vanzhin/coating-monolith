<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Location;

use App\Waybills\Infrastructure\Controller\Location\AddressSuggestionPrivacyListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\HttpKernel\Profiler\ProfilerStorageInterface;
use Symfony\Component\Yaml\Yaml;

final class AddressSuggestionPrivacyListenerTest extends TestCase
{
    public function test_container_injects_the_optional_profiler_service(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 6).'/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);

        self::assertSame('@?profiler', $config['services'][AddressSuggestionPrivacyListener::class]['arguments']['$profiler']);
    }

    public function test_only_address_suggestions_disable_the_profiler(): void
    {
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $listener = new AddressSuggestionPrivacyListener($profiler);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onRequest(new RequestEvent($kernel, Request::create('/cabinet/waybill/locations/suggest'), HttpKernelInterface::MAIN_REQUEST));
        self::assertTrue($profiler->isEnabled());

        $listener->onRequest(new RequestEvent($kernel, Request::create('/cabinet/waybill/locations/address/suggest', 'POST'), HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse($profiler->isEnabled());
    }
}
