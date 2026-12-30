<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\Controller;

use App\Shared\Application\Routing\BuildRouteRequest;
use App\Shared\Application\Routing\BuildRouteResult;
use App\Shared\Application\Routing\RouteBuilderServiceInterface;
use App\Shared\Application\Routing\RouteError;
use App\Shared\Application\Routing\RouteLeg;
use App\Shared\Application\Routing\RouteOption;
use App\Shared\Application\Routing\RouteOptions;
use App\Shared\Application\Service\ServiceError;
use App\Users\Domain\Entity\User;
use App\Users\Domain\Entity\ValueObject\Email;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class BuildRouteActionTest extends WebTestCase
{
    public function test_builds_route_and_returns_the_standard_json_response(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = new User(new Email('route@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $provider = $this->createStub(UserProviderInterface::class);
        $provider->method('supportsClass')->willReturn(true);
        $provider->method('refreshUser')->willReturn($user);
        static::getContainer()->set('security.user.provider.concrete.users', $provider);
        $client->loginUser($user);

        $routes = $this->createMock(RouteBuilderServiceInterface::class);
        $routes->expects(self::once())->method('buildRoute')
            ->with(self::callback(static fn (BuildRouteRequest $request): bool => 56.8 === $request->points[0]->latitude && 65.3 === $request->points[1]->longitude && 2 === $request->alternates))
            ->willReturn(new BuildRouteResult(new RouteOptions([new RouteOption(371130, 1000, [new RouteLeg(371130, 1000)])])));
        static::getContainer()->set(RouteBuilderServiceInterface::class, $routes);

        $client->request('POST', '/cabinet/route/build', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode([
            'points' => [['latitude' => 56.8, 'longitude' => 60.6], ['latitude' => 55.4, 'longitude' => 65.3]],
            'alternates' => 2,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $data['result']);
        self::assertSame(371130, $data['data']['routes'][0]['distanceMeters']);
    }

    public function test_unavailable_service_returns_an_error(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = new User(new Email('route@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $provider = $this->createStub(UserProviderInterface::class);
        $provider->method('supportsClass')->willReturn(true);
        $provider->method('refreshUser')->willReturn($user);
        static::getContainer()->set('security.user.provider.concrete.users', $provider);
        $client->loginUser($user);

        $routes = $this->createStub(RouteBuilderServiceInterface::class);
        $routes->method('buildRoute')->willReturn(new BuildRouteResult(new ServiceError('Расчёт маршрута недоступен.'), RouteError::Unavailable));
        static::getContainer()->set(RouteBuilderServiceInterface::class, $routes);
        $client->request('POST', '/cabinet/route/build', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{"points":[{"latitude":1,"longitude":2},{"latitude":3,"longitude":4}]}');

        self::assertResponseStatusCodeSame(503);
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('error', $data['result']);
    }

    public function test_invalid_input_does_not_call_the_service(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = new User(new Email('route@example.com'));
        (new \ReflectionProperty($user, 'isActive'))->setValue($user, true);
        $provider = $this->createStub(UserProviderInterface::class);
        $provider->method('supportsClass')->willReturn(true);
        $provider->method('refreshUser')->willReturn($user);
        static::getContainer()->set('security.user.provider.concrete.users', $provider);
        $client->loginUser($user);

        $routes = $this->createMock(RouteBuilderServiceInterface::class);
        $routes->expects(self::never())->method('buildRoute');
        static::getContainer()->set(RouteBuilderServiceInterface::class, $routes);
        $client->request('POST', '/cabinet/route/build', server: ['CONTENT_TYPE' => 'application/json'], content: '{"points":[{"latitude":{},"longitude":2}]}');
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', '/cabinet/route/build', server: ['CONTENT_TYPE' => 'application/json'], content: '{');
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', '/cabinet/route/build', server: ['CONTENT_TYPE' => 'text/plain'], content: '{"points":[]}');
        self::assertResponseStatusCodeSame(415);
    }

    public function test_anonymous_user_cannot_build_a_route(): void
    {
        $client = static::createClient();
        $client->request('POST', '/cabinet/route/build', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertTrue($client->getResponse()->isRedirect() || 401 === $client->getResponse()->getStatusCode());
    }
}
