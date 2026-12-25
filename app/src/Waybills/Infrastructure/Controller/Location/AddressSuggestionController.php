<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Location;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\SuggestLocationAddressesQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AddressSuggestionController extends AbstractController
{
    public function __construct(private readonly QueryBusInterface $queries)
    {
    }

    #[Route('/cabinet/waybill/locations/address/suggest', name: 'app_cabinet_waybill_address_suggest', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $token = $request->headers->get('X-CSRF-Token');
        if (!is_string($token) || !$this->isCsrfTokenValid('waybill_address_suggest', $token)) {
            return $this->response(['message' => 'Сессия устарела, обновите страницу и повторите операцию.'], Response::HTTP_FORBIDDEN);
        }

        $payload = json_decode($request->getContent());
        if ('application/json' !== strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]))
            || !$payload instanceof \stdClass || ['query'] !== array_keys(get_object_vars($payload))
            || !is_string($payload->query) || !mb_check_encoding($payload->query, 'UTF-8')
            || 1 !== preg_match('/[^\s\p{Z}]/u', $payload->query) || mb_strlen($payload->query) > 300) {
            return $this->response(['message' => 'Некорректный поисковый запрос.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Let Symfony finish the session lifecycle; early save can revive a logged-out token.
        try {
            $items = $this->queries->execute(new SuggestLocationAddressesQuery($payload->query));
        } catch (ForbiddenException) {
            return $this->response(['message' => 'Недостаточно прав.'], Response::HTTP_FORBIDDEN);
        }

        return null === $items
            ? $this->response(['message' => 'Подсказки временно недоступны.'], Response::HTTP_SERVICE_UNAVAILABLE)
            : $this->response(['items' => $items], Response::HTTP_OK);
    }

    /** @param array<string, mixed> $data */
    private function response(array $data, int $status): JsonResponse
    {
        // ResponseListener оборачивает только точный application/json.
        return new JsonResponse($data, $status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
