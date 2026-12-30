<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Application\Message\MessageBusInterface;
use App\Shared\Infrastructure\Http\Audit\AuditingRetryStrategy;
use App\Shared\Infrastructure\Http\Audit\RequestSnapshotStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * В полном режиме аудит выполняет стратегия ретрая. В metadata_only
 * декоратор внутри RetryableHttpClient видит и последнюю попытку.
 * Все числа (попытки/задержка/множитель/лимит тела/рубильник) — из конфига, не зашиты.
 * Интеграция (NetAngels и пр.) зовёт wrap() на свой scoped-клиент.
 */
final readonly class AuditedHttpClientFactory
{
    public function __construct(
        private MessageBusInterface $bus,
        private RequestSnapshotStore $store,
        private HttpHeaderRedactor $redactor,
        private LoggerInterface $logger,
        private int $maxRetries,
        private int $retryDelayMs,
        private float $retryMultiplier,
        private int $bodyMaxBytes,
        private bool $auditEnabled,
    ) {
    }

    /** @param (\Closure(): RateLimiterFactoryInterface)|null $limiter */
    public function wrap(
        HttpClientInterface $base,
        string $scope,
        string $auditMode = 'full',
        string $auditHost = 'redacted.invalid',
        string $auditPath = '/',
        ?\Closure $limiter = null,
        ?int $maxRetries = null,
    ): HttpClientInterface {
        if (!\in_array($auditMode, ['full', 'metadata_only'], true)) {
            throw new \InvalidArgumentException('Неизвестный режим аудита HTTP.');
        }
        if (null !== $maxRetries && $maxRetries < 0) {
            throw new \InvalidArgumentException('Количество повторов HTTP не может быть отрицательным.');
        }
        $metadataOnly = 'metadata_only' === $auditMode;
        $genericStrategy = new GenericRetryStrategy(
            GenericRetryStrategy::DEFAULT_RETRY_STATUS_CODES,
            $this->retryDelayMs,
            $this->retryMultiplier,
        );

        // Штатный retry-лог Symfony включает текст сетевого исключения.
        $retryLogger = $metadataOnly ? null : $this->logger;
        $strategy = $genericStrategy;
        if ($this->auditEnabled && $metadataOnly) {
            $base = new MetadataAuditHttpClient($base, $this->bus, $this->logger, $scope, $auditHost, $auditPath);
        } elseif ($this->auditEnabled) {
            $strategy = new AuditingRetryStrategy(
                $genericStrategy,
                $this->bus,
                $this->store,
                $this->redactor,
                $this->bodyMaxBytes,
                $this->logger,
            );
        }
        // Повтор тоже расходует лимит. Отказ до транспорта не является HTTP-попыткой.
        if (null !== $limiter) {
            $base = new RateLimitedHttpClient($base, $limiter);
        }
        $retryable = new RetryableHttpClient($base, $strategy, $maxRetries ?? $this->maxRetries, $retryLogger);
        if (!$this->auditEnabled) {
            return $retryable;
        }

        return new CorrelatingHttpClient($retryable, $scope, $this->redactor, $this->store, $this->bodyMaxBytes, $metadataOnly);
    }
}
