<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Location;

use App\Shared\Application\Command\CommandBusInterface;
use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Application\UseCase\Query\GetEditableLocation\GetEditableLocationQuery;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\LocationEditIntent;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class LocationEditPageController extends AbstractController
{
    private const string TOKEN = 'waybill_location_edit';

    public function __construct(
        private readonly QueryBusInterface $queries,
        private readonly CommandBusInterface $commands,
        private readonly LocationFormMapper $mapper,
        private readonly LocationSnapshotSigner $signer,
        private readonly LocationAccessControl $access,
    ) {
    }

    #[Route('/cabinet/waybill/locations/{id}/edit', name: 'app_cabinet_waybill_location_edit_page', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $uuid = Uuid::fromString($id);
        try {
            $current = $this->queries->execute(new GetEditableLocationQuery($uuid));
        } catch (AppException $exception) {
            if (!$request->isMethod('POST')) {
                throw $exception;
            }

            return $this->render('cabinet/waybill/location/edit_page.html.twig', [
                'id' => $id, 'data' => $request->request->all('location'), 'proof' => $request->request->getString('locationProof'),
                'originalToken' => $request->request->getString('originalToken'), 'error' => $exception->getMessage(), 'review' => null, 'settlementTypes' => SettlementType::cases(),
            ], new Response(status: $exception->getCode() ?: Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        \assert($current instanceof Location);
        $data = $this->mapper->present($current);
        $proof = $this->sign($current);
        $error = null;
        $review = null;
        $status = Response::HTTP_OK;
        $originalToken = $request->request->getString('originalToken');
        if (!$request->isMethod('POST')) {
            $originalToken = bin2hex(random_bytes(16));
            $request->getSession()->set('waybill_location_original.'.$originalToken, ['id' => $id, 'location' => $current, 'proof' => $proof]);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Недействительный CSRF-токен.');
            }
            $data = $request->request->all('location');
            $proof = $request->request->getString('locationProof');
            $reviewKey = null;
            $originalLocation = null;
            try {
                $original = $request->getSession()->get('waybill_location_original.'.$originalToken);
                if (!is_array($original) || ($original['id'] ?? null) !== $id || !(($original['location'] ?? null) instanceof Location) || !is_string($original['proof'] ?? null) || !hash_equals($original['proof'], $proof)) {
                    throw new AppException('Исходные данные устарели. Откройте точку заново и перенесите введённые значения.');
                }
                $originalLocation = $original['location'];
                $writeLocation = null;
                $writeProof = $proof;
                if ('confirm' === $request->request->getString('action')) {
                    $key = $request->request->getString('reviewToken');
                    $reviewKey = 'waybill_location_review.'.$key;
                    $reviewed = $request->getSession()->get($reviewKey);
                    if (!is_array($reviewed) || ($reviewed['id'] ?? null) !== $id || ($reviewed['originalToken'] ?? null) !== $originalToken || !is_array($reviewed['data'] ?? null) || !(($reviewed['location'] ?? null) instanceof Location) || !is_string($reviewed['proof'] ?? null)) {
                        throw new AppException('Подтверждение устарело. Проверьте введённые данные ещё раз.');
                    }
                    $data = $reviewed['data'];
                    $writeLocation = $reviewed['location'];
                    $writeProof = $reviewed['proof'];
                }
                $writeLocation ??= $this->mapper->fromArray($data);
                $this->commands->execute(new UpdateLocationCommand($uuid, $writeLocation, $writeProof, 'confirm' === $request->request->getString('action') ? true : (array_key_exists('latitude', $data) || array_key_exists('longitude', $data))));
                if (null !== $reviewKey) {
                    $request->getSession()->remove($reviewKey);
                }
                $request->getSession()->remove('waybill_location_original.'.$originalToken);
                $this->addFlash('success', 'Точка маршрута сохранена.');

                return $this->redirectToRoute('app_cabinet_waybill_location_edit_page', ['id' => $id]);
            } catch (AppException $exception) {
                $error = $exception->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                if ($exception instanceof LocationSnapshotConflictException) {
                    try {
                        $current = $this->queries->execute(new GetEditableLocationQuery($uuid));
                        \assert($current instanceof Location);
                        $input = $this->mapper->fromArray($data);
                        if (null !== $input->id && !$input->id->equals($uuid)) {
                            throw new AppException('Некорректный идентификатор точки маршрута.');
                        }
                        if (null === $originalLocation) {
                            throw new AppException('Исходные данные устарели. Откройте точку заново и перенесите введённые значения.');
                        }
                        $result = (new LocationEditIntent($originalLocation, $input))->applyTo($current)->validated();
                        $token = bin2hex(random_bytes(16));
                        $request->getSession()->set('waybill_location_review.'.$token, ['id' => $id, 'originalToken' => $originalToken, 'data' => $data, 'location' => $result, 'proof' => $this->sign($current)]);
                        $review = ['current' => $this->mapper->present($current), 'result' => $this->mapper->present($result), 'token' => $token];
                    } catch (AppException $accessException) {
                        $error = $accessException->getMessage();
                        $status = $accessException->getCode() ?: Response::HTTP_UNPROCESSABLE_ENTITY;
                    }
                }
            }
        }

        return $this->render('cabinet/waybill/location/edit_page.html.twig', [
            'id' => $id, 'data' => $data, 'proof' => $proof, 'originalToken' => $originalToken, 'error' => $error,
            'review' => $review, 'settlementTypes' => SettlementType::cases(),
        ], new Response(status: $status));
    }

    private function sign(Location $location): string
    {
        return $this->signer->sign(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $location);
    }
}
