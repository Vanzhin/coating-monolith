<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Domain\Templating\TemplateFile;
use App\Shared\Domain\Templating\TextValue;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Service\TemplateRendering;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Application\UseCase\Command\ApproveWaybill\ApproveWaybillCommand;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\DeleteWaybill\DeleteWaybillCommand;
use App\Waybills\Application\UseCase\Command\FillWaybillRoute\FillWaybillRouteCommand;
use App\Waybills\Application\UseCase\Command\LockWaybill\LockWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillForEdit\GetWaybillForEditQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillRenderData\GetWaybillRenderDataQuery;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\VehicleFilter;
use App\Waybills\Domain\Repository\WaybillFilter;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use App\Waybills\Infrastructure\Security\HmacFillReceiptSigner;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Uid\Uuid;

#[Route('/cabinet/waybill/sheets')]
final class WaybillController extends AbstractController
{
    private const int PER_PAGE = 10;

    public function __construct(private readonly QueryBusInterface $queries, private readonly CommandBusInterface $commands, private readonly WaybillFormMapper $mapper, private readonly LocationFormMapper $locationMapper, private readonly TemplateRendering $rendering, private readonly string $waybillTemplatePath, private readonly LoggerInterface $logger, private readonly RouteSnapshotSigner $signer, private readonly LocationSnapshotSigner $locationSigner, private readonly WaybillAccessControl $access, private readonly HmacFillReceiptSigner $receiptSigner, private readonly LocationCatalog $locations)
    {
    }

    #[Route('', name: 'app_cabinet_waybill_sheet_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $vehicleId = $request->query->getString('vehicleId');
        $status = $request->query->getString('status');
        if (!in_array($status, ['draft', 'done'], true)) {
            $status = '';
        }
        $from = $request->query->getString('from');
        $to = $request->query->getString('to');
        $page = max(1, $request->query->getInt('page', 1));
        $filter = new WaybillFilter(
            vehicleId: '' === $vehicleId ? null : $vehicleId,
            pager: Pager::fromPage($page, self::PER_PAGE),
            locked: match ($status) {
                'draft' => false, 'done' => true, default => null,
            },
            from: '' === $from ? null : $from,
            to: '' === $to ? null : $to,
        );
        $result = $this->queries->execute(new GetPagedWaybillsQuery($filter));
        $selectedVehicle = null;
        if (Uuid::isValid($vehicleId)) {
            try {
                $vehicle = $this->queries->execute(new GetVehicleQuery($vehicleId));
                $selectedVehicle = ['id' => $vehicle->id, 'title' => $vehicle->model.' — '.strtoupper($vehicle->registrationNumber)];
            } catch (AppException $exception) {
                if (Response::HTTP_NOT_FOUND !== $exception->getCode()) {
                    throw $exception;
                }
            }
        }

