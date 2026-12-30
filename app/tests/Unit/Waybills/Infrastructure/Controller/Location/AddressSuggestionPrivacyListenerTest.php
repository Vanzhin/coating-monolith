<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Location;

use App\Waybills\Infrastructure\Controller\Location\AddressSuggestionPrivacyListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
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

    #[DataProvider('paths')]
    public function test_only_suggestion_paths_disable_profiler_and_prevent_caching(string $path, bool $protected): void
    {
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $listener = new AddressSuggestionPrivacyListener($profiler);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = Request::create($path, 'POST');
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(!$protected, $profiler->isEnabled());

        $response = new Response('', 403, ['Cache-Control' => 'public, max-age=60']);
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame($protected, $response->headers->hasCacheControlDirective('no-store'));
        if (!$protected) {
            self::assertTrue($response->headers->hasCacheControlDirective('public'));
            self::assertSame('60', $response->headers->getCacheControlDirective('max-age'));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function paths(): iterable
    {
        yield 'address' => ['/cabinet/waybill/locations/address/suggest', true];
        yield 'party' => ['/cabinet/waybill/locations/party/suggest', true];
        yield 'route build' => ['/cabinet/route/build', true];
        yield 'encoded address' => ['/cabinet/waybill/locations/address/%73uggest', true];
        yield 'encoded party' => ['/cabinet/waybill/locations/party/%73uggest', true];
        yield 'encoded separator' => ['/cabinet/waybill/locations/party%2Fsuggest', true];
        yield 'party with query string' => ['/cabinet/waybill/locations/party/suggest?x=1', true];
        yield 'local suggestion' => ['/cabinet/waybill/locations/suggest', false];
        yield 'address suffix' => ['/cabinet/waybill/locations/address/suggest/extra', false];
        yield 'party suffix' => ['/cabinet/waybill/locations/party/suggest/extra', false];
        yield 'party trailing slash' => ['/cabinet/waybill/locations/party/suggest/', false];
        yield 'similar path' => ['/cabinet/waybill/locations/parties/suggest', false];
    }
}
