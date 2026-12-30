<?php

declare(strict_types=1);

/** @return array<string, mixed> */
function request(string $path, ?array $payload = null): array
{
    $options = [
        'method' => null === $payload ? 'GET' : 'POST',
        'protocol_version' => 1.0,
        'header' => "Connection: close\r\n",
        'timeout' => 30,
        'ignore_errors' => true,
    ];
    if (null !== $payload) {
        $options['header'] .= "Content-Type: application/json\r\n";
        $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    $started = microtime(true);
    $body = @file_get_contents('http://valhalla:8002'.$path, false, stream_context_create(['http' => $options]));
    $status = $http_response_header[0] ?? '';
    if (false === $body || !preg_match('~^HTTP/\S+ 200(?:\s|$)~', $status)) {
        throw new RuntimeException('Valhalla не ответила успешно: '.$path.' '.$status);
    }
    $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Неверный JSON-ответ Valhalla.');
    }
    printf("%s: %.2f с\n", $path, microtime(true) - $started);

    return $data;
}

/**
 * @param array<string, mixed> $trip
 * @param list<array{lat: float, lon: float}> $locations
 */
function tripDistance(array $trip, array $locations): float
{
    $distance = $trip['summary']['length'] ?? null;
    $legs = $trip['legs'] ?? null;
    $returnedLocations = $trip['locations'] ?? null;
    if ((!is_float($distance) && !is_int($distance)) || !is_finite((float) $distance) || $distance <= 0 || !is_array($legs) || count($legs) !== count($locations) - 1 || !is_array($returnedLocations) || count($returnedLocations) !== count($locations)) {
        throw new RuntimeException('Маршрут не содержит ожидаемое расстояние, участки и точки.');
    }
    foreach ($locations as $index => $location) {
        foreach (['lat', 'lon'] as $coordinate) {
            $returned = $returnedLocations[$index][$coordinate] ?? null;
            if ((!is_float($returned) && !is_int($returned)) || abs($returned - $location[$coordinate]) > 0.00001) {
                throw new RuntimeException('Порядок или координаты точек маршрута не совпадают с запросом.');
            }
        }
    }
    $sum = 0.0;
    foreach ($legs as $leg) {
        $length = $leg['summary']['length'] ?? null;
        if ((!is_float($length) && !is_int($length)) || !is_finite((float) $length) || $length <= 0) {
            throw new RuntimeException('Некорректная длина участка маршрута.');
        }
        $sum += $length;
    }
    // API округляет общую длину и длины отдельных участков.
    if (abs($sum - $distance) > 0.005 * (count($legs) + 1)) {
        throw new RuntimeException('Общая длина не совпадает с суммой участков.');
    }

    return (float) $distance;
}

/** @param list<array{lat: float, lon: float}> $locations */
function route(array $locations, int $alternates = 0): void
{
    $data = request('/route', [
        'locations' => $locations,
        'costing' => 'auto',
        'units' => 'kilometers',
        'alternates' => $alternates,
        'directions_type' => 'none',
        'shape_format' => 'no_shape',
    ]);
    if (!is_array($data['trip'] ?? null) || !is_array($data['alternates'] ?? [])) {
        throw new RuntimeException('Неверная структура вариантов маршрута.');
    }
    $distances = [tripDistance($data['trip'], $locations)];
    foreach ($data['alternates'] ?? [] as $alternate) {
        if (!is_array($alternate['trip'] ?? null)) {
            throw new RuntimeException('Неверная структура альтернативного маршрута.');
        }
        $distances[] = tripDistance($alternate['trip'], $locations);
    }
    printf("Расстояния, км: %s; участков: %d\n", implode(', ', array_map(static fn (float $km): string => number_format($km, 2, '.', ''), $distances)), count($locations) - 1);
}

try {
    $status = request('/status');
    printf("Версия Valhalla: %s\n", $status['version'] ?? 'не указана');
    $a = ['lat' => 56.83893, 'lon' => 60.59747];
    $b = ['lat' => 55.44101, 'lon' => 65.34112];
    $c = ['lat' => 55.16444, 'lon' => 61.43684];
    route([$a, $b], 2);
    route([$b, $a], 2);
    route([$a, $c, $b]);
    route([$a, $b]);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
