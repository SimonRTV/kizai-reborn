<?php

namespace App\Http\Controllers;

use App\Actions\ConditionReports\SerializeConditionReports;
use App\Actions\Productions\SelectableProductions;
use App\Actions\Reservations\CancelReservation;
use App\Actions\Reservations\ReservationConflictService;
use App\Actions\Reservations\SaveReservation;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\HandoffMode;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Reservations\CancelReservationRequest;
use App\Http\Requests\Reservations\IndexReservationRequest;
use App\Http\Requests\Reservations\StoreReservationRequest;
use App\Http\Requests\Reservations\UpdateReservationRequest;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class ReservationController extends Controller
{
    public function __construct(private SelectableProductions $productions) {}

    /**
     * Planning: the whole visible month grid in calendar mode, a paginated work list in list mode.
     *
     * A member may open the station scope of the calendar read-only: the reservations of other people only
     * keep their period, status and responsible person (`can_view_details` = false), as in conflict summaries,
     * except those of the productions the member works on, which ReservationPolicy::view lets them open.
     * The `handover` and `inspection` queues follow the line statuses, so partially handed-over or returned
     * reservations are listed too, and `overdue` / `due_today` only keep reservations with equipment still
     * issued, a reported return waiting for inspection being no longer out (same rules as the dashboard).
     */
    public function index(IndexReservationRequest $request): Response
    {
        $station = $this->currentStation($request);
        /** @var User $user */
        $user = $request->user();
        $canManage = $user->canInStation($station, StationCapability::OperateDesk);
        $filters = $request->filters($station, $user);
        $view = $filters['view'];
        $status = $filters['status'];
        $attention = $filters['attention'];
        $month = $filters['month'];
        [$startsAt, $endsAt] = $this->calendarGridRange($month, $station);
        $todayStart = now($station->timezone)->startOfDay()->utc();
        $todayEnd = now($station->timezone)->endOfDay()->utc();
        $openCustodyStatuses = [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending];

        $query = $station->reservations()
            ->when($filters['scope'] === 'mine', fn (Builder $query) => $query->concerning($user))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($filters['responsible'] !== null, fn (Builder $query) => $query->where('responsible_user_id', $filters['responsible']))
            ->when($filters['production'] !== null, fn (Builder $query) => $query->where('production_id', $filters['production']))
            ->when($attention === 'overdue', fn (Builder $query) => $query
                ->whereIn('status', $openCustodyStatuses)
                ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::Issued))
                ->where('ends_at', '<', now()))
            ->when($attention === 'due_today', fn (Builder $query) => $query
                ->whereIn('status', $openCustodyStatuses)
                ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::Issued))
                ->whereBetween('ends_at', [$todayStart, $todayEnd]))
            ->when($attention === 'handover', fn (Builder $query) => $query->awaitingHandover())
            ->when($attention === 'inspection', fn (Builder $query) => $query
                ->whereIn('status', $openCustodyStatuses)
                ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::ReturnReported)))
            ->when($view === 'calendar', fn (Builder $query) => $query
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt))
            ->with(['responsibleUser:id,name', 'production:id,code,name', 'vehicle:id,plate', 'items.equipmentItem:id,asset_tag,name'])
            ->when(
                $view === 'list' && $attention === 'handover',
                fn (Builder $query) => $query->oldest('starts_at'),
                fn (Builder $query) => $query->when(
                    $view === 'list' && ($attention !== null || in_array($status, [ReservationStatus::Requested, ReservationStatus::Approved, ReservationStatus::CheckedOut, ReservationStatus::ReturnPending], true)),
                    fn (Builder $query) => $query->oldest('ends_at'),
                    fn (Builder $query) => $query->latest('starts_at'),
                ),
            );

        if ($view === 'list') {
            $reservations = $query->paginate(50)->withQueryString();
            $this->withoutEquipmentImages(new Collection($reservations->items()));
        } else {
            $calendarReservations = $query->get();
            $this->withoutEquipmentImages($calendarReservations);
            $followedProductions = $canManage ? [] : $this->followedProductionIds($station, $user);
            $reservations = $calendarReservations->map(fn (Reservation $reservation): Reservation|array => $canManage
                || $reservation->concerns($user)
                || isset($followedProductions[(string) $reservation->production_id])
                ? $reservation->setAttribute('can_view_details', true)
                : $this->anonymised($reservation));
        }

        Head::title('Réservations');

        return Inertia::render('reservations/Index', [
            'month' => $month,
            'timezone' => $station->timezone,
            'reservations' => $reservations,
            'filters' => [
                'view' => $view,
                'status' => $status?->value,
                'scope' => $filters['scope'],
                'attention' => $attention,
                'responsible' => $filters['responsible'],
                'production' => $filters['production'],
            ],
            'productions' => Gate::allows('viewAny', Production::class)
                ? array_map(
                    fn (array $production): array => ['id' => $production['id'], 'code' => $production['code'], 'name' => $production['name']],
                    $this->productions->options($station, $filters['production']),
                )
                : [],
            'responsiblePeople' => $canManage
                ? $station->users()->orderBy('name')->get(['users.id', 'users.name'])->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name])
                : [['id' => $user->id, 'name' => $user->name]],
            'canManage' => $canManage,
            'canApprove' => $user->canInStation($station, StationCapability::ManageReservations),
        ]);
    }

    /**
     * Booking form; `?copy=` repeats an existing reservation (and keeps its production), `?production=` books
     * for a production, `?vehicle=`, `?equipment=` and `?kit=` preselect what the planning was clicked on,
     * `starts_at`/`ends_at` prefill the period.
     */
    public function create(Request $request): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('create', Reservation::class);
        /** @var User $user */
        $user = $request->user();
        $copySource = null;

        if ($request->filled('copy')) {
            $copySource = $station->reservations()
                ->with($this->formItemRelations())
                ->findOrFail($request->string('copy')->toString());
            Gate::authorize('repeat', $copySource);
            $this->hideAttachments($copySource);
        }

        $productionId = $request->filled('production')
            ? $request->query('production')
            : $copySource?->production_id;
        $production = is_string($productionId) && Str::isUlid($productionId) && Gate::allows('viewAny', Production::class)
            ? $this->productions->find($station, $productionId)
            : null;

        Head::title('Planifier une réservation');

        return Inertia::render('reservations/Form', [
            ...$this->formOptions($station, $user),
            'copySource' => $copySource,
            'defaults' => [
                'equipment_items' => $copySource === null ? $this->prefilledEquipment($station, $request) : [],
                'kits' => $copySource === null ? $this->prefilledKits($station, $request) : [],
                'production_id' => $production?->id,
                'vehicle_id' => $request->filled('vehicle') && $user->can('viewAny', Vehicle::class)
                    ? $station->vehicles()->whereNull('archived_at')->whereKey($request->string('vehicle')->toString())->value('id')
                    : null,
                'starts_at' => $request->filled('starts_at') ? $request->string('starts_at')->toString() : null,
                'ends_at' => $request->filled('ends_at') ? $request->string('ends_at')->toString() : null,
                'responsible_user_id' => $copySource instanceof Reservation
                    ? $copySource->responsible_user_id
                    : $user->id,
                'handoff_mode' => $copySource instanceof Reservation
                    ? $copySource->handoff_mode->value
                    : ($user->canSelfServiceFor($station)
                        ? HandoffMode::SelfService->value
                        : HandoffMode::Manager->value),
            ],
        ]);
    }

    public function store(StoreReservationRequest $request, SaveReservation $save, VehicleLoadoutAvailability $loadouts): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $reservation = $save->handle($this->currentStation($request), $user, $request->payload());

        return $this->withReservationToast(to_route('reservations.show', $reservation), 'Réservation enregistrée.', $loadouts->note($loadouts->forReservation($reservation)));
    }

    public function show(Request $request, Reservation $reservation, ReservationConflictService $conflicts, VehicleLoadoutAvailability $loadouts): Response
    {
        $station = $this->currentStation($request);
        abort_unless($reservation->station_id === $station->id, 404);
        Gate::authorize('view', $reservation);
        /** @var User $user */
        $user = $request->user();

        $reservation->load([
            'requestedBy:id,name,email',
            'responsibleUser:id,name,email',
            'approvedBy:id,name',
            'production:id,station_id,code,name,status,archived_at',
            'vehicle:id,station_id,equipment_item_id,plate',
            'vehicle.equipmentItem:id,asset_tag,name',
            'items.equipmentItem.category',
            'items.equipmentItem.currentLocation',
            'items.equipmentItem.attachments',
            'items.equipmentItem.vehicle:id,equipment_item_id,plate,odometer_km',
            'items.sourceKit:id,name,is_indivisible',
            'items.preparedBy:id,name',
        ]);
        $canManage = $user->canInStation($station, StationCapability::ManageReservations);
        $replacementValues = $reservation->items->map(fn (ReservationItem $item): ?int => $item->equipmentItem->replacement_value_cents);
        $this->hideAttachments($reservation);
        $reservation->items->each(fn (ReservationItem $item) => $item->sourceKit?->withoutAppends());
        $reservation->vehicle?->equipmentItem?->withoutAppends();
        $reservation->setAttribute('potential_conflicts', $conflicts->summariesFor($reservation, $user)->values()->all());
        $reservation->setAttribute('left_out_fitted_items', $loadouts->forReservation($reservation));
        $reservation->setAttribute('fitted_items_available_again', array_map(
            fn (array $item): array => array_intersect_key($item, array_flip(['equipment_item_id', 'asset_tag', 'name', 'vehicle_plate'])),
            $loadouts->availableAgain($reservation),
        ));
        $leftBehind = $loadouts->linesLeftBehindAtHandover(
            $reservation,
            $reservation->items->where('status', ReservationItemStatus::Reserved)->pluck('id')->all(),
        );
        $reservation->items->each(function (ReservationItem $item) use ($leftBehind, $loadouts): void {
            $item->setAttribute('left_behind_reason', isset($leftBehind[$item->id]) ? $loadouts->notIssuedReason($leftBehind[$item->id]) : null);
            $item->setAttribute('left_behind_label', isset($leftBehind[$item->id]) ? $loadouts->reasonLabel($leftBehind[$item->id]) : null);
        });
        $reservation->setAttribute('condition_reports', app(SerializeConditionReports::class)->handle(
            $reservation->conditionReports()->with(['actor:id,name', 'location:id,name', 'equipmentItem:id,asset_tag,name', 'attachments'])->get(),
        ));

        Head::title($reservation->title);

        return Inertia::render('reservations/Show', [
            'reservation' => $reservation,
            'returnEquipmentId' => is_string($request->query('return_item')) ? $request->query('return_item') : null,
            'locations' => $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'permissions' => [
                'update' => $user->can('update', $reservation),
                'cancel' => $user->can('cancel', $reservation),
                'approve' => $user->can('approve', $reservation),
                'checkout' => $user->can('checkout', $reservation),
                'pack' => $user->can('pack', $reservation),
                'return' => $user->can('returnEquipment', $reservation),
                'acceptReturn' => $user->can('acceptReturn', $reservation),
                'repeat' => $user->can('repeat', $reservation),
                'extend' => $user->can('extend', $reservation),
                'overrideConflicts' => $canManage,
                'viewProduction' => $reservation->production !== null && $user->can('view', $reservation->production),
                'viewVehicle' => $reservation->vehicle !== null && $user->can('view', $reservation->vehicle),
            ],
            'totals' => $user->can('viewFinancials', EquipmentItem::class)
                ? [
                    'replacement_value_cents' => (int) $replacementValues->filter()->sum(),
                    'without_value' => $replacementValues->filter(fn (?int $value): bool => $value === null)->count(),
                    'currency' => $station->currency,
                ]
                : null,
            'timezone' => $station->timezone,
        ]);
    }

    public function edit(Request $request, Reservation $reservation): Response
    {
        $station = $this->currentStation($request);
        abort_unless($reservation->station_id === $station->id, 404);
        Gate::authorize('update', $reservation);
        /** @var User $user */
        $user = $request->user();

        $reservation->load($this->formItemRelations());
        $this->hideAttachments($reservation);

        Head::title('Modifier la réservation');

        return Inertia::render('reservations/Form', [
            ...$this->formOptions($station, $user, $reservation->production_id, $reservation->vehicle_id),
            'reservation' => $reservation,
        ]);
    }

    public function update(UpdateReservationRequest $request, Reservation $reservation, SaveReservation $save, VehicleLoadoutAvailability $loadouts): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);
        /** @var User $user */
        $user = $request->user();
        $saved = $save->handle($reservation->station, $user, $request->payload(), $reservation);

        return $this->withReservationToast(to_route('reservations.show', $reservation), 'Réservation mise à jour.', $loadouts->note($loadouts->forReservation($saved)));
    }

    /**
     * Cancel the reservation (with a reason); its history stays in the ledger.
     */
    public function destroy(CancelReservationRequest $request, Reservation $reservation, CancelReservation $cancel): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);
        /** @var User $user */
        $user = $request->user();
        $cancel->handle($reservation, $user, $request->reason());

        return $this->withSuccessToast(to_route('reservations.index'), 'Réservation annulée.');
    }

    /**
     * Productions the member works on (creator, lead or crew): ReservationPolicy::view lets them open every
     * reservation of these productions, so the calendar keeps their details.
     *
     * @return array<string, true>
     */
    private function followedProductionIds(Station $station, User $user): array
    {
        $ids = $station->productions()
            ->where(fn (Builder $query) => $query
                ->where('created_by_id', $user->id)
                ->orWhere('lead_user_id', $user->id)
                ->orWhereHas('crew', fn (Builder $query) => $query->whereKey($user->id)))
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return array_fill_keys($ids, true);
    }

    /**
     * A reservation of other people in the read-only station calendar of a member: period, status and
     * responsible person only.
     *
     * @return array<string, mixed>
     */
    private function anonymised(Reservation $reservation): array
    {
        return [
            'id' => $reservation->id,
            'title' => 'Réservé',
            'purpose' => '',
            'destination' => '',
            'handoff_mode' => $reservation->handoff_mode->value,
            'status' => $reservation->status->value,
            'starts_at' => $reservation->starts_at,
            'ends_at' => $reservation->ends_at,
            'requested_by_id' => null,
            'responsible_user_id' => $reservation->responsible_user_id,
            'production_id' => null,
            'vehicle_id' => null,
            'production' => null,
            'vehicle' => null,
            'responsible_user' => $reservation->responsibleUser?->only(['id', 'name']),
            'items' => [],
            'can_view_details' => false,
        ];
    }

    /**
     * Equipment preselected from the planning (`?equipment=`), when it can still be booked.
     *
     * @return list<array{id: string, asset_tag: string, name: string, image_url: string|null, category: string|null, location: string|null}>
     */
    private function prefilledEquipment(Station $station, Request $request): array
    {
        $equipmentId = $request->query('equipment');

        if (! is_string($equipmentId) || ! Str::isUlid($equipmentId)) {
            return [];
        }

        return array_values($station->equipmentItems()
            ->whereKey($equipmentId)
            ->whereIn('lifecycle_status', [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance])
            ->with(['category:id,name', 'currentLocation:id,name', 'attachments'])
            ->get()
            ->map(fn (EquipmentItem $equipment): array => [
                'id' => $equipment->id,
                'asset_tag' => $equipment->asset_tag,
                'name' => $equipment->name,
                'image_url' => $equipment->image_url,
                'category' => $equipment->category?->name,
                'location' => $equipment->currentLocation?->name,
            ])
            ->all());
    }

    /**
     * Kit preselected from the planning (`?kit=`); vans' loadouts are booked through their van.
     *
     * @return list<array{id: string, asset_tag: string, name: string, image_url: string|null, location: string|null, equipment_count: int}>
     */
    private function prefilledKits(Station $station, Request $request): array
    {
        $kitId = $request->query('kit');

        if (! is_string($kitId) || ! Str::isUlid($kitId)) {
            return [];
        }

        return array_values($station->kits()
            ->whereKey($kitId)
            ->whereNull('archived_at')
            ->whereDoesntHave('vehicle')
            ->with(['homeLocation:id,name', 'attachments'])
            ->withCount('equipmentItems')
            ->get()
            ->map(fn (Kit $kit): array => [
                'id' => $kit->id,
                'asset_tag' => $kit->asset_tag,
                'name' => $kit->name,
                'image_url' => $kit->image_url,
                'location' => $kit->homeLocation?->name,
                'equipment_count' => (int) $kit->getAttribute('equipment_items_count'),
            ])
            ->all());
    }

    /**
     * The period shown by the month grid, in UTC: the calendar also renders the adjacent-month days that
     * complete its first and last weeks (weeks start on Monday), up to six weeks in all.
     *
     * @return array{CarbonInterface, CarbonInterface} half-open [start, end)
     */
    private function calendarGridRange(string $month, Station $station): array
    {
        $firstDay = Carbon::createFromFormat('Y-m-d H:i:s', "{$month}-01 00:00:00", $station->timezone)
            ?? now($station->timezone)->startOfMonth();
        $gridStart = $firstDay->toImmutable()->startOfWeek(CarbonInterface::MONDAY);

        return [$gridStart->utc(), $gridStart->addWeeks(6)->utc()];
    }

    /**
     * Relations the booking form needs to rebuild the selection of an edited or copied reservation.
     *
     * @return array<int|string, mixed>
     */
    private function formItemRelations(): array
    {
        return [
            'items.equipmentItem.category',
            'items.equipmentItem.currentLocation',
            'items.equipmentItem.attachments',
            'items.sourceKit' => fn ($query) => $query->select(['id', 'asset_tag', 'name'])->with('attachments'),
        ];
    }

    /**
     * @param  string|null  $keepProductionId  The production an edited reservation is linked to, offered even once archived.
     * @param  string|null  $keepVehicleId  The van an edited reservation travels in, offered even once archived.
     * @return array<string, mixed>
     */
    private function formOptions(Station $station, User $actor, ?string $keepProductionId = null, ?string $keepVehicleId = null): array
    {
        $canManage = $actor->canInStation($station, StationCapability::ManageReservations);
        $members = $canManage ? $station->users()->orderBy('name')->get() : collect([$actor]);

        return [
            'timezone' => $station->timezone,
            'canManage' => $canManage,
            'vehicles' => fn (): array => $this->vehicleOptions($station, $actor, $keepVehicleId),
            'members' => $members->map(fn (User $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'can_self_service' => $this->memberCanSelfService($member, $station),
            ])->values(),
            'equipmentCategories' => $station->equipmentCategories()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'locations' => $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'handoffModes' => collect(HandoffMode::cases())->pluck('value'),
            'productions' => Gate::allows('viewAny', Production::class)
                ? $this->productions->options($station, $keepProductionId)
                : [],
        ];
    }

    /**
     * Vans the equipment of a reservation can travel in (empty without the permission to see the vehicles).
     *
     * @return list<array{id: string, plate: string, name: string, asset_tag: string, kit_id: string|null, archived: bool}>
     */
    private function vehicleOptions(Station $station, User $actor, ?string $keepVehicleId): array
    {
        if (! $actor->can('viewAny', Vehicle::class)) {
            return [];
        }

        return array_values($station->vehicles()
            ->where(fn (Builder $query) => $query->whereNull('archived_at')->when($keepVehicleId !== null, fn (Builder $query) => $query->orWhere('id', $keepVehicleId)))
            ->with('equipmentItem:id,asset_tag,name')
            ->get()
            ->sortBy(fn (Vehicle $vehicle): string => mb_strtolower($vehicle->equipmentItem->name.' '.$vehicle->plate))
            ->map(fn (Vehicle $vehicle): array => [
                'id' => $vehicle->id,
                'plate' => $vehicle->plate,
                'name' => $vehicle->equipmentItem->name,
                'asset_tag' => $vehicle->equipmentItem->asset_tag,
                'kit_id' => $vehicle->kit_id,
                'archived' => $vehicle->archived_at !== null,
            ])
            ->all());
    }

    /**
     * Self-service right from the already loaded membership pivot (roles running the equipment desk always qualify).
     */
    private function memberCanSelfService(User $member, Station $station): bool
    {
        $pivot = $member->relationLoaded('pivot') ? $member->getRelation('pivot') : null;

        if ($pivot === null) {
            return $member->canSelfServiceFor($station);
        }

        return in_array($pivot->getAttribute('role'), $station->rolesAllowedTo(StationCapability::OperateDesk), true)
            || (bool) $pivot->getAttribute('can_self_service');
    }

    /**
     * Keep the media rows used to build image URLs out of the page props. The purchase details of
     * the equipment stay hidden by the model: those who may see the financials get the replacement
     * value as a total.
     */
    private function hideAttachments(Reservation $reservation): void
    {
        $reservation->items->each(function (ReservationItem $item): void {
            $item->equipmentItem->makeHidden('attachments');
            $item->sourceKit?->makeHidden('attachments');
        });
    }

    /**
     * Planning rows never show equipment images; skip the image URL accessors (and their queries).
     *
     * @param  Collection<int, Reservation>  $reservations
     */
    private function withoutEquipmentImages(Collection $reservations): void
    {
        $reservations->each(fn (Reservation $reservation) => $reservation->items->each(
            fn (ReservationItem $item) => $item->equipmentItem->withoutAppends(),
        ));
    }
}
