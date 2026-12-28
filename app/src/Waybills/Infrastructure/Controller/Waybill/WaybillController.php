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
use App\Waybills\Application\UseCase\Command\FillWaybillRoute\FillWaybillRouteCommand;
use App\Waybills\Application\UseCase\Command\LockWaybill\LockWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Application\UseCase\Query\GetPagedWaybills\GetPagedWaybillsQuery;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes\GetWaybillDriverRoutesQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillForEdit\GetWaybillForEditQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillFormLocations\GetWaybillFormLocationsQuery;
use App\Waybills\Application\UseCase\Query\GetWaybillRenderData\GetWaybillRenderDataQuery;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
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

    public function __construct(private readonly QueryBusInterface $queries, private readonly CommandBusInterface $commands, private readonly WaybillFormMapper $mapper, private readonly LocationFormMapper $locationMapper, private readonly TemplateRendering $rendering, private readonly string $waybillTemplatePath, private readonly LoggerInterface $logger, private readonly LocationSnapshotSigner $locationSigner, private readonly WaybillAccessControl $access, private readonly HmacFillReceiptSigner $receiptSigner, private readonly LocationCatalog $locations, private readonly WaybillFormRecovery $recovery, private readonly WaybillFillReceiptView $receipts)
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

    #[Route('/{id}', name: 'app_cabinet_waybill_sheet_show', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function show(Request $request, string $id): Response
    {
        return $this->edit($request, $id);
    }

    #[Route('/{id}/approve', name: 'app_cabinet_waybill_sheet_approve', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function approve(Request $request, string $id): Response
    {
        try {
            $this->recovery->checkToken($request, 'waybill_approve_'.$id);
            $this->commands->execute(new LockWaybillCommand($id, $this->mapper->version($request->request->getString('version'))));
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
                return $this->recovery->unavailable($request, 'waybill_edit_'.$id, $exception);
            }
        }

        try {
            $routes = $this->queries->execute(new GetWaybillDriverRoutesQuery($waybill->vehicleId()));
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
            'waybill' => $waybill,
            'formTitle' => $formTitle,
            'backUrl' => $backUrl,
            'tokenId' => 'waybill_edit_'.$id,
            'input' => $input, 'error' => $error, 'timezone' => date_default_timezone_get(), 'settlementTypes' => SettlementType::cases(),
            'routeDestinations' => $routeContext['routeDestinations'],
            'canEditRoutes' => $routeContext['canEditRoutes'],
            'locationProofs' => $formLocations->proofs,
            'locationPermissions' => $formLocations->permissions,
            'selectedDestinationIndexes' => $selectedIndexes,
            'destinationSelectionMode' => $selectionMode,
            'destinationSelection' => $selectionJson,
            'fillUsedDestinations' => $this->receipts->forForm($input, $waybill->vehicleId(), $waybill->getId()),
            'fillReceipt' => $input['fillReceipt'] ?? '',
        ], new Response(status: $status));
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function withFilledRoute(UpdateWaybillCommand $command, array $input, string $vehicleId, ?string $waybillId = null): array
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
}
