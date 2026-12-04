<?php

namespace App\Http\Controllers;

use App\Actions\Stations\ArchiveStation;
use App\Actions\Stations\AssignStationOwner;
use App\Actions\Stations\RestoreStation;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\MembershipRole;
use App\Http\Requests\Stations\AssignStationOwnerRequest;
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
            ->with(['users' => fn ($query) => $query->wherePivot('role', MembershipRole::Owner->value)->orderBy('name')])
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

    public function assignOwner(AssignStationOwnerRequest $request, Station $station, AssignStationOwner $assignStationOwner): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $owner = $request->owner();
        $assignStationOwner->handle($station, $actor, $owner);

        return $this->withSuccessToast(back(), "{$owner->name} est propriétaire de la station « {$station->name} ».");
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
     * @return array{id: int, name: string, slug: string, timezone: string, status: 'active'|'ownerless'|'archived', archived_at: string|null, created_at: string|null, members_count: int, owners_count: int, active_owners_count: int, equipment_count: int, items_in_custody_count: int, owners: list<array{id: int, name: string, email: string, is_disabled: bool}>}
     */
    private function summary(Station $station): array
    {
        $owners = $station->users;
        $activeOwnersCount = $owners->filter(fn (User $owner): bool => $owner->isActive())->count();

        return [
            'id' => $station->id,
            'name' => $station->name,
            'slug' => $station->slug,
            'timezone' => $station->timezone,
            'status' => match (true) {
                $station->archived_at !== null => 'archived',
                $activeOwnersCount === 0 => 'ownerless',
                default => 'active',
            },
            'archived_at' => $station->archived_at?->toISOString(),
            'created_at' => $station->getAttribute('created_at')?->toISOString(),
            'members_count' => (int) $station->getAttribute('members_count'),
            'owners_count' => $owners->count(),
            'active_owners_count' => $activeOwnersCount,
            'equipment_count' => (int) $station->getAttribute('equipment_count'),
            'items_in_custody_count' => (int) $station->getAttribute('items_in_custody_count'),
            'owners' => array_values($owners->map(fn (User $owner): array => [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'is_disabled' => ! $owner->isActive(),
            ])->all()),
        ];
    }
}
