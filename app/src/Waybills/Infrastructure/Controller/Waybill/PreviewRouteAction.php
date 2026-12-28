<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillFormLocations\GetWaybillFormLocationsQuery;
use App\Waybills\Application\UseCase\Query\PreviewWaybillRoute\PreviewWaybillRouteQuery;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class PreviewRouteAction extends AbstractController
{
    public function __construct(
        private readonly QueryBusInterface $queries,
        private readonly WaybillCreationInputMapper $creationMapper,
        private readonly WaybillFormMapper $mapper,
        private readonly WaybillFormRecovery $recovery,
        private readonly WaybillFillReceiptView $receipts,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/cabinet/waybill/sheets/new/route-preview', name: 'app_cabinet_waybill_sheet_route_preview', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $this->recovery->checkToken($request, 'waybill_new');
            $vehicles = $this->queries->execute(new GetPagedVehiclesQuery(limit: 1, currentDriverOnly: true));
            if (!$vehicles->isSuccess()) {
                throw new ForbiddenException($vehicles->getError()->message);
            }
            $vehicleId = $vehicles->getBody()->items[0]->id ?? null;
            if (null === $vehicleId) {
                throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
            }
            $input = $request->request->all();
            $selection = $this->mapper->destinationSelection($input);
            $result = $this->queries->execute(new PreviewWaybillRouteQuery(
                $vehicleId, $this->creationMapper->mapForRoutePreview($input), $selection['mode'] ?? null, $selection['ids'] ?? [],
            ));
            if (!$result->isSuccess()) {
                $error = $result->getError();
                if ($result->selectionOutdated) {
                    return $this->response(['message' => $error->message, 'error' => 'destination_selection_outdated'], $error->code ?? Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                throw new AppException($error->message, $error->code ?? Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $preview = $result->getBody();
            $input = $this->mapper->withRoutePreview($input, $preview);
            $routes = $this->queries->execute(new GetWaybillDriverRoutesQuery($vehicleId, forCreation: true));
            $routeContext = $this->mapper->routeSelectionContext($routes);
            $locations = $this->queries->execute(new GetWaybillFormLocationsQuery(
                $vehicleId, true, $this->mapper->formLocationIds($input, $routeContext['routeDestinations']),
            ));
            $initial = $input['initialLocation'];
            $initial['locationProof'] = $locations->proofs[$initial['id'] ?? ''] ?? '';
            $html = $this->renderView('cabinet/waybill/sheet/_trip_rows.html.twig', [
                'input' => $input,
                'locked' => false,
                'settlementTypes' => $locations->settlementTypes,
                'routeIndexByLocationId' => $this->mapper->routeIndexes($routeContext['routeDestinations']),
                'canEditRoutes' => $routeContext['canEditRoutes'],
                'locationProofs' => $locations->proofs,
                'locationPermissions' => $locations->permissions,
            ]);

            return $this->response([
                'tripsHtml' => $html,
                'initialLocation' => $initial,
                'fillReceipt' => $this->receipts->forCreation($vehicleId, $preview->usedDestinations),
                'resultHtml' => $this->renderView('cabinet/waybill/sheet/_autopick_result.html.twig', ['fillUsedDestinations' => $preview->usedDestinations]),
            ], Response::HTTP_OK);
        } catch (AppException $exception) {
            return $this->response(['message' => $exception->getMessage()], $exception->getCode());
        } catch (RequestExceptionInterface $exception) {
            return $this->response(['message' => 'Некорректные данные формы путевого листа.'], Response::HTTP_BAD_REQUEST);
        } catch (AccessDeniedException|AuthenticationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
            if ($status >= 500) {
                $this->logger->error('Не удалось подобрать маршрут путевого листа.', ['exception' => $exception]);
            }
            $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];

            return $this->response(['message' => 'Не удалось подобрать маршрут путевого листа.'], $status, $headers);
        }
    }

    /**
     * @param array<string, mixed>               $data
     * @param array<string, string|list<string>> $headers
     */
    private function response(array $data, int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse($data, $status, array_merge($headers, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']));
    }
}
