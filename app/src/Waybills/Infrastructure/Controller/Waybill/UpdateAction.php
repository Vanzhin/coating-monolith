<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\WaybillEditData;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillForEdit\GetWaybillForEditQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillFormLocations\GetWaybillFormLocationsQuery;
use App\Waybills\Application\UseCase\Query\PreviewWaybillRoute\PreviewWaybillRouteQuery;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

#[Route('/cabinet/waybill/sheets')]
final class UpdateAction extends AbstractController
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

    #[Route('/{id}', name: 'app_cabinet_waybill_sheet_show', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function show(Request $request, string $id): Response
    {
        return $this->edit($request, $id);
    }

    #[Route('/{id}/edit', name: 'app_cabinet_waybill_sheet_edit', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        try {
            $editData = $this->editData(new GetWaybillForEditQuery($id, withPredecessor: true));
            $locked = $editData->locked;
            $input = $this->mapper->input($editData);
            $formTitle = 'Путевой лист №'.$editData->number;
            $backUrl = $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $editData->vehicleId]);
        } catch (\Throwable $exception) {
            return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
        }
        $error = null;
        $status = Response::HTTP_OK;
        $saved = false;
        $manualTrip = null;
        if ($request->isMethod('POST')) {
            try {
                $this->mapper->postedInput($request->request->all(), $input);
                $this->recovery->checkToken($request, 'waybill_edit_'.$id);
                if (null !== $editData->editError) {
                    throw new AppException($editData->editError);
                }
                $manualTrip = $request->request->has('manualTrip') ? $this->mapper->manualTripIndex($request->request->getString('manualTrip'), $input) : null;
                if (null !== $manualTrip) {
                    // Только переключение формы, без сохранения листа и справочника.
                } elseif ('fill_route' === $request->request->getString('action')) {
                    $input = $this->withFilledRoute($this->mapper->updateCommand($id, $input), $input, $editData->vehicleId, $editData->id);
                } elseif ('approve' === $request->request->getString('action')) {
                    $result = $this->commands->execute(new ApproveWaybillCommand($id, null, $this->mapper->updateCommand($id, $input)));
                    if (!$result->isSuccess()) {
                        $error = $result->getError()->message;
                        $status = $result->getError()->code;
                    } else {
                        if ($result->getBody()->approved) {
                            $this->addFlash('success', 'Путевой лист утверждён. Изменение и удаление больше недоступны.');
                        } else {
                            $this->addFlash('warning', 'Путевой лист сохранён, но не утверждён.');
                        }
                        $saved = true;
                    }
                } else {
                    $result = $this->commands->execute($this->mapper->updateCommand($id, $input));
                    if ($result->isSuccess()) {
                        $saved = true;
                    } else {
                        $error = $result->getError()->message;
                        $status = $result->getError()->code;
                    }
                }
            } catch (AppException $exception) {
                $error = $exception->getMessage();
                $status = $exception->getCode();
            } catch (RequestExceptionInterface $exception) {
                return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
            } catch (AccessDeniedException|AuthenticationException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                    return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
                }
                $this->logger->error('Не удалось обработать форму путевого листа.', ['exception' => $exception]);
                $error = 'Не удалось обработать путевой лист. Попробуйте ещё раз.';
                $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
            }
        }
        if ($saved) {
            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
        }
        if ($request->isMethod('POST')) {
            try {
                $editData = $this->editData(new GetWaybillForEditQuery($id, withPredecessor: true, locationIds: $this->mapper->linkedTripLocationIds($input), refreshVehicle: true));
                $locked = $editData->locked;
                $formTitle = 'Путевой лист №'.$editData->number;
                $backUrl = $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $editData->vehicleId]);
                $coordinatesProvided = null !== $manualTrip && (array_key_exists('latitude', $input['trips'][$manualTrip]) || array_key_exists('longitude', $input['trips'][$manualTrip]));
                $input = $this->mapper->hydrateLinkedTripViews($input, $editData->locations);
                if (null !== $manualTrip && null === $error) {
                    $input = $this->mapper->switchTripToManual($input, $manualTrip, $coordinatesProvided);
                }
            } catch (\Throwable $exception) {
                return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
            }
        }

        try {
            $routes = $this->queries->execute(new GetWaybillDriverRoutesQuery($editData->vehicleId));
        } catch (\Throwable $exception) {
            return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
        }
        $routeContext = $this->mapper->routeSelectionContext($routes);
        try {
            $formLocations = $this->queries->execute(new GetWaybillFormLocationsQuery(
                $id, false, $this->mapper->formLocationIds($input, $routeContext['routeDestinations']),
            ));
        } catch (\Throwable $exception) {
            return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
        }
        [$selectedIndexes, $selectionMode, $selectionJson, $selectionError] = $this->mapper->destinationSelectionForRender($input, $routeContext['destinationIds']);
        $error = $this->mapper->mergeFormErrors($error, $selectionError);

        return $this->render('cabinet/waybill/sheet/form.html.twig', [
            'creating' => false,
            'locked' => $locked,
            'waybillId' => $editData->id,
            'formTitle' => $formTitle,
            'backUrl' => $backUrl,
            'tokenId' => 'waybill_edit_'.$id,
            'input' => $input, 'error' => $error, 'timezone' => date_default_timezone_get(), 'settlementTypes' => $formLocations->settlementTypes,
            'routeDestinations' => $routeContext['routeDestinations'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $formLocations->proofs,
            'locationPermissions' => $formLocations->permissions,
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->receipts->forForm($input, $editData->vehicleId, $editData->id),
            'fillReceipt' => $input['fillReceipt'] ?? '',
        ], new Response(status: $status));
    }

    private function editData(GetWaybillForEditQuery $query): WaybillEditData
    {
        $result = $this->queries->execute($query);
        if (!$result->isSuccess()) {
            $error = $result->getError();
            if (Response::HTTP_FORBIDDEN === $error->code) {
                throw new ForbiddenException($error->message);
            }
            throw new AppException($error->message, $error->code ?? Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $result->getBody();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function withFilledRoute(UpdateWaybillCommand $command, array $input, string $vehicleId, ?string $waybillId = null): array
    {
        $selection = $this->mapper->destinationSelection($input);
        $result = $this->queries->execute(new PreviewWaybillRouteQuery($vehicleId, $command, $selection['mode'] ?? null, $selection['ids'] ?? []));
        if (!$result->isSuccess()) {
            $error = $result->getError();
            throw new AppException($error->message, $error->code ?? Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $preview = $result->getBody();
        $input = $this->mapper->withRoutePreview($input, $preview);
        $input['fillUsedDestinations'] = $preview->usedDestinations;
        $input['fillReceipt'] = $this->receipts->forPreview($vehicleId, $waybillId, $preview->usedDestinations);

        return $input;
    }
}
