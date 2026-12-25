<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetEditableLocation;

use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class GetEditableLocationQueryHandler implements QueryHandlerInterface
{
    public function __construct(private LocationRepositoryInterface $locations, private LocationAccessControl $access)
    {
    }

    public function __invoke(GetEditableLocationQuery $query): Location
    {
        $location = $this->locations->findOneById((string) $query->id)
            ?? throw new AppException('Точка маршрута не найдена.', Response::HTTP_NOT_FOUND);
        if (!$this->access->canEdit($location)) {
            throw new ForbiddenException();
        }

        return $location->snapshot();
    }
}
