<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Подписанная квитанция результата автоподбора: stateless-токен `payload.signature`,
 * чтобы на повторном POST показать прошлый успешный результат без хранения в БД/профиле.
 * Назначение подписи отличается от {@see HmacRouteSnapshotSigner}: квитанция подписывает
 * результат подбора (использованные направления + контекст), а не настройки маршрута.
 */
final readonly class HmacFillReceiptSigner
{
    public function __construct(
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function mint(array $payload): string
    {
        $encoded = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $encoded.'.'.hash_hmac('sha256', $encoded, $this->secret);
    }

    /** @return array<string, mixed>|null */
    public function verify(string $token): ?array
    {
        if (!str_contains($token, '.')) {
            return null;
        }
        [$encoded, $signature] = explode('.', $token, 2);
        if (!hash_equals(hash_hmac('sha256', $encoded, $this->secret), $signature)) {
            return null;
        }
        $json = base64_decode($encoded, true);
        if (false === $json) {
            return null;
        }
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }
}
