<?php

namespace App\Actions\Reservations;

use App\Models\EquipmentItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * One row of the station planning (BuildPlanningTimeline) with what occupies it: the equipment it is made of,
 * and for a van or a production the reservations linked to it directly.
 *
 * @phpstan-import-type PlanningRow from BuildPlanningTimeline
 */
final readonly class PlanningResource
{
    /**
     * @param  PlanningRow  $row
     * @param  Collection<int, EquipmentItem>  $equipment
     * @param  bool  $prefixMaintenance  whether maintenance bars name the equipment (rows made of several items)
     * @param  string|null  $chassisId  on a van row, its chassis: the maintenance of any other (fitted) item does not keep the van at the depot
     */
    public function __construct(
        public array $row,
        public Collection $equipment,
        public bool $prefixMaintenance = false,
        public ?string $vehicleId = null,
        public ?string $productionId = null,
        public ?string $chassisId = null,
    ) {}
}