        return $this->render('cabinet/waybill/sheet/list.html.twig', [
            'items' => $result->items, 'total' => $result->total, 'vehicleId' => $vehicleId,
            'status' => $status, 'from' => $from, 'to' => $to, 'selectedVehicle' => $selectedVehicle,
            'page' => $page, 'perPage' => self::PER_PAGE,
        ]);
    }

    #[Route('/new', name: 'app_cabinet_waybill_sheet_new', methods: ['GET'])]
    public function new(): Response
    {
        $vehicles = $this->queries->execute(new GetPagedVehiclesQuery(new VehicleFilter(pager: Pager::fromPage(1, 1)), currentDriverOnly: true));
        $vehicle = $vehicles->items[0] ?? null;
        if (null === $vehicle) {
            $this->addFlash('warning', 'Чтобы создать путевой лист, сначала сядьте в автомобиль.');

            return $this->redirectToRoute('app_cabinet_waybill_vehicle_list');
        }

        return $this->redirectToRoute('app_cabinet_waybill_sheet_create', ['vehicleId' => $vehicle->id]);
    }

    #[Route('/new/{vehicleId}', name: 'app_cabinet_waybill_sheet_create', methods: ['GET', 'POST'])]
    public function create(Request $request, string $vehicleId): Response
    {
        try {
            $vehicle = $this->queries->execute(new GetVehicleQuery($vehicleId, forWaybillCreation: true));
            $input = $this->mapper->createInput($vehicle);
        } catch (\Throwable $exception) {
            return $this->unavailableInput($request, 'waybill_new_'.$vehicleId, $exception);
        }
        $error = null;
        $status = Response::HTTP_OK;
        $createdId = null;
        if ($request->isMethod('POST')) {
            try {
                $this->postedInput($request, $input, creating: true);
                $this->checkToken($request, 'waybill_new_'.$vehicleId);
                if ('refresh_readings' === $request->request->getString('action')) {
                    $fresh = $this->mapper->createInput($vehicle);
                    $input['initialOdometer'] = $fresh['initialOdometer'];
                    $input['initialFuel'] = $fresh['initialFuel'];
                    $input['consumptionRate'] = $fresh['consumptionRate'];
                } elseif ('fill_route' === $request->request->getString('action')) {
                    $input = $this->withFilledRoute($this->mapper->createCommand($vehicleId, $input), $input, $vehicleId);
                } else {
                    $createdId = $this->commands->execute($this->mapper->createCommand($vehicleId, $input));
                }
            } catch (AppException $exception) {
                $error = $exception->getMessage();
                $status = $exception->getCode();
            } catch (RequestExceptionInterface $exception) {
                return $this->unavailableInput($request, 'waybill_new_'.$vehicleId, $exception);
            } catch (AccessDeniedException|AuthenticationException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                    return $this->unavailableInput($request, 'waybill_new_'.$vehicleId, $exception);
                }
                $this->logger->error('Не удалось обработать форму путевого листа.', ['exception' => $exception]);
                $error = 'Не удалось обработать путевой лист. Попробуйте ещё раз.';
                $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
            }
        }
        if (null !== $createdId) {
            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $createdId]);
        }
        if ($request->isMethod('POST')) {
            try {
                $this->queries->execute(new GetVehicleQuery($vehicleId, forWaybillCreation: true, requireWaybillCreationAccess: true));
            } catch (\Throwable $exception) {
                return $this->unavailableInput($request, 'waybill_new_'.$vehicleId, $exception);
            }
        }

        try {
            $routes = $this->queries->execute(new GetWaybillDriverRoutesQuery($vehicleId, forCreation: true));
        } catch (\Throwable $exception) {
            return $this->unavailableInput($request, 'waybill_new_'.$vehicleId, $exception);
        }
        $routeContext = $this->routeSelectionContext($routes->driverId, $routes->driverOwnerId, $routes->routeSettings);
        [$selectedIndexes, $selectionMode, $selectionJson, $selectionError, $renderedSnapshotSignature] = $this->selectionForRender($input, $routeContext);
        $error = $this->formError($error, $selectionError);

        return $this->render('cabinet/waybill/sheet/form.html.twig', [
            'creating' => true,
            'locked' => false,
            'formTitle' => 'Новый путевой лист',
            'backUrl' => $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $vehicleId]),
            'tokenId' => 'waybill_new_'.$vehicleId,
            'input' => $input, 'error' => $error, 'timezone' => date_default_timezone_get(), 'settlementTypes' => SettlementType::cases(),
            'routeDestinations' => $routeContext['routeDestinations'],
            'destinationSnapshotSignature' => $renderedSnapshotSignature,
            'currentDestinationSnapshotSignature' => $routeContext['destinationSnapshotSignature'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $this->locationProofsForInput($input, $routeContext['routeDestinations']),
            'locationPermissions' => $this->locationPermissionsForInput($input, $routeContext['routeDestinations']),
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->fillResultForRender($input, $vehicleId, null),
            'fillReceipt' => $input['fillReceipt'] ?? '',
            'locationsReceipt' => '',
        ], new Response(status: $status));
    }

    #[Route('/{id}', name: 'app_cabinet_waybill_sheet_show', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function show(Request $request, string $id): Response
    {
        return $this->edit($request, $id);
    }

    #[Route('/{id}/delete', name: 'app_cabinet_waybill_sheet_delete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        try {
            $this->checkToken($request, 'waybill_delete_'.$id);
            $this->commands->execute(new DeleteWaybillCommand($id, $this->postedVersion($request)));
            $this->addFlash('success', 'Черновик путевого листа удалён.');

            return $this->redirectToRoute('app_cabinet_waybill_sheet_list');
        } catch (AppException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
        }
    }

    #[Route('/{id}/approve', name: 'app_cabinet_waybill_sheet_approve', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function approve(Request $request, string $id): Response
    {
        try {
            $this->checkToken($request, 'waybill_approve_'.$id);
            $this->commands->execute(new LockWaybillCommand($id, $this->postedVersion($request), $request->request->getString('locationsReceipt')));
            $this->addFlash('success', 'Путевой лист утверждён. Изменение и удаление больше недоступны.');
        } catch (AppException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
    }

    #[Route('/{id}/download', name: 'app_cabinet_waybill_sheet_download', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function download(string $id): Response
    {
        $data = $this->queries->execute(new GetWaybillRenderDataQuery($id));
        $number = $data->get('number');
        $number = $number instanceof TextValue ? $number->value : '';
        try {
            $document = $this->rendering->render(new TemplateFile($this->waybillTemplatePath), $data);
        } catch (AppException $exception) {
            $this->addFlash('danger', 'Не удалось сформировать XLSX: '.$exception->getMessage());

            return $this->redirectToRoute('app_cabinet_waybill_sheet_show', ['id' => $id]);
        }
        $response = new Response($document->content, headers: ['Content-Type' => $document->mimeType()]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'путевой-лист-'.$number.'.'.$document->extension(),
            'waybill-'.$number.'.'.$document->extension(),
        ));

        return $response;
    }

    #[Route('/{id}/edit', name: 'app_cabinet_waybill_sheet_edit', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        try {
            $editData = $this->queries->execute(new GetWaybillForEditQuery($id, withPredecessor: true));
            $waybill = $editData->waybill;
            $locked = $waybill->isLocked();
            $input = $this->mapper->input($waybill, $editData->version, $editData->predecessor);
            $input['initialLocation'] = $this->locationMapper->present($this->actualDeparture($waybill, $editData->predecessor));
            $formTitle = 'Путевой лист №'.$waybill->getNumber();
            $backUrl = $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $waybill->vehicleId()]);
        } catch (\Throwable $exception) {
            return $this->unavailableInput($request, 'waybill_edit_'.$id, $exception);
        }
        $error = null;
        $status = Response::HTTP_OK;
        $saved = false;
        if ($request->isMethod('POST')) {
            try {
                $this->postedInput($request, $input);
                $this->checkToken($request, 'waybill_edit_'.$id);
                $waybill->assertEditable();
                if ('fill_route' === $request->request->getString('action')) {
                    $input = $this->withFilledRoute($this->mapper->updateCommand($waybill, $input), $input, $waybill->vehicleId(), $waybill->getId());
                } elseif ('approve' === $request->request->getString('action')) {
                    $this->commands->execute(new ApproveWaybillCommand($id, null, $this->mapper->updateCommand($waybill, $input), $input['locationsReceipt'] ?? null, $this->locationProofs($input)));
                    $this->addFlash('success', 'Путевой лист утверждён. Изменение и удаление больше недоступны.');
                    $saved = true;
                } else {
                    $this->commands->execute($this->mapper->updateCommand($waybill, $input));
                    $saved = true;
                }
            } catch (AppException $exception) {
                $error = $exception->getMessage();
                $status = $exception->getCode();
            } catch (RequestExceptionInterface $exception) {
                return $this->unavailableInput($request, 'waybill_edit_'.$id, $exception);
            } catch (AccessDeniedException|AuthenticationException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                    return $this->unavailableInput($request, 'waybill_edit_'.$id, $exception);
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
                $this->queries->execute(new GetWaybillQuery($id, refreshVehicle: true));
                $editData = $this->queries->execute(new GetWaybillForEditQuery($id, withPredecessor: true, locationIds: null === $error ? null : $this->linkedTripLocationIds($input)));
                $waybill = $editData->waybill;
                $locked = $waybill->isLocked();
                $formTitle = 'Путевой лист №'.$waybill->getNumber();
                $backUrl = $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $waybill->vehicleId()]);
            } catch (\Throwable $exception) {
                return $this->unavailableInput($request, 'waybill_edit_'.$id, $exception);
            }
        }

        try {
            $routes = $this->queries->execute(new GetWaybillDriverRoutesQuery($waybill->vehicleId()));
        } catch (\Throwable $exception) {
            return $this->unavailableInput($request, 'waybill_edit_'.$id, $exception);
        }
        $routeContext = $this->routeSelectionContext($routes->driverId, $routes->driverOwnerId, $routes->routeSettings);
        [$selectedIndexes, $selectionMode, $selectionJson, $selectionError, $renderedSnapshotSignature] = $this->selectionForRender($input, $routeContext);
        $error = $this->formError($error, $selectionError);
        $locationsReceipt = $request->isMethod('POST')
            ? ($input['locationsReceipt'] ?? '')
            : $this->approvalReceipt($waybill, $editData->predecessor ?? null, $routeContext['routeDestinations']);

        return $this->render('cabinet/waybill/sheet/form.html.twig', [
            'creating' => false,
            'locked' => $locked,
            'waybill' => $waybill,
            'formTitle' => $formTitle,
            'backUrl' => $backUrl,
            'tokenId' => 'waybill_edit_'.$id,
            'input' => $input, 'error' => $error, 'timezone' => date_default_timezone_get(), 'settlementTypes' => SettlementType::cases(),
            'routeDestinations' => $routeContext['routeDestinations'],
            'destinationSnapshotSignature' => $renderedSnapshotSignature,
            'currentDestinationSnapshotSignature' => $routeContext['destinationSnapshotSignature'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $this->locationProofsForInput($input, $routeContext['routeDestinations']),
            'locationPermissions' => $this->locationPermissionsForInput($input, $routeContext['routeDestinations']),
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->fillResultForRender($input, $waybill->vehicleId(), $waybill->getId()),
            'fillReceipt' => $input['fillReceipt'] ?? '',
            'locationsReceipt' => $locationsReceipt,
        ], new Response(status: $status));
    }

    private function formError(?string $error, ?string $selectionError): ?string
    {
        if (null === $selectionError || $selectionError === $error) {
            return $error;
        }

        return null === $error ? $selectionError : $selectionError.' '.$error;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function withFilledRoute(CreateWaybillCommand|UpdateWaybillCommand $command, array $input, string $vehicleId, ?string $waybillId = null): array
    {
        $selection = $this->mapper->destinationSelection($input);
        $result = $this->commands->execute(new FillWaybillRouteCommand(
            $command,
            $selection['mode'] ?? null,
            $selection['indexes'] ?? [],
            $selection['signature'] ?? null,
        ));
        if (!$result->isSuccessful()) {
            throw new AppException($result->error() ?? 'Не удалось заполнить маршрут.');
        }
        $route = $result->route();
        if (null === $route) {
            throw new \LogicException('Успешный результат заполнения не содержит маршрут.');
        }

        $pending = $this->locations->pendingTripCoordinateChanges(...$command->trips);
        $visible = [];
        foreach ($route->logs() as $trip) {
            if (null !== $trip->destination->location->id) {
                $visible[(string) $trip->destination->location->id] = true;
            }
        }
        $pendingSeen = [];
        foreach ($pending as $id => $change) {
            $pendingSeen[$id] = $this->locations->seenLocations(...$change['proofs'])[$id] ?? null;
            if (!isset($visible[$id])) {
                throw new AppException('Сохраните изменение координат точки перед заполнением маршрута.');
            }
        }
        $input = $this->mapper->withRoute($input, $route);
        $this->assertPendingChangesRetained($input['trips'], $pending);
        $index = 0;
        foreach ($route->logs() as $trip) {
            $location = $trip->destination->location;
            if (null !== $location->id) {
                $change = $pending[(string) $location->id] ?? null;
                if (null !== $change) {
                    if (null === $input['trips'][$index]['locationProof']) {
                        $id = (string) $location->id;
                        if (RouteLogOrigin::Automatic !== $trip->origin || !$location->hasSameSnapshot($change['before'])
                            || null === $pendingSeen[$id] || !hash_equals($pendingSeen[$id], $change['before']->snapshotHash())) {
                            throw new AppException('Сохраните изменение координат точки перед заполнением маршрута.');
                        }
                        // Новая автопоездка получает собственное доказательство фактически показанного
                        // исходного снимка, а не proof и ввод другой строки.
                        $input['trips'][$index]['locationProof'] = $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $location);
                        $input['trips'][$index]['coordinateOriginal'] = json_encode($location->jsonSerialize(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    }
                } elseif (null === $input['trips'][$index]['locationProof']) {
                    $input['trips'][$index]['locationProof'] = $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $location);
                }
            }
            ++$index;
        }
        $used = $this->serializeUsedDestinations($result->usedDestinations());
        $input['fillUsedDestinations'] = $used;
        $input['fillReceipt'] = $this->receiptSigner->mint([
            'purpose' => 'waybill-fill-receipt-v1',
            'actor' => $this->access->currentUserId(),
            'vehicle' => $vehicleId,
            'waybill' => $waybillId,
            'destinations' => $used,
        ]);

        return $input;
    }

    /** @param list<array<string, mixed>> $rows
     *  @param array<string, array{before: Location, after: Location, proofs: list<string>}> $pending */
    private function assertPendingChangesRetained(array $rows, array $pending): void
    {
        $retainedChanges = [];
        foreach ($rows as $row) {
            $change = $pending[$row['locationId']] ?? null;
            if (null === $change || null === $row['locationProof']) {
                continue;
            }
            $latitude = '' === $row['latitude'] ? null : (float) $row['latitude'];
            $longitude = '' === $row['longitude'] ? null : (float) $row['longitude'];
            if (in_array($row['locationProof'], $change['proofs'], true)
                && $latitude === $change['after']->latitude && $longitude === $change['after']->longitude) {
                $retainedChanges[$row['locationId']] = true;
            }
        }
        foreach ($pending as $id => $change) {
            if (!isset($retainedChanges[$id])) {
                throw new AppException('Сохраните изменение координат точки перед заполнением маршрута.');
            }
        }
    }

    /** @param list<array{index: int, destination: Destination}> $used
     *  @return list<array{index: int, location: array<string, mixed>, distance: int, enterprise: ?string}> */
    private function serializeUsedDestinations(array $used): array
    {
        return array_map(static fn (array $item): array => [
            'index' => $item['index'],
            'location' => $item['destination']->location->jsonSerialize(),
            'distance' => $item['destination']->distance,
            'enterprise' => $item['destination']->enterprise,
        ], $used);
    }

    /** @param array<string, mixed> $input
     *  @return list<array{index: int, location: array<string, mixed>, distance: int, enterprise: ?string}>|null */
    private function fillResultForRender(array $input, string $vehicleId, ?string $waybillId): ?array
    {
        $token = $input['fillReceipt'] ?? '';
        if (!is_string($token) || '' === $token) {
            return null;
        }
        $payload = $this->receiptSigner->verify($token);
        if (null === $payload
            || 'waybill-fill-receipt-v1' !== ($payload['purpose'] ?? null)
            || $this->access->currentUserId() !== ($payload['actor'] ?? null)
            || $vehicleId !== ($payload['vehicle'] ?? null)
            || $waybillId !== ($payload['waybill'] ?? null)
            || !is_array($payload['destinations'] ?? null)) {
            return null;
        }

        return $payload['destinations'];
    }

    /**
     * @return array{routeDestinations: list<Destination>, destinationSnapshotSignature: string, canEditRoutes: bool}
     */
    private function routeSelectionContext(?string $driverId, ?string $driverOwnerId, ?RouteSettings $settings): array
    {
        if (null === $driverId || null === $settings) {
            return ['routeDestinations' => [], 'destinationSnapshotSignature' => '', 'canEditRoutes' => false];
        }

        return [
            'routeDestinations' => $settings->destinations(),
            'destinationSnapshotSignature' => $this->signer->sign($driverId, $settings),
            'canEditRoutes' => $driverOwnerId === $this->access->currentUserId(),
        ];
    }

    /**
     * @param array<string, mixed>                                                                                   $input
     * @param array{routeDestinations: list<Destination>, destinationSnapshotSignature: string, canEditRoutes: bool} $routeContext
     *
     * @return array{list<int>|null, string, string, ?string, string} [выбранные индексы (null — все), режим, JSON, ошибка, подпись для следующего POST]
     */
    private function selectionForRender(array $input, array $routeContext): array
    {
        $currentSignature = $routeContext['destinationSnapshotSignature'];
        try {
            $selection = $this->mapper->destinationSelection($input);
        } catch (AppException $exception) {
            return [[], '', '[]', $exception->getMessage(), ''];
        }
        if (null === $selection) {
            return [null, 'all', '[]', null, $currentSignature];
        }
        if ($selection['signature'] !== $currentSignature) {
            return [[], '', '[]', 'Направления изменились. Выберите режим и направления заново.', ''];
        }

        $count = count($routeContext['routeDestinations']);
        $selected = match ($selection['mode']) {
            'all' => null,
            'include' => array_values(array_filter($selection['indexes'], static fn (int $index): bool => $index < $count)),
            'exclude' => 0 === $count ? [] : array_values(array_filter(range(0, $count - 1), static fn (int $index): bool => !in_array($index, $selection['indexes'], true))),
        };

        return [$selected, $selection['mode'], json_encode($selection['indexes']), null, $currentSignature];
    }

    /**
     * Подписанные снимки всех точек, действия с которыми видны на форме: отправление,
     * поездки и направления «Моих маршрутов». Интерфейс передаёт их при явном
     * сохранении точки, а недоказанное изменение существующей точки отклоняется.
     *
     * @param array<string, mixed> $input
     * @param list<Destination>    $routeDestinations
     *
     * @return array<string, string>
     */
    private function locationProofsForInput(array $input, array $routeDestinations): array
    {
        $context = LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId();
        $proofs = [];
        foreach (array_keys($this->locationIdsForInput($input, $routeDestinations)) as $id) {
            $location = $this->locations->actualize(Location::reference(Uuid::fromString($id)));
            if (null === $location->id) {
                continue;
            }
            $proofs[$id] = $this->locationSigner->sign($context, $location);
        }

        return $proofs;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<Destination>    $routeDestinations
     *
     * @return array<string, bool>
     */
    private function locationPermissionsForInput(array $input, array $routeDestinations): array
    {
        $permissions = [];
        foreach (array_keys($this->locationIdsForInput($input, $routeDestinations)) as $id) {
            $permissions[$id] = $this->locations->canEditReference(Location::reference(Uuid::fromString($id)));
        }

        return $permissions;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<Destination>    $routeDestinations
     *
     * @return array<string, true>
     */
    private function locationIdsForInput(array $input, array $routeDestinations): array
    {
        $ids = [];
        $initial = $input['initialLocation']['id'] ?? null;
        if (is_string($initial) && Uuid::isValid($initial)) {
            $ids[(string) Uuid::fromString($initial)] = true;
        }
        foreach (is_array($input['trips'] ?? null) ? $input['trips'] : [] as $row) {
            $id = is_array($row) && '1' === ($row['linked'] ?? '') ? ($row['locationId'] ?? null) : null;
            if (is_string($id) && Uuid::isValid($id)) {
                $ids[(string) Uuid::fromString($id)] = true;
            }
        }
        foreach ($routeDestinations as $destination) {
            if (null !== $destination->location->id) {
                $ids[(string) $destination->location->id] = true;
            }
        }

        return $ids;
    }

    private function actualDeparture(Waybill $waybill, ?RouteLog $previous): Location
    {
        $shown = $this->mapper->departureOf($waybill, $previous);
        if ($waybill->isLocked()) {
            // Утверждённый лист показывает собственный снимок и справочник не перечитывает.
            return $waybill->approvedDeparture() ?? $shown;
        }

        return $this->locations->actualize($shown);
    }

    /**
     * Подпись точек, которые пользователь видит на форме: отправление первой поездки,
     * направления «Моих маршрутов» и точки всех поездок листа.
     *
     * @param list<Destination> $routeDestinations
     */
    private function approvalReceipt(Waybill $waybill, ?RouteLog $predecessor, array $routeDestinations): string
    {
        $locations = [$this->actualDeparture($waybill, $predecessor)];
        foreach ($routeDestinations as $destination) {
            $locations[] = $destination->location;
        }
        foreach ($waybill->trips() as $trip) {
            $locations[] = $trip->destination->location;
        }

        return $this->locationSigner->sign('waybill-approve-v1|'.$this->access->currentUserId().'|'.$waybill->getId(), ...$locations);
    }

    /** @param array<string, mixed> $input */
    private function linkedTripLocationIds(array $input): StringCollection
    {
        $ids = [];
        $rows = $input['trips'] ?? [];
        if (!is_array($rows)) {
            return new StringCollection();
        }
        foreach ($rows as $row) {
            if (is_array($row) && '1' === ($row['linked'] ?? '') && is_string($row['locationId'] ?? null) && '' !== $row['locationId']) {
                $ids[] = $row['locationId'];
            }
        }

        return new StringCollection(...$ids);
    }

    /** @param array<string, mixed> $input */
    private function locationProofs(array $input): StringCollection
    {
        $proofs = [];
        $rows = $input['trips'] ?? [];
        if (!is_array($rows)) {
            return new StringCollection();
        }
        foreach ($rows as $row) {
            if (is_array($row) && '1' === ($row['linked'] ?? '') && is_string($row['locationProof'] ?? null) && '' !== $row['locationProof']) {
                $proofs[] = $row['locationProof'];
            }
        }

        return new StringCollection(...$proofs);
    }

    /** @param array<string, mixed> $input */
    private function postedInput(Request $request, array &$input, bool $creating = false): void
    {
        $keys = ['from', 'to', 'odometerEnd', 'fuelRemaining'];
        if ($request->request->has('number')) {
            $input['number'] = $request->request->getString('number');
        }
        array_push($keys, ...($creating ? ['initialOdometer', 'initialFuel'] : ['version']));
        $missing = false;
        foreach ($keys as $key) {
            if (!$request->request->has($key)) {
                $missing = true;
                continue;
            }
            $input[$key] = $request->request->getString($key);
        }
        $input['trips'] = [];
        foreach ($request->request->all('trips') as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные поездки.');
            }
            $trip = [];
            foreach ($this->mapper->blankTrip() as $key => $unused) {
                if (in_array($key, ['streetType', 'latitude', 'longitude'], true) && !array_key_exists($key, $row)) {
                    continue;
                }
                $value = $row[$key] ?? '';
                if (!is_string($value)) {
                    throw new AppException('Некорректные данные поездки.');
                }
                $trip[$key] = $value;
            }
            $input['trips'][] = $trip;
        }
        $input['refuelings'] = [];
        foreach ($request->request->all('refuelings') as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные заправки.');
            }
            $refueling = [];
            foreach ($this->mapper->blankRefueling() as $key => $unused) {
                $value = $row[$key] ?? '';
                if (!is_string($value)) {
                    throw new AppException('Некорректные данные заправки.');
                }
                $refueling[$key] = $value;
            }
            $input['refuelings'][] = $refueling;
        }
        $input['absences'] = [];
        foreach ($request->request->all('absences') as $row) {
            if (!is_array($row)) {
                throw new AppException('Некорректные данные периода без поездок.');
            }
            $absence = [];
            foreach ($this->mapper->blankAbsence() as $key => $unused) {
                $value = $row[$key] ?? '';
                if (!is_string($value)) {
                    throw new AppException('Некорректные данные периода без поездок.');
                }
                $absence[$key] = $value;
            }
            $input['absences'][] = $absence;
        }
        $posted = $request->request->all();
        foreach (['destinationSelectionSubmitted', 'destinationSelectionFormat', 'destinationSelectionMode', 'destinationSelection', 'destinationSnapshotSignature', 'destinationFallbackSnapshotSignature', 'destinationFallbackMode', 'destinationFallback'] as $key) {
            if (array_key_exists($key, $posted)) {
                $input[$key] = $posted[$key];
            }
        }
        $input['fillReceipt'] = $request->request->getString('fillReceipt');
        $input['locationsReceipt'] = $request->request->getString('locationsReceipt');
        if ($missing) {
            throw new AppException('Форма заполнена не полностью. Обновите страницу и повторите операцию.');
        }
        if ('1' !== $request->request->getString('tripsSubmitted')) {
            throw new AppException('Список поездок не был передан. Обновите страницу и повторите операцию.');
        }
        if ('1' !== $request->request->getString('refuelingsSubmitted')) {
            throw new AppException('Список заправок не был передан. Обновите страницу и повторите операцию.');
        }
        if ('1' !== $request->request->getString('absencesSubmitted')) {
            throw new AppException('Список периодов без поездок не был передан. Обновите страницу и повторите операцию.');
        }
        if ('1' === $request->request->getString('waybillFormStart')) {
            if ('1' !== $request->request->getString('waybillFormComplete')) {
                throw new AppException('Форма передана не полностью. Обновите страницу и повторите операцию.');
            }
        }
    }

    private function postedVersion(Request $request): int
    {
        $version = filter_var($request->request->getString('version'), FILTER_VALIDATE_INT);
        if (false === $version || $version < 1) {
            throw new AppException('Версия путевого листа не указана. Обновите страницу.');
        }

        return $version;
    }

    private function unavailableInput(Request $request, string $tokenId, \Throwable $exception): Response
    {
        if (!$request->isMethod('POST') || $exception instanceof AccessDeniedException || $exception instanceof AuthenticationException) {
            throw $exception;
        }
        $status = match (true) {
            $exception instanceof RequestExceptionInterface => Response::HTTP_BAD_REQUEST,
            $exception instanceof AppException => $exception->getCode(),
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            default => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
        if ($status >= 500) {
            $this->logger->error('Не удалось проверить доступ к путевому листу.', ['exception' => $exception]);
        }
        try {
            $this->checkToken($request, $tokenId);
        } catch (AppException|RequestExceptionInterface) {
            $status = Response::HTTP_FORBIDDEN;
        }
        $message = match ($status) {
            Response::HTTP_FORBIDDEN => 'Недостаточно прав для этого действия или сессия устарела.',
            Response::HTTP_NOT_FOUND => 'Путевой лист или автомобиль не найден.',
            default => 'Не удалось обработать путевой лист. Попробуйте ещё раз.',
        };

        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];
        $headers['Cache-Control'] = 'no-store';

        return $this->render('cabinet/waybill/sheet/unavailable.html.twig', [
            'message' => $message,
            'sections' => $this->mapper->submittedValues($request->request->all()),
        ], new Response(status: $status, headers: $headers));
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new AppException('Сессия устарела, попробуйте ещё раз.', Response::HTTP_FORBIDDEN);
        }
    }
}
