<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Routing;

use App\Shared\Application\Routing\BuildRouteRequest;
use App\Shared\Application\Routing\BuildRouteResult;
use App\Shared\Application\Routing\RouteBuilderServiceInterface;
use App\Shared\Application\Routing\RouteError;
use App\Shared\Application\Routing\RouteLeg;
use App\Shared\Application\Routing\RouteOption;
use App\Shared\Application\Routing\RouteOptions;
use App\Shared\Application\Routing\RoutePoint;
use App\Shared\Application\Service\ServiceError;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ValhallaRouteBuilderService implements RouteBuilderServiceInterface
{
    private const int MAX_POINTS = 20;
    private const int MAX_ALTERNATES = 2;

    public function __construct(
        private HttpClientInterface $client,
        private bool $enabled,
        private LoggerInterface $logger,
    ) {
    }

    public function buildRoute(BuildRouteRequest $request): BuildRouteResult
    {
        if (!$this->validRequest($request)) {
            return $this->failure(RouteError::InvalidRequest, 'Некорректные параметры маршрута.');
        }
        if (!$this->enabled) {
            return $this->failure(RouteError::Unavailable, 'Расчёт маршрута отключён.');
        }

        try {
            $response = $this->client->request('POST', 'route', ['json' => [
                'locations' => array_map(static fn (RoutePoint $point): array => [
                    'lat' => $point->latitude,
                    'lon' => $point->longitude,
                    'type' => 'break',
                    'search_cutoff' => 250,
                ], $request->points),
                'costing' => 'auto',
                'units' => 'kilometers',
                'alternates' => $request->alternates,
                'directions_type' => 'none',
                'shape_format' => 'no_shape',
            ]]);
            $status = $response->getStatusCode();
            if (200 !== $status && 400 !== $status) {
                $response->cancel();

                return $this->failure(RouteError::Unavailable, 'Сервис расчёта маршрута недоступен.', $status);
            }
            $data = json_decode($response->getContent(false), true, flags: JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                throw new \UnexpectedValueException();
            }
            if (400 === $status) {
                $code = $data['error_code'] ?? null;
                if (!\is_int($code)) {
                    throw new \UnexpectedValueException();
                }
                if (\in_array($code, [170, 171, 442], true)) {
                    return $this->failure(RouteError::NotFound, 'Маршрут не найден.', 400);
                }
                if (\in_array($code, [100, 120, 125, 130, 154], true)) {
                    return $this->failure(RouteError::InvalidRequest, 'Сервис отклонил запрос маршрута.', 400);
                }

                return $this->failure(RouteError::Unavailable, 'Сервис расчёта маршрута недоступен.', 400);
            }

            return new BuildRouteResult($this->routes($data, \count($request->points), $request->alternates));
        } catch (TransportExceptionInterface) {
            return $this->failure(RouteError::Unavailable, 'Сервис расчёта маршрута недоступен.');
        } catch (\JsonException|\UnexpectedValueException) {
            return $this->failure(RouteError::InvalidResponse, 'Некорректный ответ сервиса маршрутов.');
        } catch (\Throwable $error) {
            $this->logger->error('Внутренняя ошибка сервиса маршрутов.', ['errorClass' => $error::class]);

            return $this->failure(RouteError::Unavailable, 'Сервис расчёта маршрута недоступен.');
        }
    }

    private function validRequest(BuildRouteRequest $request): bool
    {
        $count = \count($request->points);
        if (!array_is_list($request->points) || $count < 2 || $count > self::MAX_POINTS
            || $request->alternates < 0 || $request->alternates > self::MAX_ALTERNATES
            || ($count > 2 && $request->alternates > 0)) {
            return false;
        }
        foreach ($request->points as $point) {
            if (!$point instanceof RoutePoint || !is_finite($point->latitude) || !is_finite($point->longitude)
                || $point->latitude < -90 || $point->latitude > 90 || $point->longitude < -180 || $point->longitude > 180) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $data */
    private function routes(array $data, int $pointCount, int $requestedAlternates): RouteOptions
    {
        $alternates = $data['alternates'] ?? [];
        if (!\is_array($alternates) || !array_is_list($alternates) || \count($alternates) > $requestedAlternates) {
            throw new \UnexpectedValueException();
        }
        $routes = [$this->trip($data['trip'] ?? null, $pointCount)];
        foreach ($alternates as $alternate) {
            if (!\is_array($alternate)) {
                throw new \UnexpectedValueException();
            }
            $routes[] = $this->trip($alternate['trip'] ?? null, $pointCount);
        }

        return new RouteOptions($routes);
    }

    private function trip(mixed $trip, int $pointCount): RouteOption
    {
        if (!\is_array($trip) || 'kilometers' !== ($trip['units'] ?? null) || !\is_array($trip['summary'] ?? null)
            || !\is_array($trip['legs'] ?? null) || !array_is_list($trip['legs']) || \count($trip['legs']) !== $pointCount - 1) {
            throw new \UnexpectedValueException();
        }
        $legs = [];
        foreach ($trip['legs'] as $leg) {
            if (!\is_array($leg) || !\is_array($leg['summary'] ?? null)) {
                throw new \UnexpectedValueException();
            }
            $legs[] = new RouteLeg($this->metres($leg['summary']['length'] ?? null), $this->seconds($leg['summary']['time'] ?? null));
        }
        $distance = $this->metres($trip['summary']['length'] ?? null);

        return new RouteOption($distance, $this->seconds($trip['summary']['time'] ?? null), $legs);
    }

    private function metres(mixed $value): int
    {
        if ((!\is_int($value) && !\is_float($value)) || !is_finite((float) $value) || $value < 0 || $value >= PHP_INT_MAX / 1000) {
            throw new \UnexpectedValueException();
        }

        return (int) round($value * 1000, 0, PHP_ROUND_HALF_UP);
    }

    private function seconds(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }
        if ((!\is_int($value) && !\is_float($value)) || !is_finite((float) $value) || $value < 0 || $value >= PHP_INT_MAX) {
            throw new \UnexpectedValueException();
        }

        return (int) round($value, 0, PHP_ROUND_HALF_UP);
    }

    private function failure(RouteError $reason, string $message, ?int $status = null): BuildRouteResult
    {
        return new BuildRouteResult(new ServiceError($message, $status), $reason);
    }
}
