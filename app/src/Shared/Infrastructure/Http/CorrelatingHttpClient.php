<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\Http\Audit\HttpAttemptSequence;
use App\Shared\Infrastructure\Http\Audit\HttpRequestSnapshot;
use App\Shared\Infrastructure\Http\Audit\RequestSnapshotStore;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Внешний слой задаёт общую корреляцию для всех повторов через user_data.
 * Снимок запроса нужен только для полного аудита через AuditingRetryStrategy.
 */
final class CorrelatingHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function __construct(
        HttpClientInterface $client,
        private readonly string $clientScope,
        private readonly HttpHeaderRedactor $redactor,
        private readonly RequestSnapshotStore $store,
        private readonly int $bodyMaxBytes,
        private readonly bool $metadataOnly = false,
    ) {
        $this->client = $client;
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $url, #[\SensitiveParameter] array $options = []): ResponseInterface
    {
        $correlationId = Uuid::v4()->toRfc4122();
        if ($this->metadataOnly) {
            $options['user_data'] = new HttpAttemptSequence($correlationId);

            return $this->client->request($method, $url, $options);
        }

        $body = BodyCapper::cap($this->extractBody($options), $this->bodyMaxBytes);

        $this->store->put(new HttpRequestSnapshot(
            correlationId: $correlationId,
            clientScope: $this->clientScope,
            method: $method,
            headers: $this->redactor->redactHeaders($this->headersFrom($options)),
            body: $body['text'],
            bodyTruncated: $body['truncated'],
        ));

        $options['user_data'] = $correlationId;

        return $this->client->request($method, $url, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, list<string>|string>
     */
    private function headersFrom(array $options): array
    {
        $headers = $options['headers'] ?? [];

        return \is_array($headers) ? $headers : [];
    }

    /** @param array<string, mixed> $options */
    private function extractBody(array $options): ?string
    {
        if (isset($options['json'])) {
            return json_encode($options['json'], JSON_UNESCAPED_UNICODE) ?: null;
        }

        $body = $options['body'] ?? null;

        return \is_string($body) ? $body : null;
    }
}
