<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** В отличие от ThrottlingHttpClient, проверяет лимит до отправки и не ждёт освобождения квоты. */
final class RateLimitedHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    /** @param \Closure(): RateLimiterFactoryInterface $limiter */
    public function __construct(HttpClientInterface $client, private readonly \Closure $limiter)
    {
        $this->client = $client;
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $url, #[\SensitiveParameter] array $options = []): ResponseInterface
    {
        try {
            $limit = ($this->limiter)()->create()->consume(1);
        } catch (\Throwable) {
            throw new RateLimiterUnavailableException('Недоступен лимитер исходящих HTTP-запросов.');
        }
        $limit->ensureAccepted();

        return $this->client->request($method, $url, $options);
    }
}
