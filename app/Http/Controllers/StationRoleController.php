<?php

namespace App\Http\Controllers;

use App\Actions\Stations\BuildStationSettingsSections;
use App\Actions\Stations\UpdateStationRoleCapabilities;
use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use App\Http\Requests\Stations\UpdateStationRolesRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the technicians and members of the active station may do, decided by its managers.
 */
class StationRoleController extends Controller
{
    public function edit(Request $request, BuildStationSettingsSections $sections): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('manageRoles', $station);

        /** @var User $actor */
        $actor = $request->user();
        $configurableRoles = UpdateStationRoleCapabilities::CONFIGURABLE_ROLES;

        return Inertia::render('stations/Roles', [
            'station' => $station->only(['id', 'name']),
            'sections' => $sections->handle($actor),
            'roles' => array_map(fn (MembershipRole $role): array => [
                'value' => $role->value,
                'label' => $role->label(),
                'configurable' => in_array($role, $configurableRoles, true),
            ], MembershipRole::cases()),
            'capabilities' => array_map(fn (StationCapability $capability): array => [
                'value' => $capability->value,
                'label' => $capability->label(),
                'description' => $capability->description(),
                'requires' => array_map(fn (StationCapability $required): string => $required->value, $capability->requires()),
                'default_roles' => array_map(fn (MembershipRole $role): string => $role->value, $capability->defaultRoles()),
            ], StationCapability::cases()),
            'granted' => collect($configurableRoles)->mapWithKeys(fn (MembershipRole $role): array => [
                $role->value => array_values(array_map(
                    fn (StationCapability $capability): string => $capability->value,
                    array_filter(StationCapability::cases(), fn (StationCapability $capability): bool => $station->allows($role, $capability)),
                )),
            ]),
        ]);
    }

    public function update(UpdateStationRolesRequest $request, UpdateStationRoleCapabilities $updateStationRoleCapabilities): RedirectResponse
    {
        $updateStationRoleCapabilities->handle($this->currentStation($request), $request->payload());

        return $this->withSuccessToast(back(), 'Droits des rôles mis à jour.');
    }
}
