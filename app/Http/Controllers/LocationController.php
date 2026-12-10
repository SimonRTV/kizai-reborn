<?php

namespace App\Http\Controllers;

use App\Actions\Stations\BuildStationSettingsSections;
use App\Enums\LocationType;
use App\Http\Requests\Stations\StoreLocationRequest;
use App\Http\Requests\Stations\UpdateLocationRequest;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class LocationController extends Controller
{
    public function index(Request $request, BuildStationSettingsSections $sections): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('manageMembers', $station);
        Gate::authorize('create', Location::class);

        /** @var User $actor */
        $actor = $request->user();
        $kitCountsByLocation = $station->kits()
            ->whereNull('archived_at')
            ->whereNotNull('home_location_id')
            ->selectRaw('home_location_id, count(*) as kits_count')
            ->groupBy('home_location_id')
            ->pluck('kits_count', 'home_location_id');

        return Inertia::render('stations/Locations', [
            'station' => $station->only(['id', 'name']),
            'sections' => $sections->handle($actor),
            'locations' => $station->locations()->withCount('equipmentItems')->orderBy('name')->get()
                ->map(fn (Location $location): array => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'type' => $location->type->value,
                    'address' => $location->address,
                    'notes' => $location->notes,
                    'is_active' => $location->is_active,
                    'items_count' => (int) $location->getAttribute('equipment_items_count'),
                    'kits_count' => (int) ($kitCountsByLocation[$location->id] ?? 0),
                ])
                ->values(),
            'locationTypes' => collect(LocationType::cases())->map(fn (LocationType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ])->values(),
            'canViewEquipment' => $actor->can('viewAny', EquipmentItem::class),
        ]);
    }

    public function store(StoreLocationRequest $request): RedirectResponse
    {
        $this->currentStation($request)->locations()->create($request->validated());

        return $this->withSuccessToast(back(), 'Emplacement créé.');
    }

    public function update(UpdateLocationRequest $request, Location $location): RedirectResponse
    {
        abort_unless($location->station_id === $this->currentStation($request)->id, 404);
        $location->update($request->validated());

        return $this->withSuccessToast(back(), 'Emplacement mis à jour.');
    }
}
