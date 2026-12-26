<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Location;

use App\Shared\Application\DTO\ResponseDTOTransformer;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\EventListener\Exception\MutationErrorListener;
use App\Shared\Infrastructure\EventListener\Response\ResponseListener;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Infrastructure\Controller\Location\AddressSuggestionController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Firewall;
use Symfony\Component\Security\Http\Firewall\ContextListener;
use Symfony\Component\Security\Http\FirewallMap;

final class AddressSuggestionControllerTest extends TestCase
{
    public function test_statuses_and_response_listener(): void
    {
        foreach ([
            [false, '{"query":"Тест"}', [], 403],
            [true, '{"query":""}', [], 422],
            [true, '{"query":" "}', [], 422],
            [true, json_encode(['query' => str_repeat('я', 301)], JSON_THROW_ON_ERROR), [], 422],
            [true, '{"query":"Тест","owner":"x"}', [], 422],
            [true, '{"query":"Тест"}', [], 200],
            [true, '{"query":"Тест"}', null, 503],
            [true, '{"query":"Тест"}', new ForbiddenException(), 403],
        ] as [$valid, $body, $result, $status]) {
            $csrf = $this->createStub(CsrfTokenManagerInterface::class);
            $csrf->method('isTokenValid')->willReturn($valid);
            $container = new Container();
            $container->set('security.csrf.token_manager', $csrf);
            $bus = $this->createMock(QueryBusInterface::class);
            if ($result instanceof \Throwable) {
                $bus->method('execute')->willThrowException($result);
            } else {
                $bus->method('execute')->willReturn($result);
            }
            $controller = new AddressSuggestionController($bus);
            $controller->setContainer($container);
            $request = Request::create('/cabinet/waybill/locations/address/suggest', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'token'], content: $body);
            $response = $controller($request);
            $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
            (new ResponseListener(new ResponseDTOTransformer()))->onKernelResponse($event);
            self::assertSame($status, $event->getResponse()->getStatusCode());
            self::assertStringContainsString('no-store', $event->getResponse()->headers->get('Cache-Control'));
            $decoded = json_decode($event->getResponse()->getContent(), true);
            self::assertSame(200 === $status ? ['items' => []] : ['message'], 200 === $status ? $decoded : array_keys($decoded));
        }
    }

    #[DataProvider('queryOutcomes')]
    public function test_kernel_firewall_and_late_session_listeners(bool $throws): void
    {
        $directory = sys_get_temp_dir().'/address-session-'.bin2hex(random_bytes(8));
        $provider = new InMemoryUserProvider(['user' => ['password' => 'test', 'roles' => ['ROLE_USER']]]);
        $user = $provider->loadUserByIdentifier('user');
        $session = new Session(new MockFileSessionStorage($directory));
        $session->set('_security_main', serialize(new UsernamePasswordToken($user, 'main', $user->getRoles())));
        $id = $session->getId();
        $session->save();

        $events = new EventDispatcher();
        $stack = new RequestStack();
        $storage = new TokenStorage();
        $context = new ContextListener($storage, [$provider], 'main', dispatcher: $events);
        $map = new FirewallMap();
        $map->add(null, [$context]);
        $events->addSubscriber(new Firewall($map, $events));
        $events->addSubscriber(new SessionListener(new Container()));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/');
        $events->addListener(KernelEvents::EXCEPTION, new MutationErrorListener(new NullLogger(), $urls, false), 210);
        $events->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event): void {
            // A listener after the controller and security context can still use the real session.
            $event->getRequest()->getSession()->set('late_listener', 'ok');
        }, -10);
        $kernel = new HttpKernel($events, new ControllerResolver(), $stack, new ArgumentResolver());
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $container = new Container();
        $container->set('security.csrf.token_manager', $csrf);
        $bus = $this->createMock(QueryBusInterface::class);
        $bus->expects(self::once())->method('execute')->willReturnCallback(function () use ($session, $storage, $throws): array {
            self::assertTrue($session->isStarted(), 'The session must remain open during the external call.');
            self::assertNotNull($storage->getToken());
            if ($throws) {
                throw new \RuntimeException('simulated failure');
            }

            return [];
        });
        $controller = new AddressSuggestionController($bus);
        $controller->setContainer($container);
        $request = Request::create('/cabinet/waybill/locations/address/suggest', 'POST', cookies: [$session->getName() => $id], server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'token'], content: '{"query":"Тест"}');
        $request->setSession($session);
        $request->attributes->set('_controller', $controller);

        try {
            $response = $kernel->handle($request);
            self::assertSame($throws ? 302 : 200, $response->getStatusCode());
            self::assertFalse($session->isStarted());
            $read = new Session(new MockFileSessionStorage($directory));
            $read->setId($id);
            self::assertSame('ok', $read->get('late_listener'));
            self::assertNotNull($read->get('_security_main'));
            if ($throws) {
                self::assertCount(1, $read->getFlashBag()->get('danger'));
            }
            // Sequential logout after the first response leaves the old ID empty.
            $read->invalidate();
            $read->save();
            $afterLogout = new Session(new MockFileSessionStorage($directory));
            $afterLogout->setId($id);
            self::assertNull($afterLogout->get('_security_main'));
            $afterLogout->save();
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function queryOutcomes(): iterable
    {
        yield 'success' => [false];
        yield 'unhandled exception' => [true];
    }
}
