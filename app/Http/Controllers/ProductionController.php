<?php

namespace App\Http\Controllers;

use App\Actions\Productions\ArchiveProduction;
use App\Actions\Productions\ProductionManifest;
use App\Actions\Productions\RestoreProduction;
use App\Actions\Productions\SaveProduction;
use App\Enums\EquipmentIssueStatus;
use App\Enums\ProductionStatus;
use App\Http\Requests\Productions\IndexProductionRequest;
use App\Http\Requests\Productions\StoreProductionRequest;
use App\Http\Requests\Productions\UpdateProductionRequest;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class ProductionController extends Controller
{
    /** Statuses after which a production no longer runs, whatever its dates. */
    private const CLOSED_STATUSES = [ProductionStatus::Wrapped, ProductionStatus::Cancelled];

    public function index(IndexProductionRequest $request): Response
    {
        $station = $this->currentStation($request);
        $filters = $request->filters();
        $today = now($station->timezone)->toDateString();

        $productions = $this->inPeriod($station->productions(), $filters['period'], $today)
            ->when($filters['search'] !== null, function (Builder $query) use ($filters): void {
                $pattern = '%'.$filters['search'].'%';
                $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', $pattern)
                    ->orWhere('code', 'like', $pattern)
                    ->orWhere('client', 'like', $pattern)
                    ->orWhere('location_name', 'like', $pattern));
            })
            ->with('leadUser:id,name')
            ->withCount([
                'crew',
                'reservations' => fn (Builder $query) => $query->whereNotIn('status', ProductionManifest::EXCLUDED_STATUSES),
            ])
            ->when(
                in_array($filters['period'], ['finished', 'archived'], true),
                fn (Builder $query) => $query->orderByDesc('ends_on'),
                fn (Builder $query) => $query->orderBy('starts_on'),
            )
            ->orderBy('name')
            ->paginate(24)
            ->withQueryString();

        $productions->getCollection()->each(
            fn (Production $production) => $production->setAttribute('phase', $this->phase($production, $today)),
        );

        Head::title('Productions');

        return Inertia::render('productions/Index', [
            'productions' => $productions,
            'filters' => $filters,
            'counts' => collect(IndexProductionRequest::PERIODS)
                ->mapWithKeys(fn (string $period): array => [$period => $this->inPeriod($station->productions(), $period, $today)->count()])
                ->all(),
            'canCreate' => Gate::allows('create', Production::class),
        ]);
    }

    public function create(Request $request): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('create', Production::class);

        Head::title('Nouvelle production');

        return Inertia::render('productions/Form', [
            'members' => $this->members($station),
            'statuses' => $this->statuses(),
        ]);
    }

    public function store(StoreProductionRequest $request, SaveProduction $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $production = $save->handle($this->currentStation($request), $user, $request->payload());

        return $this->withSuccessToast(to_route('productions.show', $production), 'Production créée.');
    }

    public function show(Request $request, Production $production, ProductionManifest $manifest): Response
    {
        $station = $this->currentStation($request);
        abort_unless($production->station_id === $station->id, 404);
        Gate::authorize('view', $production);
        /** @var User $user */
        $user = $request->user();
        $production->setRelation('station', $station);
        $canViewValues = $user->can('viewFinancials', EquipmentItem::class);
        $seesWholeProduction = $manifest->seesWholeProduction($production, $user);
        // Same rule as ReservationPolicy::view (managers, people working on the production, or the requester
        // and responsible person), without asking the membership again for every row.
        $canViewReservations = $user->can('viewAny', Reservation::class);

        $reservations = $manifest->visibleReservations($production, $user)
            ->with([
                'responsibleUser:id,name',
                'items.equipmentItem.category:id,name',
                'vehicle.equipmentItem:id,asset_tag,name',
            ])
            ->orderBy('starts_at')
            ->get()
            ->each(fn (Reservation $reservation) => $reservation->setRelation('station', $station));
        $rows = $manifest->rows($manifest->submitted($reservations), $canViewValues);
        $equipmentIds = array_column($rows, 'id');

        Head::title($production->name);

        return Inertia::render('productions/Show', [
            'production' => $this->details($production, now($station->timezone)->toDateString()),
            'reservations' => $reservations->map(fn (Reservation $reservation): array => [
                'id' => $reservation->id,
                'title' => $reservation->title,
                'status' => $reservation->status->value,
                'starts_at' => $reservation->starts_at->toIso8601String(),
                'ends_at' => $reservation->ends_at->toIso8601String(),
                'destination' => $reservation->destination,
                'responsible_user' => $reservation->responsibleUser?->only(['id', 'name']),
                'items_count' => $reservation->items->count(),
                'can_view' => $canViewReservations && ($seesWholeProduction || $reservation->concerns($user)),
            ])->values(),
            // Only members who consult reservations are told that some of them concern other people.
            'hiddenReservationsCount' => $seesWholeProduction || ! $canViewReservations
                ? 0
                : max(0, $manifest->reservations($production)->count() - $reservations->count()),
            'manifest' => $rows,
            'totals' => $canViewValues
                ? [
                    ...$manifest->totals($rows),
                    'currency' => $station->currency,
                    'issue_cost_cents' => (int) $station->equipmentIssues()
                        ->whereIn('reservation_id', $reservations->modelKeys())
                        ->sum('cost_cents'),
                ]
                : null,
            'vehicles' => $this->vehicles($reservations),
            'openIssues' => $seesWholeProduction ? $this->openIssues($station, $equipmentIds, $user) : [],
            'permissions' => [
                'update' => $production->archived_at === null && $user->can('update', $production),
                'archive' => $production->archived_at === null && $user->can('archive', $production),
                'restore' => $production->archived_at !== null && $user->can('restore', $production),
                'createReservation' => $production->archived_at === null
                    && $production->status !== ProductionStatus::Cancelled
                    && $user->can('create', Reservation::class),
                'viewIssues' => $user->can('viewAny', EquipmentIssue::class),
            ],
            'timezone' => $station->timezone,
        ]);
    }

    public function edit(Request $request, Production $production): Response|RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($production->station_id === $station->id, 404);
        Gate::authorize('update', $production);

        if ($production->archived_at !== null) {
            return to_route('productions.show', $production);
        }

        $production->load('crew:id,name');

        Head::title('Modifier la production');

        return Inertia::render('productions/Form', [
            'members' => $this->members($station),
            'statuses' => $this->statuses(),
            'production' => [
                ...$production->only(['id', 'code', 'name', 'client', 'starts_on', 'ends_on', 'location_name', 'location_address', 'lead_user_id', 'notes']),
                'status' => $production->status->value,
                'starts_on' => $production->starts_on->toDateString(),
                'ends_on' => $production->ends_on->toDateString(),
                'crew' => $production->crew
                    ->sortBy('name')
                    ->map(fn (User $member): array => [
                        'user_id' => $member->id,
                        'role_label' => $member->getRelation('pivot')->getAttribute('role_label'),
                    ])
                    ->values(),
            ],
        ]);
    }

    public function update(UpdateProductionRequest $request, Production $production, SaveProduction $save): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($production->station_id === $station->id, 404);
        /** @var User $user */
        $user = $request->user();
        $save->handle($station, $user, $request->payload(), $production);

        return $this->withSuccessToast(to_route('productions.show', $production), 'Production mise à jour.');
    }

    /**
     * Archive the production: it stays readable with its reservations and manifest.
     */
    public function destroy(Request $request, Production $production, ArchiveProduction $archive): RedirectResponse
    {
        abort_unless($production->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('archive', $production);
        $archive->handle($production);

        return $this->withSuccessToast(to_route('productions.show', $production), 'Production archivée.');
    }

    public function restore(Request $request, Production $production, RestoreProduction $restore): RedirectResponse
    {
        abort_unless($production->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('restore', $production);
        $restore->handle($production);

        return $this->withSuccessToast(to_route('productions.show', $production), 'Production restaurée.');
    }

    /**
     * Restrict the productions to a list period. `open` is everything still ahead or running.
     *
     * @param  HasMany<Production, Station>  $query
     * @return HasMany<Production, Station>
     */
    private function inPeriod(HasMany $query, string $period, string $today): HasMany
    {
        if ($period === 'archived') {
            return $query->whereNotNull('archived_at');
        }

        $query->whereNull('archived_at');

        if ($period === 'finished') {
            return $query->where(fn (Builder $query) => $query
                ->whereIn('status', self::CLOSED_STATUSES)
                ->orWhereDate('ends_on', '<', $today));
        }

        $query->whereNotIn('status', self::CLOSED_STATUSES)->whereDate('ends_on', '>=', $today);

        return match ($period) {
            'upcoming' => $query->whereDate('starts_on', '>', $today),
            'current' => $query->whereDate('starts_on', '<=', $today),
            default => $query,
        };
    }

    /**
     * Where the production stands today: archived, finished, running or still ahead.
     */
    private function phase(Production $production, string $today): string
    {
        return match (true) {
            $production->archived_at !== null => 'archived',
            in_array($production->status, self::CLOSED_STATUSES, true), $production->ends_on->toDateString() < $today => 'finished',
            $production->starts_on->toDateString() <= $today => 'current',
            default => 'upcoming',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function details(Production $production, string $today): array
    {
        $production->load(['leadUser:id,name,email', 'createdBy:id,name', 'crew:id,name,email']);

        return [
            ...$production->only(['id', 'code', 'name', 'client', 'location_name', 'location_address', 'notes', 'created_by_id', 'lead_user_id']),
            'status' => $production->status->value,
            'phase' => $this->phase($production, $today),
            'starts_on' => $production->starts_on->toDateString(),
            'ends_on' => $production->ends_on->toDateString(),
            'archived_at' => $production->archived_at?->toIso8601String(),
            'lead_user' => $production->leadUser?->only(['id', 'name', 'email']),
            'created_by' => $production->createdBy?->only(['id', 'name']),
            'crew' => $production->crew
                ->sortBy('name')
                ->map(fn (User $member): array => [
                    ...$member->only(['id', 'name', 'email']),
                    'role_label' => $member->getRelation('pivot')->getAttribute('role_label'),
                ])
                ->values(),
        ];
    }

    /**
     * The vans booked for the production, once each, with the reservations that carry them.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return list<array{id: string, plate: string, asset_tag: string, name: string, reservation_ids: list<string>}>
     */
    private function vehicles(Collection $reservations): array
    {
        $vehicles = [];

        foreach ($reservations as $reservation) {
            $vehicle = $reservation->vehicle;

            if (! $vehicle instanceof Vehicle) {
                continue;
            }

            $vehicles[$vehicle->id] ??= [
                'id' => $vehicle->id,
                'plate' => $vehicle->plate,
                'asset_tag' => $vehicle->equipmentItem->asset_tag,
                'name' => $vehicle->equipmentItem->name,
                'reservation_ids' => [],
            ];
            $vehicles[$vehicle->id]['reservation_ids'][] = $reservation->id;
        }

        return array_values($vehicles);
    }

    /**
     * Open issues on the equipment of the manifest. Their description is only shared with users who may read the issue queue.
     *
     * @param  list<string>  $equipmentIds
     * @return list<array<string, mixed>>
     */
    private function openIssues(Station $station, array $equipmentIds, User $user): array
    {
        $canReadIssues = $user->can('viewAny', EquipmentIssue::class);

        return array_values($station->equipmentIssues()
            ->where('status', EquipmentIssueStatus::Open)
            ->whereIn('equipment_item_id', $equipmentIds)
            ->with('equipmentItem:id,asset_tag,name')
            ->oldest('opened_at')
            ->get()
            ->map(fn (EquipmentIssue $issue): array => [
                'id' => $issue->id,
                'type' => $issue->type->value,
                'opened_at' => $issue->opened_at->toIso8601String(),
                'expected_back_on' => $issue->expected_back_on?->toDateString(),
                'description' => $canReadIssues ? $issue->description : null,
                'equipment_item' => $issue->equipmentItem->only(['id', 'asset_tag', 'name']),
            ])
            ->all());
    }

    /**
     * Station members offered as lead and crew.
     *
     * @return list<array{id: int, name: string}>
     */
    private function members(Station $station): array
    {
        return array_values($station->users()
            ->orderBy('name')
            ->get(['users.id', 'users.name'])
            ->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])
            ->all());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statuses(): array
    {
        return array_map(
            fn (ProductionStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
            ProductionStatus::cases(),
        );
    }
}
