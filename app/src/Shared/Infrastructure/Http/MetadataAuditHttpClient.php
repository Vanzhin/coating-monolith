<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Application\Message\MessageBusInterface;
use App\Shared\Infrastructure\Http\Audit\HttpAttemptSequence;
use App\Shared\Infrastructure\Http\Audit\HttpAuditMessage;
use App\Shared\Infrastructure\Http\Audit\HttpAuditRecord;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Наблюдает за одной физической попыткой внутри RetryableHttpClient без чтения тела. */
final class MetadataAuditHttpClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    public function __construct(
        HttpClientInterface $client,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly string $scope,
        private readonly string $host,
        private readonly string $path,
    ) {
        $this->client = $client;
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $url, #[\SensitiveParameter] array $options = []): AsyncResponse
    {
        $sequence = $options['user_data'] ?? null;
        if (!$sequence instanceof HttpAttemptSequence) {
            throw new \LogicException('Отсутствует контекст аудита HTTP.');
        }

        $id = $sequence->correlationId;
        $attempt = $sequence->next();
        $start = hrtime(true);
        $observe = function (ChunkInterface $chunk, AsyncContext $context) use ($id, $attempt, $method, $start): \Generator {
            // При повторе Symfony отменяет ответ после заголовков. AsyncResponse
            // передаёт последний чанк и при отмене, в том числе после ошибки.
            static $recorded = false;
            if (!$recorded && (null !== $chunk->getError() || $chunk->isLast())) {
                $recorded = true;
                $errorClass = $this->errorClass($chunk);
                $status = null === $errorClass ? $context->getInfo('http_code') : null;
                $this->record($id, $attempt, $method, $start, $status ?: null, $errorClass);
            }

            yield $chunk;
        };

        try {
            return new AsyncResponse($this->client, $method, $url, $options, $observe);
        } catch (\Throwable $e) {
            $this->record($id, $attempt, $method, $start, null, $e::class);
            throw $e;
        }
    }

    private function errorClass(ChunkInterface $chunk): ?string
    {
        if (null === $chunk->getError()) {
            return null;
        }
        try {
            return $chunk->isTimeout() ? TimeoutException::class : TransportException::class;
        } catch (TransportExceptionInterface) {
            return TransportException::class;
        }
    }

    private function record(string $id, int $attempt, string $method, int|float $start, ?int $status, ?string $errorClass): void
    {
        try {
            $record = new HttpAuditRecord(
                correlationId: $id,
                attemptNumber: $attempt,
                createdAt: new \DateTimeImmutable(),
                clientScope: $this->scope,
                method: $method,
                host: $this->host,
                path: $this->path,
                query: null,
                requestHeaders: [],
                requestBody: null,
                requestBodyTruncated: false,
                statusCode: $status,
                responseHeaders: [],
                responseBody: null,
                responseBodyTruncated: false,
                durationMs: (int) round((hrtime(true) - $start) / 1_000_000),
                errorClass: $errorClass,
                errorMessage: null,
            );
            $this->bus->executeMessages(new HttpAuditMessage($record));
        } catch (\Throwable) {
            try {
                $this->logger->error('Аудит HTTP-попытки не снят', ['correlationId' => $id, 'attempt' => $attempt]);
            } catch (\Throwable) {
                // Диагностика не должна прерывать запрос или его повтор.
            }
        }
    }
}
