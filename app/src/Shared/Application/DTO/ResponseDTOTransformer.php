<?php

declare(strict_types=1);

namespace App\Shared\Application\DTO;

use Symfony\Component\HttpFoundation\Response;

readonly class ResponseDTOTransformer
{
    public function buildResponseData(Response $response): ResponseDTO
    {
        if ($response->getStatusCode() < 400) {
            $result = new ResponseDTO(
                'success',
                $response->getStatusCode(),
                json_decode($response->getContent(), true),
                null
            );
        } else {
            $decoded = json_decode((string) $response->getContent(), true);
            $data = null;
            if (is_array($decoded)) {
                $message = $decoded['message'] ?? null;
                // Конфликт точки несёт актуальную версию и свежую подпись для явного
                // подтверждения повтора; остальные ошибки сохраняют прежний контракт.
                if (array_key_exists('current', $decoded)) {
                    unset($decoded['message']);
                    $data = $decoded;
                }
            } else {
                $message = null;
            }
            $result = new ResponseDTO(
                'error',
                $response->getStatusCode(),
                $data,
                is_string($message) ? $message : null
            );
        }

        return $result;
    }
}
