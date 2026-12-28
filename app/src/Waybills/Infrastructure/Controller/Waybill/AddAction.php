<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillFormLocations\GetWaybillFormLocationsQuery;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class AddAction extends AbstractController
{
    public function __construct(
        private readonly QueryBusInterface $queries,
        private readonly CommandBusInterface $commands,
        private readonly WaybillFormMapper $mapper,
        private readonly WaybillFormRecovery $recovery,
        private readonly WaybillFillReceiptView $receipts,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/cabinet/waybill/sheets/new', name: 'app_cabinet_waybill_sheet_new', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $vehicles = $this->queries->execute(new GetPagedVehiclesQuery(limit: 1, currentDriverOnly: true));
        if (!$vehicles->isSuccess()) {
            throw new ForbiddenException($vehicles->getError()->message);
        }
        $vehicleId = $vehicles->getBody()->items[0]->id ?? null;
        if (null === $vehicleId) {
            if ($request->isMethod('POST')) {
                return $this->recovery->unavailable($request, 'waybill_new', new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND));
            }
            $this->addFlash('warning', 'Чтобы создать путевой лист, сначала сядьте в автомобиль.');

            return $this->redirectToRoute('app_cabinet_waybill_vehicle_list');
        }
        try {
            $vehicle = $this->queries->execute(new GetVehicleQuery($vehicleId, forWaybillCreation: true, requireWaybillCreationAccess: true));
            $input = $this->mapper->createInput($vehicle);
        } catch (\Throwable $exception) {
            return $this->recovery->unavailable($request, 'waybill_new', $exception);
        }
        $error = null;
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            try {
                $this->mapper->postedInput($request->request->all(), $input, creating: true);
                $this->recovery->checkToken($request, 'waybill_new');
                if ($request->request->has('action') || $request->request->has('manualTrip')) {
                    throw new AppException('Некорректное действие формы путевого листа.');
                }
                $result = $this->commands->execute($this->mapper->createCommand($vehicleId, $input));
                if (!$result->isSuccess()) {
                    $failure = $result->getError();
                    throw new AppException($failure->message, $failure->code ?? Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $result->getBody()->id]);
            } catch (AppException $exception) {
                $error = $exception->getMessage();
                $status = $exception->getCode();
            } catch (RequestExceptionInterface $exception) {
                return $this->recovery->unavailable($request, 'waybill_new', $exception);
            } catch (AccessDeniedException|AuthenticationException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                    return $this->recovery->unavailable($request, 'waybill_new', $exception);
                }
                $this->logger->error('Не удалось обработать форму путевого листа.', ['exception' => $exception]);
                $error = 'Не удалось обработать путевой лист. Попробуйте ещё раз.';
                $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
            }
        }
        try {
            $routes = $this->queries->execute(new GetWaybillDriverRoutesQuery($vehicleId, forCreation: true));
            $routeContext = $this->mapper->routeSelectionContext($routes);
            $locations = $this->queries->execute(new GetWaybillFormLocationsQuery(
                $vehicleId, true, $this->mapper->formLocationIds($input, $routeContext['routeDestinations']),
            ));
        } catch (\Throwable $exception) {
            return $this->recovery->unavailable($request, 'waybill_new', $exception);
        }
        if ($request->isMethod('POST')) {
            $input = $this->mapper->hydrateLinkedTripViews($input, $locations->locations);
        }
        [$selectedIndexes, $selectionMode, $selectionJson, $selectionError] = $this->mapper->destinationSelectionForRender($input, $routeContext['destinationIds']);

        return $this->render('cabinet/waybill/sheet/form.html.twig', [
            'creating' => true,
            'locked' => false,
            'formTitle' => 'Новый путевой лист',
            'backUrl' => $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $vehicleId]),
            'tokenId' => 'waybill_new',
            'input' => $input,
            'error' => $this->mapper->mergeFormErrors($error, $selectionError),
            'timezone' => date_default_timezone_get(),
            'settlementTypes' => $locations->settlementTypes,
            'routeDestinations' => $routeContext['routeDestinations'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $locations->proofs,
            'locationPermissions' => $locations->permissions,
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->receipts->forForm($input, $vehicleId, null),
            'fillReceipt' => $input['fillReceipt'] ?? '',
        ], new Response(status: $status));
    }
}
