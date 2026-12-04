<?php

namespace App\Http\Controllers;

use App\Actions\Maintenance\CompleteMaintenancePlan;
use App\Actions\Maintenance\DeleteMaintenancePlan;
use App\Actions\Maintenance\SaveMaintenancePlan;
use App\Http\Requests\Operations\DestroyMaintenancePlanRequest;
use App\Http\Requests\Operations\StoreMaintenancePlanRequest;
use App\Http\Requests\Operations\UpdateMaintenancePlanRequest;
use App\Models\MaintenancePlan;
use Illuminate\Http\RedirectResponse;

class MaintenancePlanController extends Controller
{
    public function store(StoreMaintenancePlanRequest $request, SaveMaintenancePlan $save): RedirectResponse
    {
        $save->handle($this->currentStation($request), $request->user(), $request->payload());

        return $this->withSuccessToast(back(fallback: $this->plansUrl()), 'Plan d’entretien créé.');
    }

    public function update(UpdateMaintenancePlanRequest $request, MaintenancePlan $maintenancePlan, SaveMaintenancePlan $save): RedirectResponse
    {
        $save->handle($this->currentStation($request), $request->user(), $request->payload(), $maintenancePlan);

        return $this->withSuccessToast(back(fallback: $this->plansUrl()), 'Plan d’entretien mis à jour.');
    }

    public function destroy(DestroyMaintenancePlanRequest $request, MaintenancePlan $maintenancePlan, DeleteMaintenancePlan $delete): RedirectResponse
    {
        $delete->handle($maintenancePlan, $request->user());

        return $this->withSuccessToast(back(fallback: $this->plansUrl()), 'Plan d’entretien supprimé.');
    }

    /**
     * Mark a due plan without any open work order as done: its schedule moves forward and the confirmation is recorded.
     */
    public function complete(DestroyMaintenancePlanRequest $request, MaintenancePlan $maintenancePlan, CompleteMaintenancePlan $complete): RedirectResponse
    {
        $complete->handle($maintenancePlan, $request->user());

        return $this->withSuccessToast(back(fallback: $this->plansUrl()), 'Entretien marqué comme fait. Le plan est reprogrammé.');
    }

    private function plansUrl(): string
    {
        return route('maintenance.index', ['tab' => 'plans']);
    }
}
