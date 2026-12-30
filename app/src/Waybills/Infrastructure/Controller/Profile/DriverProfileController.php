<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Profile;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\WaybillDestinationDTO;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\ChangeDriverBase\ChangeDriverBaseCommand;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\DeleteDriverDestination\DeleteDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverDestination\UpdateDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommand;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQuery;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQueryResult;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Infrastructure\Mapper\DriverProfileFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class DriverProfileController extends AbstractController
{
    public function __construct(
        private readonly QueryBusInterface $queries,
        private readonly CommandBusInterface $commands,
        private readonly DriverProfileFormMapper $mapper,
        private readonly LocationFormMapper $locationMapper,
        private readonly LocationSnapshotSigner $locationSigner,
        private readonly LocationAccessControl $locationAccess,
        private readonly LocationCatalog $locations,
    ) {
    }

    #[Route('/cabinet/waybills/profile', name: 'app_cabinet_waybills_profile', methods: ['GET'])]
    public function show(): Response
    {
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        $vehicle = null;
        if (null !== $profile->id) {
            $vehicles = $this->queries->execute(new GetPagedVehiclesQuery(page: 1, limit: 1, currentDriverOnly: true));
            if (!$vehicles->isSuccess()) {
                throw new ForbiddenException($vehicles->getError()->message);
            }
            $vehicle = $vehicles->getBody()->items[0] ?? null;
        }

        return $this->render('cabinet/waybill/profile/show.html.twig', ['profile' => $profile, 'vehicle' => $vehicle]);
    }

    #[Route('/cabinet/waybills/profile/details', name: 'app_cabinet_waybills_profile_details', methods: ['GET'])]
    public function details(): Response
    {
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        if (null === $profile->id) {
            return $this->redirectToRoute('app_cabinet_waybills_profile');
        }

        return $this->render('cabinet/waybill/profile/details.html.twig', ['profile' => $profile]);
    }

    #[Route('/cabinet/waybills/profile/edit', name: 'app_cabinet_waybills_profile_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request): Response
    {
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        $tab = $request->query->getString('tab', 'driver');
        $tab = in_array($tab, ['driver', 'base', 'destinations'], true) ? $tab : 'driver';
        if (null === $profile->id && 'driver' !== $tab) {
            return $this->redirectToRoute('app_cabinet_waybills_profile_edit');
        }
        $data = $this->withLocationProofs($this->mapper->fromProfile($profile), $profile);
        $error = null;
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('waybills_driver_profile', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
            }
            $input = $request->request->all();
            $data = [...$data, ...$input];
            try {
                if ('driver' === $tab) {
                    $details = $this->mapper->driverDetails($data, $profile);
                    $submittedProfileId = $request->request->getString('profileId');
                    if ('' !== $submittedProfileId && !Uuid::isValid($submittedProfileId)) {
                        throw new AppException('Некорректный идентификатор карточки водителя.');
                    }
                    if ('' !== $submittedProfileId && $submittedProfileId !== $profile->id) {
                        throw new AppException('Карточка водителя больше не найдена. Введённые данные остались в форме.', Response::HTTP_NOT_FOUND);
                    }
                    $profileId = '' === $submittedProfileId ? $profile->id : $submittedProfileId;
                    $command = null === $profileId
                        ? new CreateDriverProfileCommand($details)
                        : new UpdateDriverProfileCommand(Uuid::fromString($profileId), $details);
                    $this->commands->execute($command);

                    return $this->redirectToRoute('app_cabinet_waybills_profile_edit', ['tab' => null === $profileId ? 'base' : 'driver']);
                }
                if ('base' === $tab) {
                    $this->commands->execute(new ChangeDriverBaseCommand($this->locationMapper->fromArray($data['base'] ?? [])));

                    return $this->redirectToRoute('app_cabinet_waybills_profile_edit', ['tab' => 'base']);
                }
            } catch (\Exception $exception) {
                $error = $exception->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
            $data = $this->restoreDisplayedLocations($data, $profile);
        }

        $destinations = $profile->routeSettings?->destinations() ?? [];

        return $this->render('cabinet/waybill/profile/form.html.twig', [
            'data' => $data,
            'profile' => $profile,
            'tab' => $tab,
            'error' => $error,
            'settlementTypes' => SettlementType::cases(),
            'editingBase' => null === $profile->routeSettings?->base || $request->query->getBoolean('change') || null !== $error,
            'locationPermissions' => $this->formLocationPermissions($data),
            'locationProofs' => $this->locationProofsFor($destinations),
            'routeDestinations' => array_map(fn (Destination $destination): WaybillDestinationDTO => new WaybillDestinationDTO(
                $this->locationMapper->view($destination->location), $destination->distance, $destination->enterprise,
            ), $destinations),
        ], new Response(status: $status));
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function restoreDisplayedLocations(array $data, GetOwnDriverProfileQueryResult $profile): array
    {
        $linked = [];
        if (null !== $profile->routeSettings) {
            foreach ($profile->routeSettings->locations() as $location) {
                if (null !== $location->id) {
                    $linked[(string) $location->id] = $location;
                }
            }
        }

        $restore = function (mixed $input) use ($linked): mixed {
            $id = is_array($input) ? ($input['id'] ?? null) : null;
            if (!is_string($id) || !Uuid::isValid($id)) {
                return $input;
            }
            $uuid = Uuid::fromString($id);
            try {
                $location = $linked[(string) $uuid] ?? $this->locations->actualizeForSelection($uuid);
            } catch (AppException) {
                return $input;
            }

            return [...$this->locationMapper->present($location), ...$input];
        };

        $data['base'] = $restore($data['base'] ?? []);
        if (is_array($data['destinations'] ?? null)) {
            foreach ($data['destinations'] as &$row) {
                if (is_array($row)) {
                    $row['location'] = $restore($row['location'] ?? []);
                }
            }
            unset($row);
        }

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, bool> */
    private function formLocationPermissions(array $data): array
    {
        $locations = [$data['base'] ?? []];
        foreach (is_array($data['destinations'] ?? null) ? $data['destinations'] : [] as $row) {
            $locations[] = is_array($row) ? ($row['location'] ?? []) : [];
        }
        $permissions = [];
        foreach ($locations as $location) {
            $id = is_array($location) ? ($location['id'] ?? null) : null;
            if (is_string($id) && Uuid::isValid($id) && !isset($permissions[$id])) {
                $permissions[$id] = $this->locations->canEditReference(Location::reference(Uuid::fromString($id)));
            }
        }

        return $permissions;
    }

    #[Route('/cabinet/waybills/profile/destinations', name: 'app_cabinet_waybills_profile_destination_list', methods: ['GET'])]
    public function listDestinations(Request $request): Response
    {
        return $this->routeFragment($this->selection($request, true));
    }

    #[Route('/cabinet/waybills/profile/destinations', name: 'app_cabinet_waybills_profile_destination_add', methods: ['POST'])]
    public function addDestination(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('waybills_route_destination', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
        }

        $async = $this->isAsync($request);
        $distance = filter_var($request->request->getString('distance'), FILTER_VALIDATE_INT);
        $index = $request->request->getString('index');
        $locationProof = $request->request->getString('locationProof');
        $selection = $this->selection($request);
        $adding = '' === $index;
        try {
            if (false === $distance || $distance < 1) {
                throw new AppException('Укажите расстояние до базы целым числом больше нуля.');
            }
            $payload = $request->request->all();
            $destination = new Destination($this->locationMapper->fromArray($payload), $distance);
            $coordinatesProvided = $this->mapper->coordinatesProvided($payload);
            if ($adding) {
                $this->commands->execute(new AddDriverDestinationCommand($destination, null, $locationProof, $coordinatesProvided));
                $this->addFlash('success', 'Точка добавлена в «Мои адреса».');
            } else {
                if (!ctype_digit($index)) {
                    throw new AppException('Некорректный номер точки маршрута.');
                }
                $originalId = $request->request->getString('originalLocationId');
                if (!Uuid::isValid($originalId)) {
                    throw new AppException('Укажите исходную точку направления.');
                }
                $this->commands->execute(new UpdateDriverDestinationCommand((int) $index, $destination, null, $locationProof, $coordinatesProvided, originalLocationId: Uuid::fromString($originalId)));
                $this->addFlash('success', 'Точка обновлена.');
            }
        } catch (AppException $exception) {
            if ($async) {
                $payload = ['message' => $exception->getMessage()];
                if ($exception instanceof LocationSnapshotConflictException && null !== $exception->currentLocation()) {
                    $payload['current'] = [
                        ...$this->locationMapper->present($exception->currentLocation()),
                        'approvalProof' => $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId(), $exception->currentLocation()),
                    ];
                    $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
                    if (null !== $profile->id && null !== $profile->routeSettings) {
                        $currentDestinations = $profile->routeSettings->destinations();
                        $currentDestination = ctype_digit($index) ? ($currentDestinations[(int) $index] ?? null) : null;
                        if ($adding || (null !== $currentDestination && $currentDestination->location->id?->equals($exception->currentLocation()->id))) {
                            if (null !== $currentDestination) {
                                $payload['current']['distance'] = $currentDestination->distance;
                            }
                        } else {
                            $payload['message'] = 'Состав направлений изменился. Обновите страницу и выберите нужное направление заново; сначала сохраните введённые данные.';
                        }
                    }
                }

                return $this->json($payload, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->destinationErrorPage($request, $exception->getMessage());
        }

        if ($async) {
            return $this->routeFragment($selection);
        }

        if (in_array($request->request->getString('action'), ['confirm_destination', 'save_destination'], true)) {
            return $this->redirectToRoute('app_cabinet_waybills_profile_edit', ['tab' => 'destinations']);
        }

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
    }

    private function destinationErrorPage(Request $request, string $error): Response
    {
        $data = [];
        foreach (['id', 'originalLocationId', 'country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance', 'index'] as $field) {
            if ($request->request->has($field)) {
                $data[$field] = $request->request->getString($field);
            }
        }

        return $this->render('cabinet/waybill/profile/destination_conflict.html.twig', [
            'data' => $data, 'error' => $error, 'settlementTypes' => SettlementType::cases(),
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/cabinet/waybills/profile/destinations/{index}', name: 'app_cabinet_waybills_profile_destination_delete', requirements: ['index' => '\d+'], methods: ['POST'])]
    public function deleteDestination(Request $request, int $index): Response
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
        }

        $async = $this->isAsync($request);
        $selection = $this->selection($request);
        try {
            $locationId = $request->request->getString('locationId');
            if (!Uuid::isValid($locationId)) {
                throw new AppException('Укажите точку направления.');
            }
            $this->commands->execute(new DeleteDriverDestinationCommand($index, null, Uuid::fromString($locationId)));
            $this->addFlash('success', 'Точка удалена из «Моих адресов».');
        } catch (AppException $exception) {
            if ($async) {
                return $this->json(['message' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
        }

        if ($async) {
            return $this->routeFragment($selection);
        }

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
    }

    #[Route('/cabinet/waybills/profile/destinations/by-location/{locationId}', name: 'app_cabinet_waybills_profile_destination_delete_by_location', requirements: ['locationId' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    public function deleteDestinationByLocation(Request $request, string $locationId): Response
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
        }

        $async = $this->isAsync($request);
        $selection = $this->selection($request);
        try {
            if (!Uuid::isValid($locationId)) {
                throw new AppException('Некорректный идентификатор точки маршрута.');
            }
            $this->commands->execute(new DeleteDriverDestinationCommand(0, null, Uuid::fromString($locationId)));
            $this->addFlash('success', 'Точка удалена из «Моих адресов».');
        } catch (AppException $exception) {
            if ($async) {
                return $this->json(['message' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
        }

        if ($async) {
            return $this->routeFragment($selection);
        }

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
    }

    private function isAsync(Request $request): bool
    {
        return '1' === $request->headers->get('X-Waybill-Async');
    }

    /** @return array{mode: string, ids: list<string>} */
    private function selection(Request $request, bool $query = false): array
    {
        $input = $query ? $request->query : $request->request;
        $mode = $input->getString('selectionMode', 'include');
        $mode = in_array($mode, ['all', 'include', 'exclude'], true) ? $mode : 'include';
        $values = json_decode($input->getString('selectionJson', '[]'), true);
        $selected = [];
        foreach (is_array($values) ? $values : [] as $value) {
            if (is_string($value) && Uuid::isValid($value)) {
                $id = (string) Uuid::fromString($value);
                if (!in_array($id, $selected, true)) {
                    $selected[] = $id;
                }
            }
        }

        return ['mode' => $mode, 'ids' => $selected];
    }

    /**
     * @param array{mode: string, ids: list<string>} $selection
     */
    private function routeFragment(array $selection): Response
    {
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        if (null === $profile->id || null === $profile->routeSettings) {
            return $this->json(['message' => 'Сначала заполните карточку водителя.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $destinations = $profile->routeSettings->destinations();
        $ids = array_map(static fn (Destination $destination): string => (string) $destination->location->id, $destinations);
        $newSelection = array_values(array_filter($ids, static function (string $id) use ($ids, $selection): bool {
            if ('' === $id || 1 !== count(array_keys($ids, $id, true))) {
                return false;
            }
            $selected = in_array($id, $selection['ids'], true);

            return match ($selection['mode']) {
                'all' => true,
                'exclude' => !$selected,
                default => $selected,
            };
        }));
        $selectionMode = 'include';
        $selectionJson = json_encode($newSelection, JSON_THROW_ON_ERROR);
        $proofs = $this->locationProofsFor($destinations);
        $permissions = [];
        foreach ($destinations as $destination) {
            if (null !== $destination->location->id) {
                $permissions[(string) $destination->location->id] = $this->locations->canEditReference($destination->location);
            }
        }
        $destinationViews = array_map(fn (Destination $destination): WaybillDestinationDTO => new WaybillDestinationDTO(
            $this->locationMapper->view($destination->location), $destination->distance, $destination->enterprise,
        ), $destinations);
        $html = $this->renderView('cabinet/waybill/sheet/_route_destinations.html.twig', [
            'routeDestinations' => $destinationViews,
            'locationProofs' => $proofs,
            'locationPermissions' => $permissions,
            'canEditRoutes' => true,
            'locked' => false,
        ]);
        $selectionHtml = $this->renderView('cabinet/waybill/sheet/_destination_selection_list.html.twig', [
            'routeDestinations' => $destinationViews,
            'selectedDestinationIndexes' => 'all' === $selection['mode'] ? null : $newSelection,
        ]);

        $payload = [
            'html' => $html,
            'selectionHtml' => $selectionHtml,
            'count' => count($destinations),
            'selectedCount' => count($newSelection),
            'selectionMode' => $selectionMode,
            'selectionJson' => $selectionJson,
        ];

        return $this->json($payload);
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function withLocationProofs(array $data, GetOwnDriverProfileQueryResult $profile): array
    {
        $context = LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId();
        $base = is_array($data['base'] ?? null) ? $data['base'] : [];
        $base['locationProof'] = '';
        if (null !== $profile->routeSettings?->base?->id) {
            $base['locationProof'] = $this->locationSigner->sign($context, $profile->routeSettings->base);
        }
        $data['base'] = $base;
        $destinations = $profile->routeSettings?->destinations() ?? [];
        $rows = is_array($data['destinations'] ?? null) ? $data['destinations'] : [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                $row = [];
            }
            $location = is_array($row['location'] ?? null) ? $row['location'] : [];
            $location['locationProof'] = '';
            $destination = $destinations[$index] ?? null;
            if (null !== $destination?->location->id) {
                $location['locationProof'] = $this->locationSigner->sign($context, $destination->location);
            }
            $row['location'] = $location;
            $rows[$index] = $row;
        }
        $data['destinations'] = $rows;

        return $data;
    }

    /** @param list<Destination> $destinations
     *  @return array<string, string> */
    private function locationProofsFor(array $destinations): array
    {
        $proofs = [];
        foreach ($destinations as $destination) {
            if (null === $destination->location->id) {
                continue;
            }
            $proofs[(string) $destination->location->id] = $this->locationSigner->sign(
                LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId(),
                $destination->location,
            );
        }

        return $proofs;
    }
}
