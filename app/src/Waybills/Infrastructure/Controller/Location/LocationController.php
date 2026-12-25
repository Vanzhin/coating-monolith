<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Location;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationEditReview;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\CreateLocation\CreateLocationCommand;
use App\Waybills\Application\UseCase\Command\CreateLocation\CreateLocationCommandResult;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommandResult;
use App\Waybills\Application\UseCase\Query\GetPagedLocations\GetPagedLocationsQuery;
use App\Waybills\Application\UseCase\Query\GetEditableLocation\GetEditableLocationQuery;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/cabinet/waybill/locations')]
final class LocationController extends AbstractController
{
    private const int PER_PAGE = 10;
    private const string EDIT_TOKEN = 'waybill_location_edit';
    private const string QUICK_TOKEN = 'waybill_location_quick';

    public function __construct(
        private readonly QueryBusInterface $queries,
        private readonly CommandBusInterface $commands,
        private readonly LocationFormMapper $mapper,
        private readonly LocationAccessControl $access,
        private readonly LocationCatalog $locations,
        private readonly LocationSnapshotSigner $signer,
        private readonly LocationEditReview $review,
    ) {
    }

    #[Route('/suggest', name: 'app_cabinet_waybill_location_suggest', methods: ['GET'])]
    public function suggest(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $result = $this->queries->execute(new GetPagedLocationsQuery(new LocationFilter(search: $request->query->getString('q'), pager: Pager::fromPage($page, self::PER_PAGE))));

        return new JsonResponse([
            'items' => array_map(fn (CatalogLocation $location): array => $this->presentForSelection($location->snapshot(), $this->access->canEdit($location)), $result->items),
            'page' => $page,
            'hasMore' => $page * self::PER_PAGE < $result->total,
        ]);
    }

    #[Route('/quick', name: 'app_cabinet_waybill_location_quick', methods: ['POST'])]
    public function quick(Request $request): JsonResponse
    {
        $contentType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));
        if ('application/json' !== $contentType) {
            return new JsonResponse(['message' => 'Ожидается JSON-запрос.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['message' => 'Некорректный JSON.'], Response::HTTP_BAD_REQUEST);
        }
        $token = $payload['_token'] ?? null;
        if (!is_string($token) || !$this->isCsrfTokenValid(self::QUICK_TOKEN, $token)) {
            return new JsonResponse(['message' => 'Сессия устарела, обновите страницу и повторите операцию.'], Response::HTTP_FORBIDDEN);
        }
        unset($payload['_token']);
        try {
            $result = $this->commands->execute(new CreateLocationCommand($this->mapper->fromArray($payload)));
            \assert($result instanceof CreateLocationCommandResult);
        } catch (AppException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], $exception->getCode() ?: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse($this->presentForSelection($result->location), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'app_cabinet_waybill_location_update', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function update(Request $request, string $id): Response
    {
        $input = [];
        try {
            if (!$this->isCsrfTokenValid(self::EDIT_TOKEN, $request->request->getString('_token'))) {
                throw new AppException('Сессия устарела, обновите страницу и повторите операцию.', Response::HTTP_FORBIDDEN);
            }
            $payload = $request->request->all('location');
            if ([] === $payload) {
                $payload = $request->request->all();
            }
            $input = $payload;
            $address = $this->mapper->fromArray($input);
            $proof = $request->request->getString('locationProof');
            $reviewProof = $request->request->getString('reviewProof');
            if ('' !== $reviewProof) {
                $original = $this->originalLocation($request, $id);
                $current = $this->queries->execute(new GetEditableLocationQuery(Uuid::fromString($id)));
                \assert($current instanceof Location);
                $result = $this->review->propose($original, $proof, $address, $current);
                $this->review->assertReviewed($current, $reviewProof, $result, $request->request->getString('reviewResultProof'));
                $address = $result;
                $proof = $reviewProof;
            }
            $result = $this->commands->execute(new UpdateLocationCommand(
                Uuid::fromString($id),
                $address,
                $proof,
                '' !== $reviewProof || array_key_exists('latitude', $payload) || array_key_exists('longitude', $payload),
            ));
            \assert($result instanceof UpdateLocationCommandResult);
        } catch (AppException $exception) {
            $payload = ['message' => $exception->getMessage()];
            if ($exception instanceof LocationSnapshotConflictException && null !== $exception->currentLocation()) {
                $payload['current'] = $this->presentForSelection($exception->currentLocation());
                try {
                    $proposed = $this->review->propose($this->originalLocation($request, $id), $request->request->getString('locationProof'), $this->mapper->fromArray($input), $exception->currentLocation());
                    $payload['proposed'] = $this->mapper->present($proposed);
                    $payload['reviewResultProof'] = $this->review->signResult($proposed);
                } catch (AppException $reviewException) {
                    $payload['message'] = $reviewException->getMessage();
                }
            }

            return new JsonResponse($payload, $exception->getCode() ?: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $payload = $this->presentForSelection($result->location);
        $receipt = $this->refreshReceipt($request, $result);
        if (null !== $receipt) {
            $payload['receipt'] = $receipt;
        }

        return $this->json($payload);
    }

    private function originalLocation(Request $request, string $id): Location
    {
        $data = json_decode($request->request->getString('originalLocation'), true);
        if (!is_array($data) || ($data['id'] ?? null) !== $id) {
            throw new AppException('Не удалось подтвердить исходные данные точки. Откройте её заново.');
        }

        return $this->mapper->fromArray($data);
    }

    /** @return array<string, mixed> */
    private function presentForSelection(Location $location, ?bool $canEdit = null): array
    {
        return [
            ...$this->mapper->present($location),
            'canEdit' => $canEdit ?? $this->locations->canEditReference($location),
            'approvalProof' => $this->signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $location),
        ];
    }

    /**
     * Обновлённая подпись увиденных точек: после явного сохранения точки форма
     * подтверждает уже новые данные, а не требует перезагрузки и потери ввода.
     */
    private function refreshReceipt(Request $request, UpdateLocationCommandResult $result): ?string
    {
        $waybillId = $request->request->getString('waybillId');
        $receipt = $request->request->getString('receipt');
        if ('' === $waybillId || '' === $receipt || !Uuid::isValid($waybillId) || null === $result->before) {
            return null;
        }

        return $this->signer->refreshTransition('waybill-approve-v1|'.$this->access->currentUserId().'|'.$waybillId, $receipt, $result->before, $result->location);
    }
}
