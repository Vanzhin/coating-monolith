<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillFormLocations;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\WaybillFormLocationsDTO;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Query\GetVehicle\GetVehicleQuery;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Symfony\Component\Uid\Uuid;

final readonly class GetWaybillFormLocationsQueryHandler implements QueryHandlerInterface
{
    public function __construct(
        private QueryBusInterface $queries,
        private WaybillAccessControl $access,
        private LocationCatalog $catalog,
        private LocationSnapshotSigner $signer,
        private LocationViewDTOTransformer $transformer,
    ) {
    }

    public function __invoke(GetWaybillFormLocationsQuery $query): WaybillFormLocationsDTO
    {
        if ($query->forCreation) {
            $this->queries->execute(new GetVehicleQuery($query->id, forWaybillCreation: true, requireWaybillCreationAccess: true));
        } else {
            $this->queries->execute(new GetWaybillQuery($query->id, refreshVehicle: true));
        }
        $locations = [];
        $proofs = [];
        $permissions = [];
        $context = LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId();
        foreach ($query->locationIds as $id) {
            if (!Uuid::isValid($id)) {
                continue;
            }
            $id = (string) Uuid::fromString($id);
            if (isset($locations[$id])) {
                continue;
            }
            $reference = Location::reference(Uuid::fromString($id));
            $location = $this->catalog->actualize($reference);
            $locations[$id] = $this->transformer->fromLocation($location);
            $proofs[$id] = $this->signer->sign($context, $location);
            $permissions[$id] = $this->catalog->canEditReference($reference);
        }

        $settlementTypes = array_map(static fn (SettlementType $type): array => [
            'value' => $type->value, 'label' => $type->label(), 'abbreviation' => $type->abbreviation(),
        ], SettlementType::cases());

        return new WaybillFormLocationsDTO($locations, $proofs, $permissions, $settlementTypes);
    }
}
