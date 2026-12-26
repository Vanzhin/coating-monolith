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

    public function __construct(private readonly QueryBusInterface $queries, private readonly CommandBusInterface $commands, private readonly WaybillFormMapper $mapper, private readonly LocationFormMapper $locationMapper, private readonly TemplateRendering $rendering, private readonly string $waybillTemplatePath, private readonly LoggerInterface $logger, private readonly LocationSnapshotSigner $locationSigner, private readonly WaybillAccessControl $access, private readonly HmacFillReceiptSigner $receiptSigner, private readonly LocationCatalog $locations)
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
        $manualTrip = null;
        if ($request->isMethod('POST')) {
            try {
                $this->postedInput($request, $input, creating: true);
                $this->checkToken($request, 'waybill_new_'.$vehicleId);
                $manualTrip = $this->manualTripIndex($request, $input);
                if (null !== $manualTrip) {
                    // Только переключение формы, без сохранения листа и справочника.
                } elseif ('refresh_readings' === $request->request->getString('action')) {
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
        if ($request->isMethod('POST')) {
            $coordinatesProvided = null !== $manualTrip && (array_key_exists('latitude', $input['trips'][$manualTrip]) || array_key_exists('longitude', $input['trips'][$manualTrip]));
            $input = $this->hydrateTripsForCreation($input, $routes->routeSettings);
            if (null !== $manualTrip && null === $error) {
                $input = $this->switchTripToManual($input, $manualTrip, $coordinatesProvided);
            }
        }
        [$selectedIndexes, $selectionMode, $selectionJson, $selectionError] = $this->selectionForRender($input, $routeContext);
        $error = $this->formError($error, $selectionError);

        return $this->render('cabinet/waybill/sheet/form.html.twig', [
            'creating' => true,
            'locked' => false,
            'formTitle' => 'Новый путевой лист',
            'backUrl' => $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $vehicleId]),
            'tokenId' => 'waybill_new_'.$vehicleId,
            'input' => $input, 'error' => $error, 'timezone' => date_default_timezone_get(), 'settlementTypes' => SettlementType::cases(),
            'routeDestinations' => $routeContext['routeDestinations'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $this->locationProofsForInput($input, $routeContext['routeDestinations']),
            'locationPermissions' => $this->locationPermissionsForInput($input, $routeContext['routeDestinations']),
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->fillResultForRender($input, $vehicleId, null),
            'fillReceipt' => $input['fillReceipt'] ?? '',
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
            $this->commands->execute(new LockWaybillCommand($id, $this->postedVersion($request)));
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
        $manualTrip = null;
        if ($request->isMethod('POST')) {
            try {
                $this->postedInput($request, $input);
                $this->checkToken($request, 'waybill_edit_'.$id);
                $waybill->assertEditable();
                $manualTrip = $this->manualTripIndex($request, $input);
                if (null !== $manualTrip) {
                    // Только переключение формы, без сохранения листа и справочника.
                } elseif ('fill_route' === $request->request->getString('action')) {
                    $input = $this->withFilledRoute($this->mapper->updateCommand($waybill, $input), $input, $waybill->vehicleId(), $waybill->getId());
                } elseif ('approve' === $request->request->getString('action')) {
                    $this->commands->execute(new ApproveWaybillCommand($id, null, $this->mapper->updateCommand($waybill, $input)));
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
                $editData = $this->queries->execute(new GetWaybillForEditQuery($id, withPredecessor: true, locationIds: $this->linkedTripLocationIds($input)));
                $waybill = $editData->waybill;
                $locked = $waybill->isLocked();
                $formTitle = 'Путевой лист №'.$waybill->getNumber();
                $backUrl = $this->generateUrl('app_cabinet_waybill_sheet_list', ['vehicleId' => $waybill->vehicleId()]);
                $coordinatesProvided = null !== $manualTrip && (array_key_exists('latitude', $input['trips'][$manualTrip]) || array_key_exists('longitude', $input['trips'][$manualTrip]));
                $input = $this->mapper->hydrateLinkedTrips($input, $editData->locations);
                if (null !== $manualTrip && null === $error) {
                    $input = $this->switchTripToManual($input, $manualTrip, $coordinatesProvided);
                }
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
        [$selectedIndexes, $selectionMode, $selectionJson, $selectionError] = $this->selectionForRender($input, $routeContext);
        $error = $this->formError($error, $selectionError);

        return $this->render('cabinet/waybill/sheet/form.html.twig', [
            'creating' => false,
            'locked' => $locked,
            'waybill' => $waybill,
            'formTitle' => $formTitle,
            'backUrl' => $backUrl,
            'tokenId' => 'waybill_edit_'.$id,
            'input' => $input, 'error' => $error, 'timezone' => date_default_timezone_get(), 'settlementTypes' => SettlementType::cases(),
            'routeDestinations' => $routeContext['routeDestinations'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $this->locationProofsForInput($input, $routeContext['routeDestinations']),
            'locationPermissions' => $this->locationPermissionsForInput($input, $routeContext['routeDestinations']),
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->fillResultForRender($input, $waybill->vehicleId(), $waybill->getId()),
            'fillReceipt' => $input['fillReceipt'] ?? '',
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
            $selection['ids'] ?? [],
        ));
        if (!$result->isSuccessful()) {
            throw new AppException($result->error() ?? 'Не удалось заполнить маршрут.');
        }
        $route = $result->route();
        if (null === $route) {
            throw new \LogicException('Успешный результат заполнения не содержит маршрут.');
        }

        $input = $this->mapper->withRoute($input, $route);
        $index = 0;
        foreach ($route->logs() as $trip) {
            $location = $trip->destination->location;
            if (null !== $location->id && null === $input['trips'][$index]['locationProof']) {
                $input['trips'][$index]['locationProof'] = $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $location);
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
     * @return array{routeDestinations: list<Destination>, canEditRoutes: bool}
     */
    private function routeSelectionContext(?string $driverId, ?string $driverOwnerId, ?RouteSettings $settings): array
    {
        if (null === $driverId || null === $settings) {
            return ['routeDestinations' => [], 'canEditRoutes' => false];
        }

        return [
            'routeDestinations' => $settings->destinations(),
            'canEditRoutes' => $driverOwnerId === $this->access->currentUserId(),
        ];
    }

    /**
     * @param array<string, mixed>                                                                                   $input
     * @param array{routeDestinations: list<Destination>, canEditRoutes: bool} $routeContext
     *
     * @return array{list<string>|null, string, string, ?string} [выбранные ID (null — все), режим, JSON, ошибка]
     */
    private function selectionForRender(array $input, array $routeContext): array
    {
        try {
            $selection = $this->mapper->destinationSelection($input);
        } catch (AppException $exception) {
            return [[], '', '[]', $exception->getMessage()];
        }
        if (null === $selection) {
            return [null, 'all', '[]', null];
        }
        $ids = array_values(array_filter(array_map(
            static fn (Destination $destination): ?string => null === $destination->location->id ? null : (string) $destination->location->id,
            $routeContext['routeDestinations'],
        )));
        $selected = match ($selection['mode']) {
            'all' => null,
            'include' => array_values(array_intersect($ids, $selection['ids'])),
            'exclude' => array_values(array_diff($ids, $selection['ids'])),
        };

        return [$selected, $selection['mode'], json_encode($selection['ids']), null];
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
    private function manualTripIndex(Request $request, array $input): ?int
    {
        if (!$request->request->has('manualTrip')) {
            return null;
        }
        $index = $request->request->getString('manualTrip');
        if (!preg_match('/^(0|[1-9][0-9]*)$/D', $index) || !isset($input['trips'][(int) $index])) {
            throw new AppException('Некорректная поездка для ручного ввода адреса.');
        }

        return (int) $index;
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed> */
    private function switchTripToManual(array $input, int $index, bool $coordinatesProvided): array
    {
        $input['trips'][$index]['locationId'] = '';
        $input['trips'][$index]['linked'] = '0';
        $input['trips'][$index]['seenAddress'] = '';
        $input['trips'][$index]['locationProof'] = '';
        if (!$coordinatesProvided) {
            $input['trips'][$index]['latitude'] = '';
            $input['trips'][$index]['longitude'] = '';
        }

        return $input;
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed> */
    private function hydrateTripsForCreation(array $input, ?RouteSettings $settings): array
    {
        $visible = [];
        if (null !== $settings) {
            foreach ([$settings->base, ...array_map(static fn (Destination $destination): Location => $destination->location, $settings->destinations())] as $location) {
                if (null !== $location->id) {
                    $visible[(string) $location->id] = $this->locations->actualize($location);
                }
            }
        }
        foreach ($this->linkedTripLocationIds($input) as $id) {
            if (!Uuid::isValid($id) || isset($visible[$id])) {
                continue;
            }
            $reference = Location::reference(Uuid::fromString($id));
            if ($this->locations->canEditReference($reference)) {
                $visible[$id] = $this->locations->actualize($reference);
            }
        }

        return $this->mapper->hydrateLinkedTrips($input, $visible);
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
                if (in_array($key, ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'], true) && !array_key_exists($key, $row)) {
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
        foreach (['destinationSelectionSubmitted', 'destinationSelectionFormat', 'destinationSelectionMode', 'destinationSelection', 'destinationFallbackMode', 'destinationFallback'] as $key) {
            if (array_key_exists($key, $posted)) {
                $input[$key] = $posted[$key];
            }
        }
        $input['fillReceipt'] = $request->request->getString('fillReceipt');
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
