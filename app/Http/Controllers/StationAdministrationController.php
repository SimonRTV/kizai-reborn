<?php

namespace App\Http\Controllers;

use App\Actions\Stations\ArchiveStation;
use App\Actions\Stations\AssignStationManager;
use App\Actions\Stations\RestoreStation;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\MembershipRole;
use App\Http\Requests\Stations\AssignStationManagerRequest;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform oversight of every station for holders of `stations.administer` (no membership required).
 */
class StationAdministrationController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('administer', Station::class);

        $stations = Station::query()
            ->withCount([
                'users as members_count',
                'equipmentItems as equipment_count',
                'equipmentItems as items_in_custody_count' => fn (Builder $query) => $query->where('custody_status', '!=', EquipmentCustodyStatus::Available->value),
            ])
            ->with(['users' => fn ($query) => $query->wherePivot('role', MembershipRole::Manager->value)->orderBy('name')])
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->get();

        return Inertia::render('stations/Administration', [
            'stations' => $stations->map(fn (Station $station): array => $this->summary($station))->values(),
            'users' => User::query()
                ->whereNull('disabled_at')
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
                ->values(),
        ]);
    }

    public function assignManager(AssignStationManagerRequest $request, Station $station, AssignStationManager $assignStationManager): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $manager = $request->manager();
        $assignStationManager->handle($station, $actor, $manager);

        return $this->withSuccessToast(back(), "{$manager->name} est responsable de la station « {$station->name} ».");
    }

    public function archive(Request $request, Station $station, ArchiveStation $archiveStation): RedirectResponse
    {
        Gate::authorize('administer', Station::class);

        /** @var User $actor */
        $actor = $request->user();
        $archiveStation->handle($station, $actor);

        return $this->withSuccessToast(back(), "Station « {$station->name} » archivée.");
    }

    public function restore(Request $request, Station $station, RestoreStation $restoreStation): RedirectResponse
    {
        Gate::authorize('administer', Station::class);

        /** @var User $actor */
        $actor = $request->user();
        $restoreStation->handle($station, $actor);

        return $this->withSuccessToast(back(), "Station « {$station->name} » réactivée.");
    }

    /**
     * @return array{id: int, name: string, slug: string, timezone: string, status: 'active'|'managerless'|'archived', archived_at: string|null, created_at: string|null, members_count: int, managers_count: int, active_managers_count: int, equipment_count: int, items_in_custody_count: int, managers: list<array{id: int, name: string, email: string, is_disabled: bool}>}
     */
    private function summary(Station $station): array
    {
        $managers = $station->users;
        $activeManagersCount = $managers->filter(fn (User $manager): bool => $manager->isActive())->count();

        return [
            'id' => $station->id,
            'name' => $station->name,
            'slug' => $station->slug,
            'timezone' => $station->timezone,
            'status' => match (true) {
                $station->archived_at !== null => 'archived',
                $activeManagersCount === 0 => 'managerless',
                default => 'active',
            },
            'archived_at' => $station->archived_at?->toISOString(),
            'created_at' => $station->getAttribute('created_at')?->toISOString(),
            'members_count' => (int) $station->getAttribute('members_count'),
            'managers_count' => $managers->count(),
            'active_managers_count' => $activeManagersCount,
            'equipment_count' => (int) $station->getAttribute('equipment_count'),
            'items_in_custody_count' => (int) $station->getAttribute('items_in_custody_count'),
            'managers' => array_values($managers->map(fn (User $manager): array => [
                'id' => $manager->id,
                'name' => $manager->name,
                'email' => $manager->email,
                'is_disabled' => ! $manager->isActive(),
            ])->all()),
        ];
    }
}
