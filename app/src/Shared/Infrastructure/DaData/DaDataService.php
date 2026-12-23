<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\SuggestAddressResult;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Infrastructure\Http\RateLimiterUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class DaDataService implements DaDataServiceInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private AddressSuggestionMapper $mapper,
        private bool $tokenConfigured,
        private LoggerInterface $logger,
    ) {
    }

    public function suggestAddress(#[\SensitiveParameter] string $query, int $count = 10): SuggestAddressResult
    {
        try {
            if (!$this->validAddressQuery($query, $count)) {
                return new SuggestAddressResult(new ServiceError('Некорректные параметры запроса к DaData.'));
            }

            $response = $this->postJson('suggest/address', [
                'query' => $query,
                'count' => $count,
                'locations' => [['country' => '*']],
            ]);

            return new SuggestAddressResult($response instanceof ServiceError ? $response : $this->mapper->map($response, $count));
        } catch (\Throwable $e) {
            return new SuggestAddressResult($this->internalError(__FUNCTION__, $e));
        }
    }

    private function validAddressQuery(#[\SensitiveParameter] string $query, int $count): bool
    {
        return $count >= 1 && $count <= 20
            && mb_check_encoding($query, 'UTF-8')
            && mb_strlen($query, 'UTF-8') <= 300
            && '' !== mb_trim($query, encoding: 'UTF-8');
    }

    /** @param array<string, mixed> $payload */
    private function postJson(string $path, #[\SensitiveParameter] array $payload): \stdClass|ServiceError
    {
        if (!$this->tokenConfigured) {
            return new ServiceError('Ключ DaData не настроен.');
        }

        try {
            $response = $this->client->request('POST', $path, ['json' => $payload]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                return $this->httpError($status);
            }

            $data = json_decode($response->getContent(false), flags: JSON_THROW_ON_ERROR);

            return $data instanceof \stdClass ? $data : new ServiceError('Некорректный формат ответа DaData.');
        } catch (\JsonException) {
            return new ServiceError('Некорректный формат ответа DaData.');
        } catch (TransportExceptionInterface|RateLimitExceededException|RateLimiterUnavailableException $e) {
            return $this->requestError($e);
        }
    }

    private function httpError(int $status): ServiceError
    {
        $message = match ($status) {
            400, 413 => 'DaData отклонила запрос.',
            401 => 'DaData не приняла авторизацию.',
            403 => 'DaData отклонила доступ.',
            429 => 'Превышен лимит запросов к DaData.',
            default => 'Неожиданный ответ DaData.',
        };

        return new ServiceError($message, $status >= 100 && $status <= 599 ? $status : null);
    }

    private function requestError(#[\SensitiveParameter] \Throwable $error): ServiceError
    {
        // При повторной попытке Symfony может обернуть отказ лимитера в TransportException.
        while ($error instanceof TransportExceptionInterface && null !== $error->getPrevious()) {
            $error = $error->getPrevious();
        }

        return match (true) {
            $error instanceof RateLimitExceededException => new ServiceError('Превышен локальный лимит запросов к DaData.'),
            $error instanceof RateLimiterUnavailableException => new ServiceError('Недоступен лимитер запросов к DaData.'),
            default => new ServiceError('Не удалось получить ответ DaData.'),
        };
    }

    private function internalError(string $operation, #[\SensitiveParameter] \Throwable $error): ServiceError
    {
        try {
            $this->logger->error('Внутренняя ошибка сервиса DaData.', [
                'operation' => $operation,
                'errorClass' => $error::class,
            ]);
        } catch (\Throwable) {
            // Ошибка журнала не должна прерывать возврат результата.
        }

        return new ServiceError('Внутренняя ошибка сервиса DaData.');
    }
}
