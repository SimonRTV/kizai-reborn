<?php

namespace App\Http\Controllers;

use App\Actions\Equipment\StartEquipmentMaintenance;
use App\Http\Requests\Operations\StoreEquipmentMaintenanceRequest;
use App\Models\EquipmentItem;
use Illuminate\Http\RedirectResponse;

class EquipmentMaintenanceController extends Controller
{
    public function __invoke(
        StoreEquipmentMaintenanceRequest $request,
        EquipmentItem $equipmentItem,
        StartEquipmentMaintenance $startMaintenance,
    ): RedirectResponse {
        $issue = $startMaintenance->handle(
            $equipmentItem,
            $request->user(),
            $request->description(),
            $request->expectedBackOn(),
            $request->vendor(),
            $request->issueId(),
        );
        $affected = $issue->getRelation('affectedReservations')->count();

        return $this->withSuccessToast(
            back(fallback: route('equipment.show', $equipmentItem)),
            'Maintenance démarrée. Le matériel est maintenant indisponible.'.match (true) {
                $affected === 0 => '',
                $affected === 1 => ' 1 réservation à venir est impactée : ses responsables ont été prévenus.',
                default => " {$affected} réservations à venir sont impactées : leurs responsables ont été prévenus.",
            },
        );
    }
}
