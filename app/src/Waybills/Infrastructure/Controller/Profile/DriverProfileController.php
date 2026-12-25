<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Profile;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\DestinationChangeResult;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\Service\RouteSnapshotSigner;
use App\Waybills\Application\UseCase\Command\AddDriverDestination\AddDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\CreateDriverProfile\CreateDriverProfileCommand;
use App\Waybills\Application\UseCase\Command\DeleteDriverDestination\DeleteDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverDestination\UpdateDriverDestinationCommand;
use App\Waybills\Application\UseCase\Command\UpdateDriverProfile\UpdateDriverProfileCommand;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQuery;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQueryResult;
use App\Waybills\Application\UseCase\Query\GetPagedVehicles\GetPagedVehiclesQuery;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\VehicleFilter;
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
        private readonly RouteSnapshotSigner $signer,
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
            $vehicles = $this->queries->execute(new GetPagedVehiclesQuery(new VehicleFilter(pager: Pager::fromPage(1, 1)), currentDriverOnly: true));
            $vehicle = $vehicles->items[0] ?? null;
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
        $data = $this->withLocationProofs($this->mapper->fromProfile($profile), $profile);
        $snapshotSignature = null === $profile->id || null === $profile->routeSettings ? '' : $this->signer->sign($profile->id, $profile->routeSettings);
        $error = null;
        $status = Response::HTTP_OK;
        $canReviewConflict = false;
        $review = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('waybills_driver_profile', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
            }
            $data = $request->request->all();
            $snapshotSignature = $request->request->getString('snapshotSignature');
            $data['destinations'] ??= [];
            $action = $request->request->getString('action', 'save');
            if ('add' === $action) {
                $data['destinations'][] = ['location' => ['country' => Location::DEFAULT_COUNTRY], 'distance' => '', 'enterprise' => ''];
            } elseif (str_starts_with($action, 'remove:')) {
                unset($data['destinations'][substr($action, 7)]);
            } elseif ('review_conflict' === $action) {
                if (null === $profile->id || null === $profile->routeSettings) {
                    $error = 'Карточка водителя больше не найдена. Введённые данные остались в форме.';
                    $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                } else {
                    $reviewData = $this->withLocationProofs($this->mapper->fromProfile($profile), $profile);
                    $additionalLocations = $this->additionalReviewedLocations($data, $profile->routeSettings);
                    $proofs = $this->locationProofs($reviewData);
                    foreach ($additionalLocations as $location) {
                        $proofs[] = $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId(), $location);
                    }
                    $review = [
                        'settings' => $profile->routeSettings,
                        'base' => $this->locationMapper->present($profile->routeSettings->base),
                        'destinations' => array_map(fn (Destination $destination): array => ['location' => $this->locationMapper->present($destination->location), 'distance' => $destination->distance], $profile->routeSettings->destinations()),
                        'additionalValues' => array_map(fn (Location $location): array => $this->locationMapper->present($location), $additionalLocations),
                        'inputFingerprint' => $this->reviewInputFingerprint($data),
                        'signature' => $this->signer->sign($profile->id, $profile->routeSettings),
                        'additionalLocations' => $additionalLocations,
                        'proofs' => $proofs,
                    ];
                }
            } else {
                try {
                    if ('confirm_conflict' === $action && null === $profile->id) {
                        throw new AppException('Карточка водителя больше не найдена. Введённые данные остались в форме.');
                    }
                    if ('confirm_conflict' === $action && !hash_equals($request->request->getString('reviewInputFingerprint'), $this->reviewInputFingerprint($data))) {
                        throw new LocationSnapshotConflictException(message: 'Введённые данные изменились после просмотра. Проверьте их ещё раз.');
                    }
                    [$details, $route, $baseCoordinatesProvided, $destinationCoordinatesProvided] = $this->mapper->toDomain($data, $profile);
                    $locationProofs = $this->locationProofs($data);
                    if ('confirm_conflict' === $action) {
                        $snapshotSignature = $request->request->getString('reviewSignature');
                        $locationProofs = $this->reviewedLocationProofs($locationProofs, $request->request->all('reviewLocationProofs'));
                    }
                    $command = null === $profile->id
                        ? new CreateDriverProfileCommand($details, $route, $locationProofs, $baseCoordinatesProvided, $destinationCoordinatesProvided)
                        : new UpdateDriverProfileCommand(Uuid::fromString($profile->id), $details, $route, '' === $snapshotSignature ? null : $snapshotSignature, $locationProofs, $baseCoordinatesProvided, $destinationCoordinatesProvided);
                    $this->commands->execute($command);

                    return $this->redirectToRoute('app_cabinet_waybills_profile');
                } catch (\Exception $exception) {
                    $snapshotSignature = $request->request->getString('snapshotSignature');
                    $error = $exception->getMessage();
                    $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                    $canReviewConflict = $exception instanceof LocationSnapshotConflictException && null !== $profile->id;
                    if ($canReviewConflict && null !== $exception->currentLocation()) {
                        $error = 'Точка изменилась. Актуальная версия: '.$exception->currentLocation()->title().'. Проверьте маршруты перед повторным сохранением.';
                    }
                }
            }
        }

        return $this->render('cabinet/waybill/profile/form.html.twig', ['data' => $data, 'profile' => $profile, 'error' => $error, 'settlementTypes' => SettlementType::cases(), 'snapshotSignature' => $snapshotSignature, 'canReviewConflict' => $canReviewConflict, 'review' => $review, 'newBaseLocation' => null === $profile->id && !$request->isMethod('POST')], new Response(status: $status));
    }

    #[Route('/cabinet/waybills/profile/destinations', name: 'app_cabinet_waybills_profile_destination_list', methods: ['GET'])]
    public function listDestinations(Request $request): Response
    {
        return $this->routeFragment($this->selection($request, true), 'refresh', snapshot: $request->query->getString('snapshotSignature'));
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
        $signature = $request->request->getString('snapshotSignature');
        $locationProof = $request->request->getString('locationProof');
        $selection = $this->selection($request);
        $adding = '' === $index;
        if (!$async && 'review_destination' === $request->request->getString('action')) {
            return $this->destinationConflictPage($request, null, true, true);
        }
        try {
            if (false === $distance || $distance < 1) {
                throw new AppException('Укажите расстояние до базы целым числом больше нуля.');
            }
            $payload = $request->request->all();
            $destination = new Destination($this->locationMapper->fromArray($payload), $distance);
            $coordinatesProvided = $this->mapper->coordinatesProvided($payload);
            if ($adding) {
                $result = $this->commands->execute(new AddDriverDestinationCommand($destination, '' === $signature ? null : $signature, $locationProof, $coordinatesProvided, withTransitions: true));
                $this->addFlash('success', 'Точка добавлена в «Мои маршруты».');
            } else {
                if (!ctype_digit($index)) {
                    throw new AppException('Некорректный номер точки маршрута.');
                }
                $result = $this->commands->execute(new UpdateDriverDestinationCommand((int) $index, $destination, '' === $signature ? null : $signature, $locationProof, $coordinatesProvided, withTransitions: true));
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
                            $payload['signature'] = $this->signer->sign($profile->id, $profile->routeSettings);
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
            return $this->destinationConflictPage($request, $exception->getMessage(), false, $exception instanceof LocationSnapshotConflictException);
        }

        if ($async) {
            return $this->routeFragment(
                $selection,
                $adding ? 'add' : 'update',
                changedIndex: $adding ? -1 : (int) $index,
                waybillId: $request->request->getString('waybillId'),
                receipt: $request->request->getString('receipt'),
                transitions: $result instanceof DestinationChangeResult ? $result->transitions : [],
                resultSignature: $result instanceof DestinationChangeResult ? $result->signature : null,
            );
        }

        if (in_array($request->request->getString('action'), ['confirm_destination', 'save_destination'], true)) {
            return $this->redirectToRoute('app_cabinet_waybills_profile_edit');
        }

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
    }

    private function destinationConflictPage(Request $request, ?string $error, bool $review, bool $conflict): Response
    {
        $data = [];
        foreach (['id', 'country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance', 'index', 'locationProof', 'snapshotSignature', 'waybillId', 'receipt'] as $field) {
            if ($request->request->has($field)) {
                $data[$field] = $request->request->getString($field);
            }
        }
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        $settings = $profile->routeSettings;
        $destinations = [];
        $confirmation = null;
        if (null !== $profile->id && null !== $settings) {
            foreach ($settings->destinations() as $index => $destination) {
                $destinations[] = ['index' => $index, 'location' => $this->locationMapper->present($destination->location), 'distance' => $destination->distance];
            }
            if ($review) {
                try {
                    $adding = '' === ($data['index'] ?? '');
                    $selected = $request->request->getString('selectedIndex');
                    $current = null;
                    if (!$adding) {
                        if (!ctype_digit($selected) || !isset($settings->destinations()[(int) $selected])) {
                            throw new AppException('Выберите актуальную строку направления.');
                        }
                        $current = $settings->destinations()[(int) $selected];
                        if ('' !== ($data['id'] ?? '') && (string) $current->location->id !== $data['id']) {
                            throw new AppException('Выберите строку с той же точкой или вернитесь к форме профиля.');
                        }
                    }
                    $location = null;
                    if ('' !== ($data['id'] ?? '')) {
                        if (!Uuid::isValid($data['id'])) {
                            throw new AppException('Некорректный идентификатор точки маршрута.');
                        }
                        $id = Uuid::fromString($data['id']);
                        if (!$this->locations->canEditReference(Location::reference($id))) {
                            throw new AppException('Недостаточно прав для изменения точки.');
                        }
                        $location = $this->locations->actualizeForSelection($id);
                    }
                    $confirmation = [
                        'index' => $adding ? '' : $selected,
                        'signature' => $this->signer->sign($profile->id, $settings),
                        'proof' => null === $location ? '' : $this->locationSigner->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId(), $location),
                        'location' => null === $location ? null : $this->locationMapper->present($location),
                        'current' => null === $current ? null : ['location' => $this->locationMapper->present($current->location), 'distance' => $current->distance],
                    ];
                } catch (AppException $exception) {
                    $error = $exception->getMessage();
                }
            }
        } else {
            $error = 'Карточка водителя больше не найдена. Введённые данные показаны ниже.';
        }

        return $this->render('cabinet/waybill/profile/destination_conflict.html.twig', [
            'data' => $data, 'destinations' => $destinations, 'confirmation' => $confirmation, 'error' => $error, 'conflict' => $conflict,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/cabinet/waybills/profile/destinations/{index}', name: 'app_cabinet_waybills_profile_destination_delete', requirements: ['index' => '\d+'], methods: ['POST'])]
    public function deleteDestination(Request $request, int $index): Response
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
        }

        $async = $this->isAsync($request);
        $signature = $request->request->getString('snapshotSignature');
        $selection = $this->selection($request);
        try {
            $this->commands->execute(new DeleteDriverDestinationCommand($index, '' === $signature ? null : $signature));
            $this->addFlash('success', 'Точка удалена из «Моих маршрутов».');
        } catch (AppException $exception) {
            if ($async) {
                return $this->json(['message' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
        }

        if ($async) {
            return $this->routeFragment($selection, 'delete', $index);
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
        $signature = $request->request->getString('snapshotSignature');
        try {
            $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
            if (null === $profile->id || null === $profile->routeSettings) {
                throw new AppException('Сначала заполните карточку водителя.');
            }
            if ('' === $signature) {
                throw new AppException('Направления изменились. Обновите страницу и повторите операцию.');
            }
            $index = null;
            foreach ($profile->routeSettings->destinations() as $position => $destination) {
                if (null !== $destination->location->id && (string) $destination->location->id === $locationId) {
                    $index = $position;
                    break;
                }
            }
            if (null === $index) {
                throw new AppException('Точка не найдена в «Моих маршрутах».');
            }
            $this->commands->execute(new DeleteDriverDestinationCommand($index, $signature));
            $this->addFlash('success', 'Точка удалена из «Моих маршрутов».');
        } catch (AppException $exception) {
            if ($async) {
                return $this->json(['message' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
        }

        if ($async) {
            return $this->routeFragment($selection, 'delete', $index);
        }

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_cabinet_waybills_profile'));
    }

    private function isAsync(Request $request): bool
    {
        return '1' === $request->headers->get('X-Waybill-Async');
    }

    /** @return list<int> */
    private function selection(Request $request, bool $query = false): array
    {
        $selected = [];
        foreach (($query ? $request->query : $request->request)->all('selection') as $value) {
            if (is_string($value) && ctype_digit($value)) {
                $index = filter_var($value, FILTER_VALIDATE_INT);
                if (false !== $index && !in_array($index, $selected, true)) {
                    $selected[] = $index;
                }
            }
        }

        return $selected;
    }

    /**
     * @param list<int> $selection
     * @param array<string, array{Location, Location}> $transitions
     */
    private function routeFragment(
        array $selection,
        string $operation,
        ?int $index = null,
        ?string $snapshot = null,
        ?int $changedIndex = null,
        ?string $waybillId = null,
        ?string $receipt = null,
        array $transitions = [],
        ?string $resultSignature = null,
    ): Response {
        $profile = $this->queries->execute(new GetOwnDriverProfileQuery());
        if (null === $profile->id || null === $profile->routeSettings) {
            return $this->json(['message' => 'Сначала заполните карточку водителя.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $destinations = $profile->routeSettings->destinations();
        $signature = $this->signer->sign($profile->id, $profile->routeSettings);
        if ('refresh' === $operation && (null === $snapshot || !hash_equals($signature, $snapshot))) {
            $selection = [];
        }
        $newSelection = $this->mapSelection($selection, $operation, $index, count($destinations));
        [$selectionMode, $selectionJson] = $this->compactSelection($newSelection, count($destinations));
        $proofs = $this->locationProofsFor($destinations);
        $permissions = [];
        foreach ($destinations as $destination) {
            if (null !== $destination->location->id) {
                $permissions[(string) $destination->location->id] = $this->locations->canEditReference($destination->location);
            }
        }
        $html = $this->renderView('cabinet/waybill/sheet/_route_destinations.html.twig', [
            'routeDestinations' => $destinations,
            'locationProofs' => $proofs,
            'locationPermissions' => $permissions,
            'canEditRoutes' => true,
            'locked' => false,
            'destinationSnapshotSignature' => $signature,
        ]);
        $selectionHtml = $this->renderView('cabinet/waybill/sheet/_destination_selection_list.html.twig', [
            'routeDestinations' => $destinations,
            'selectedDestinationIndexes' => $newSelection,
        ]);

        $payload = [
            'html' => $html,
            'selectionHtml' => $selectionHtml,
            'signature' => $signature,
            'count' => count($destinations),
            'selectedCount' => count($newSelection),
            'selectionMode' => $selectionMode,
            'selectionJson' => $selectionJson,
        ];
        $changedLocation = null;
        $resultIsCurrent = null !== $resultSignature && hash_equals($resultSignature, $signature);
        if (null !== $changedIndex && $resultIsCurrent) {
            $resolvedIndex = -1 === $changedIndex ? count($destinations) - 1 : $changedIndex;
            $changedLocation = $destinations[$resolvedIndex]->location ?? null;
        }
        if (null !== $changedLocation) {
            $context = LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId();
            $payload['location'] = [
                ...$this->locationMapper->present($changedLocation),
                'canEdit' => $permissions[(string) $changedLocation->id] ?? false,
                'approvalProof' => $this->locationSigner->sign($context, $changedLocation),
            ];
        }
        if ($resultIsCurrent && [] !== $transitions && null !== $waybillId && '' !== $waybillId && Uuid::isValid($waybillId) && null !== $receipt && '' !== $receipt) {
            $refreshed = $receipt;
            foreach ($transitions as [$before, $after]) {
                $refreshed = $this->locationSigner->refreshTransition('waybill-approve-v1|'.$this->locationAccess->currentUserId().'|'.$waybillId, $refreshed, $before, $after);
                if (null === $refreshed) {
                    break;
                }
            }
            if (null !== $refreshed) {
                $payload['receipt'] = $refreshed;
            }
        }

        return $this->json($payload);
    }

    /** @param list<int> $selected
     *  @return array{string, string} [режим, JSON индексов] */
    private function compactSelection(array $selected, int $count): array
    {
        if (count($selected) === $count) {
            return ['all', '[]'];
        }
        if ([] === $selected) {
            return ['include', '[]'];
        }
        $excluded = array_values(array_filter(range(0, $count - 1), static fn (int $i): bool => !in_array($i, $selected, true)));
        if (count($selected) <= count($excluded)) {
            return ['include', json_encode($selected)];
        }

        return ['exclude', json_encode($excluded)];
    }

    /** @param list<int> $selection
     *  @return list<int> */
    private function mapSelection(array $selection, string $operation, ?int $index, int $newCount): array
    {
        $previousCount = match ($operation) {
            'add' => $newCount - 1,
            'delete' => $newCount + 1,
            default => $newCount,
        };
        $selection = array_values(array_filter($selection, static fn (int $selected): bool => $selected >= 0 && $selected < $previousCount));
        if ('add' === $operation) {
            return [...$selection, $newCount - 1];
        }
        if ('delete' === $operation) {
            $mapped = [];
            foreach ($selection as $selected) {
                if ($selected === $index) {
                    continue;
                }
                $mapped[] = $selected > $index ? $selected - 1 : $selected;
            }

            return $mapped;
        }

        return $selection;
    }

    /** @param array<string, mixed> $data
     *  @return list<string> */
    private function locationProofs(array $data): array
    {
        $proofs = [];
        $base = $data['base']['locationProof'] ?? null;
        if (is_string($base) && '' !== $base) {
            $proofs[] = $base;
        }
        foreach (is_array($data['destinations'] ?? null) ? $data['destinations'] : [] as $row) {
            $proof = is_array($row) ? ($row['location']['locationProof'] ?? null) : null;
            if (is_string($proof) && '' !== $proof) {
                $proofs[] = $proof;
            }
        }

        return $proofs;
    }

    /**
     * Сохраняет подписи выбранных вне профиля точек и заменяет только подписи
     * тех точек, актуальные данные которых пользователь явно просмотрел.
     *
     * @param list<string>        $original
     * @param array<mixed, mixed> $reviewed
     *
     * @return list<string>
     */
    private function reviewedLocationProofs(array $original, array $reviewed): array
    {
        $confirmed = [];
        foreach ($reviewed as $proof) {
            if (!is_string($proof)) {
                throw new LocationSnapshotConflictException();
            }
            $confirmed[] = $proof;
        }
        $reviewedIds = $this->locations->seenLocations(...$confirmed);
        $proofs = [];
        foreach ($original as $proof) {
            $ids = $this->locations->seenLocations($proof);
            if ([] === array_intersect_key($ids, $reviewedIds)) {
                $proofs[] = $proof;
            }
        }

        return [...$proofs, ...$confirmed];
    }

    /** @param array<string, mixed> $data */
    private function reviewInputFingerprint(array $data): string
    {
        unset($data['_token'], $data['action'], $data['reviewSignature'], $data['reviewLocationProofs'], $data['reviewInputFingerprint']);

        return hash('sha256', serialize($data));
    }

    /**
     * Выбранная в форме точка может ещё не входить в сохранённые маршруты.
     * Показываем и её текущие данные перед подтверждением, но только если она
     * доступна текущему пользователю для выбора.
     *
     * @param array<string, mixed> $data
     *
     * @return list<Location>
     */
    private function additionalReviewedLocations(array $data, RouteSettings $settings): array
    {
        $known = [];
        foreach ([$settings->base, ...array_map(static fn (Destination $destination): Location => $destination->location, $settings->destinations())] as $location) {
            if (null !== $location->id) {
                $known[(string) $location->id] = true;
            }
        }
        $fields = [$data['base'] ?? null];
        foreach (is_array($data['destinations'] ?? null) ? $data['destinations'] : [] as $row) {
            $fields[] = is_array($row) ? ($row['location'] ?? null) : null;
        }
        $additional = [];
        foreach ($fields as $field) {
            $id = is_array($field) ? ($field['id'] ?? null) : null;
            if (!is_string($id) || !Uuid::isValid($id)) {
                continue;
            }
            $uuid = Uuid::fromString($id);
            $key = (string) $uuid;
            if (isset($known[$key]) || !$this->locations->canEditReference(Location::reference($uuid))) {
                continue;
            }
            try {
                $additional[] = $this->locations->actualizeForSelection($uuid);
            } catch (AppException) {
                // Точка могла исчезнуть или стать недоступной во время просмотра.
                continue;
            }
            $known[$key] = true;
        }

        return $additional;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function withLocationProofs(array $data, GetOwnDriverProfileQueryResult $profile): array
    {
        $context = LocationSnapshotSigner::SELECTION_CONTEXT.$this->locationAccess->currentUserId();
        $base = is_array($data['base'] ?? null) ? $data['base'] : [];
        $base['locationProof'] = '';
        if (null !== $profile->routeSettings?->base->id) {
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
