<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Location;

use App\Shared\Application\DTO\ResponseDTOTransformer;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\EventListener\Response\ResponseListener;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\UseCase\Query\SuggestLocationParties\SuggestLocationPartiesQuery;
use App\Waybills\Infrastructure\Controller\Location\PartySuggestionController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class PartySuggestionControllerTest extends TestCase
{
    public function test_route_is_an_independent_post_endpoint(): void
    {
        $method = new \ReflectionMethod(PartySuggestionController::class, '__invoke');
        $route = $method->getAttributes(Route::class)[0]->newInstance();

        self::assertSame('/cabinet/waybill/locations/party/suggest', $route->path);
        self::assertSame('app_cabinet_waybill_party_suggest', $route->name);
        self::assertSame(['POST'], $route->methods);
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_requests_do_not_reach_the_query_bus(?string $token, bool $validToken, string $body, string $contentType, int $status): void
    {
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        if (null === $token) {
            $csrf->expects(self::never())->method('isTokenValid');
        } else {
            $csrf->expects(self::once())->method('isTokenValid')->with(self::callback(static fn (CsrfToken $csrfToken): bool => 'waybill_address_suggest' === $csrfToken->getId() && $token === $csrfToken->getValue()))->willReturn($validToken);
        }
        $bus = $this->createMock(QueryBusInterface::class);
        $bus->expects(self::never())->method('execute');
        $controller = $this->controller($bus, $csrf);
        $server = ['CONTENT_TYPE' => $contentType];
        if (null !== $token) {
            $server['HTTP_X_CSRF_TOKEN'] = $token;
        }
        $request = Request::create('/cabinet/waybill/locations/party/suggest', 'POST', server: $server, content: $body);
        $response = $controller($request);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(['message' => 403 === $status ? 'Сессия устарела, обновите страницу и повторите операцию.' : 'Некорректный поисковый запрос.'], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{?string, bool, string, string, int}> */
    public static function invalidRequests(): iterable
    {
        yield 'missing csrf' => [null, false, '{"query":"Тест"}', 'application/json', 403];
        yield 'invalid csrf precedes invalid body' => ['bad', false, 'broken', 'application/json', 403];
        yield 'wrong content type' => ['token', true, '{"query":"Тест"}', 'text/plain', 422];
        yield 'invalid json' => ['token', true, '{', 'application/json', 422];
        yield 'array' => ['token', true, '[]', 'application/json', 422];
        yield 'missing query' => ['token', true, '{}', 'application/json', 422];
        yield 'extra field' => ['token', true, '{"query":"Тест","owner":"x"}', 'application/json', 422];
        yield 'non-string query' => ['token', true, '{"query":123}', 'application/json', 422];
        yield 'empty query' => ['token', true, '{"query":""}', 'application/json', 422];
        yield 'unicode whitespace' => ['token', true, '{"query":" "}', 'application/json', 422];
        yield 'too long' => ['token', true, json_encode(['query' => str_repeat('я', 301)], JSON_THROW_ON_ERROR), 'application/json', 422];
        yield 'invalid utf8' => ['token', true, "{\"query\":\"\xFF\"}", 'application/json', 422];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('queryOutcomes')]
    public function test_query_results_and_safe_responses(mixed $result, int $status, array $expected): void
    {
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $bus = $this->createMock(QueryBusInterface::class);
        $bus->expects(self::once())->method('execute')->willReturnCallback(static function (SuggestLocationPartiesQuery $query) use ($result): mixed {
            self::assertSame(' ООО Тест ', $query->query);
            if ($result instanceof \Throwable) {
                throw $result;
            }

            return $result;
        });
        $controller = $this->controller($bus, $csrf);
        $request = Request::create('/cabinet/waybill/locations/party/suggest', 'POST', server: ['CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTP_X_CSRF_TOKEN' => 'token'], content: '{"query":" ООО Тест "}');
        $response = $controller($request);
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        (new ResponseListener(new ResponseDTOTransformer()))->onKernelResponse($event);

        self::assertSame($status, $event->getResponse()->getStatusCode());
        self::assertStringContainsString('no-store', $event->getResponse()->headers->get('Cache-Control'));
        self::assertSame($expected, json_decode($event->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{mixed, int, array<string, mixed>}> */
    public static function queryOutcomes(): iterable
    {
        yield 'items' => [[['label' => 'Адрес', 'enterprise' => 'Организация']], 200, ['items' => [['label' => 'Адрес', 'enterprise' => 'Организация']]]];
        yield 'empty' => [[], 200, ['items' => []]];
        yield 'unavailable' => [null, 503, ['message' => 'Подсказки временно недоступны.']];
        yield 'forbidden' => [new ForbiddenException(), 403, ['message' => 'Недостаточно прав.']];
    }

    public function test_session_remains_open_during_and_after_query(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $bus = $this->createMock(QueryBusInterface::class);
        $bus->expects(self::once())->method('execute')->willReturnCallback(static function () use ($session): array {
            self::assertTrue($session->isStarted());

            return [];
        });
        $request = Request::create('/cabinet/waybill/locations/party/suggest', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'token'], content: '{"query":"Тест"}');
        $request->setSession($session);

        ($this->controller($bus, $csrf))($request);
        self::assertTrue($session->isStarted());
    }

    private function controller(QueryBusInterface $bus, CsrfTokenManagerInterface $csrf): PartySuggestionController
    {
        $container = new Container();
        $container->set('security.csrf.token_manager', $csrf);
        $controller = new PartySuggestionController($bus);
        $controller->setContainer($container);

        return $controller;
    }
}
