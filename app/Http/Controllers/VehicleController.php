<?php

namespace App\Http\Controllers;

use App\Actions\Equipment\QrCodeGenerator;
use App\Actions\Vehicles\ArchiveVehicle;
use App\Actions\Vehicles\RestoreVehicle;
use App\Actions\Vehicles\SaveVehicle;
use App\Actions\Vehicles\VehicleBoard;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LocationType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Vehicles\IndexVehicleRequest;
use App\Http\Requests\Vehicles\StoreVehicleRequest;
use App\Http\Requests\Vehicles\UpdateVehicleRequest;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\LedgerEntry;
use App\Models\MaintenancePlan;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class VehicleController extends Controller
{
    /** @var list<ReservationStatus> */
    private const OPEN_STATUSES = [ReservationStatus::Requested, ReservationStatus::Approved, ReservationStatus::CheckedOut, ReservationStatus::ReturnPending];

    public function __construct(private VehicleBoard $board) {}

    public function index(IndexVehicleRequest $request): Response
    {
        $station = $this->currentStation($request);
        /** @var User $user */
        $user = $request->user();
        $filters = $request->filters();

        $vehicles = $station->vehicles()
            ->when($filters['archived'], fn (Builder $query) => $query->whereNotNull('archived_at'), fn (Builder $query) => $query->whereNull('archived_at'))
            ->with(['equipmentItem.attachments', 'kit' => fn ($query) => $query->withCount('equipmentItems')])
            ->get()
            ->sortBy(fn (Vehicle $vehicle): string => mb_strtolower($vehicle->equipmentItem->name.' '.$vehicle->plate))
            ->values();
        $board = $this->board->handle($station, $vehicles, $user);

        Head::title('Véhicules');

        return Inertia::render('vehicles/Index', [
            'vehicles' => $vehicles->map(fn (Vehicle $vehicle): array => [
                ...$this->profile($vehicle),
                'fitted_count' => max(0, (int) ($vehicle->kit?->getAttribute('equipment_items_count') ?? 1) - 1),
                ...($board[$vehicle->id] ?? []),
            ])->values(),
            'filters' => ['archived' => $filters['archived']],
            'archivedCount' => $station->vehicles()->whereNotNull('archived_at')->count(),
            'canCreate' => Gate::allows('create', Vehicle::class),
            'timezone' => $station->timezone,
        ]);
    }

    public function create(Request $request): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('create', Vehicle::class);

        Head::title('Nouveau véhicule');

        return Inertia::render('vehicles/Form', $this->formOptions($station, null));
    }

    public function store(StoreVehicleRequest $request, SaveVehicle $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $vehicle = $save->handle($this->currentStation($request), $user, $request->payload());

        return $this->withSuccessToast(to_route('vehicles.show', $vehicle), 'Véhicule créé.');
    }

    public function show(Request $request, Vehicle $vehicle, QrCodeGenerator $qrCodes): Response
    {
        $station = $this->currentStation($request);
        abort_unless($vehicle->station_id === $station->id, 404);
        Gate::authorize('view', $vehicle);
        /** @var User $user */
        $user = $request->user();
        $canManage = $user->canInStation($station, StationCapability::OperateDesk);
        $vehicle->load([
            'equipmentItem.attachments',
            'equipmentItem.category:id,name',
            'location:id,name',
            'kit' => fn ($query) => $query->with(['equipmentItems' => fn ($query) => $query
                ->with(['category:id,name', 'currentLocation:id,name', 'attachments'])
                ->orderBy('asset_tag')]),
        ]);
        $chassis = $vehicle->equipmentItem;
        $fitted = $vehicle->kit?->equipmentItems->reject(fn (EquipmentItem $item): bool => $item->id === $chassis->id)->values() ?? collect();
        $board = $this->board->handle($station, new EloquentCollection([$vehicle]), $user);

        Head::title("{$chassis->name} · {$vehicle->plate}");

        return Inertia::render('vehicles/Show', [
            'vehicle' => [
                ...$this->profile($vehicle),
                ...$vehicle->only(['vin', 'seats', 'payload_kg', 'license_category', 'fuel_type', 'odometer_km', 'notes']),
                'fuel_label' => $vehicle->fuel_type === null ? null : (StoreVehicleRequest::FUEL_TYPES[$vehicle->fuel_type] ?? $vehicle->fuel_type),
                'location' => $vehicle->location?->only(['id', 'name']),
                'kit' => $vehicle->kit?->only(['id', 'asset_tag', 'name', 'archived_at']),
                ...($board[$vehicle->id] ?? []),
            ],
            'chassis' => [
                ...$chassis->only(['id', 'asset_tag', 'name', 'manufacturer', 'model', 'serial_number', 'image_url', 'thumbnail_url']),
                'condition' => $chassis->condition->value,
                'lifecycle_status' => $chassis->lifecycle_status->value,
                'custody_status' => $chassis->custody_status->value,
                'category' => $chassis->category?->name,
            ],
            'fittedItems' => $fitted->map(fn (EquipmentItem $item): array => [
                ...$this->equipmentRow($item),
                'in_van' => $vehicle->location_id !== null && $item->current_location_id === $vehicle->location_id,
            ])->values(),
            'currentLoad' => $this->currentLoad($vehicle, $user, $canManage),
            'planning' => $this->planning($station, $vehicle, $user, $canManage),
            'maintenance' => $this->maintenance($station, $vehicle, $user),
            'odometerReadings' => $this->odometerReadings($vehicle, $user, $canManage),
            'qrCode' => $vehicle->kit !== null && $vehicle->kit->archived_at === null
                ? $qrCodes->dataUri(route('scan.kits.show', $vehicle->kit))
                : $qrCodes->dataUri(route('scan.equipment.show', $chassis)),
            'timezone' => $station->timezone,
            'links' => [
                'maintenance' => Route::has('maintenance.index') && $user->can('viewAny', MaintenancePlan::class)
                    ? route('maintenance.index', absolute: false)
                    : null,
            ],
            'permissions' => [
                'update' => $user->can('update', $vehicle),
                'archive' => $user->can('archive', $vehicle),
                'restore' => $user->can('restore', $vehicle),
                'createReservation' => $vehicle->archived_at === null && $user->can('create', Reservation::class),
                'auditLoadout' => $vehicle->archived_at === null && $vehicle->location_id !== null && $user->can('create', InventoryAudit::class),
                'viewLedger' => $user->can('viewAny', LedgerEntry::class),
            ],
        ]);
    }

    public function edit(Request $request, Vehicle $vehicle): Response|RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($vehicle->station_id === $station->id, 404);
        Gate::authorize('update', $vehicle);
        $vehicle->load(['equipmentItem.attachments', 'kit.equipmentItems:id', 'location:id,name']);

        Head::title('Modifier le véhicule');

        return Inertia::render('vehicles/Form', $this->formOptions($station, $vehicle));
    }

    public function update(UpdateVehicleRequest $request, Vehicle $vehicle, SaveVehicle $save): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($vehicle->station_id === $station->id, 404);
        /** @var User $user */
        $user = $request->user();
        $save->handle($station, $user, $request->payload(), $vehicle);

        return $this->withSuccessToast(to_route('vehicles.show', $vehicle), 'Véhicule mis à jour.');
    }

    /**
     * Archive the van: its loadout is released, its chassis and history are kept.
     */
    public function destroy(Request $request, Vehicle $vehicle, ArchiveVehicle $archive): RedirectResponse
    {
        abort_unless($vehicle->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('archive', $vehicle);
        /** @var User $user */
        $user = $request->user();
        $archive->handle($vehicle, $user);

        return $this->withSuccessToast(to_route('vehicles.show', $vehicle), 'Véhicule archivé : sa dotation fixe est libérée.');
    }

    public function restore(Request $request, Vehicle $vehicle, RestoreVehicle $restore): RedirectResponse
    {
        abort_unless($vehicle->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('restore', $vehicle);
        /** @var User $user */
        $user = $request->user();
        $restore->handle($vehicle, $user);

        return $this->withSuccessToast(to_route('vehicles.show', $vehicle), 'Véhicule restauré.');
    }

    /**
     * The fields every van card and page shows.
     *
     * @return array<string, mixed>
     */
    private function profile(Vehicle $vehicle): array
    {
        $chassis = $vehicle->equipmentItem;

        return [
            'id' => $vehicle->id,
            'plate' => $vehicle->plate,
            'seats' => $vehicle->seats,
            'odometer_km' => $vehicle->odometer_km,
            'license_category' => $vehicle->license_category,
            'archived_at' => $vehicle->archived_at?->toIso8601String(),
            'kit_id' => $vehicle->kit_id,
            'location_id' => $vehicle->location_id,
            'equipment_item' => [
                'id' => $chassis->id,
                'asset_tag' => $chassis->asset_tag,
                'name' => $chassis->name,
                'manufacturer' => $chassis->manufacturer,
                'model' => $chassis->model,
                'image_url' => $chassis->image_url,
                'thumbnail_url' => $chassis->thumbnail_url,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function equipmentRow(EquipmentItem $item): array
    {
        return [
            'id' => $item->id,
            'asset_tag' => $item->asset_tag,
            'name' => $item->name,
            'thumbnail_url' => $item->thumbnail_url ?? $item->image_url,
            'category' => $item->category?->name,
            'condition' => $item->condition->value,
            'lifecycle_status' => $item->lifecycle_status->value,
            'custody_status' => $item->custody_status->value,
            'current_location' => $item->currentLocation?->only(['id', 'name']),
        ];
    }

    /**
     * Extra load: equipment out on open reservations that travel in this van, outside its fitted loadout.
     *
     * @return list<array<string, mixed>>
     */
    private function currentLoad(Vehicle $vehicle, User $user, bool $canManage): array
    {
        $fittedIds = $vehicle->kit?->equipmentItems->modelKeys() ?? [];

        return array_values(ReservationItem::query()
            ->whereHas('reservation', fn (Builder $query) => $query
                ->where('station_id', $vehicle->station_id)
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending]))
            ->where('status', ReservationItemStatus::Issued)
            ->whereNotIn('equipment_item_id', [$vehicle->equipment_item_id, ...$fittedIds])
            ->with(['equipmentItem' => fn ($query) => $query->with(['category:id,name', 'currentLocation:id,name', 'attachments']), 'reservation.responsibleUser:id,name', 'reservation.production:id,name'])
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (ReservationItem $line): array => [
                ...$this->equipmentRow($line->equipmentItem),
                'reservation' => $this->board->summary($line->reservation, $user, $canManage),
            ])
            ->all());
    }

    /**
     * Current and upcoming reservations that book the van itself or load equipment into it.
     *
     * @return list<array<string, mixed>>
     */
    private function planning(Station $station, Vehicle $vehicle, User $user, bool $canManage): array
    {
        return array_values($station->reservations()
            ->whereIn('status', self::OPEN_STATUSES)
            ->where(fn (Builder $query) => $query
                ->where('ends_at', '>', now())
                ->orWhereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending]))
            ->where(fn (Builder $query) => $query
                ->where('vehicle_id', $vehicle->id)
                ->orWhereHas('items', fn (Builder $query) => $query
                    ->where('equipment_item_id', $vehicle->equipment_item_id)
                    ->whereIn('status', [ReservationItemStatus::Reserved, ReservationItemStatus::Issued, ReservationItemStatus::ReturnReported])))
            ->with([
                'production:id,name',
                'responsibleUser:id,name',
                'items' => fn ($query) => $query->where('equipment_item_id', $vehicle->equipment_item_id),
            ])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (Reservation $reservation): array => [
                ...$this->board->summary($reservation, $user, $canManage),
                'books_vehicle' => $reservation->items->isNotEmpty(),
            ])
            ->all());
    }

    /**
     * Maintenance plans of the chassis (or of its category) and its open issues, read-only.
     *
     * @return array{plans: list<array<string, mixed>>, issues: list<array<string, mixed>>}
     */
    private function maintenance(Station $station, Vehicle $vehicle, User $user): array
    {
        $chassis = $vehicle->equipmentItem;
        $canReadIssues = $user->can('viewAny', EquipmentIssue::class);

        return [
            'plans' => array_values($station->maintenancePlans()
                ->where('is_active', true)
                ->where(fn (Builder $query) => $query
                    ->where('equipment_item_id', $chassis->id)
                    ->when($chassis->equipment_category_id !== null, fn (Builder $query) => $query->orWhere('equipment_category_id', $chassis->equipment_category_id)))
                ->orderByRaw('next_due_on is null')
                ->orderBy('next_due_on')
                ->get()
                ->map(fn (MaintenancePlan $plan): array => [
                    ...$plan->only(['id', 'name', 'interval_months', 'interval_km', 'next_due_km']),
                    'next_due_on' => $plan->next_due_on?->toDateString(),
                    'last_done_on' => $plan->last_done_on?->toDateString(),
                    'is_overdue' => ($plan->next_due_on !== null && $plan->next_due_on->toDateString() < now($station->timezone)->toDateString())
                        || ($plan->next_due_km !== null && $vehicle->odometer_km >= $plan->next_due_km),
                ])
                ->all()),
            'issues' => array_values($station->equipmentIssues()
                ->where('equipment_item_id', $chassis->id)
                ->where('status', '!=', EquipmentIssueStatus::Resolved)
                ->oldest('opened_at')
                ->get()
                ->map(fn (EquipmentIssue $issue): array => [
                    'id' => $issue->id,
                    'type' => $issue->type->value,
                    'type_label' => $issue->type->label(),
                    'status' => $issue->status->value,
                    'opened_at' => $issue->opened_at->toIso8601String(),
                    'expected_back_on' => $issue->expected_back_on?->toDateString(),
                    'vendor' => $canReadIssues ? $issue->vendor : null,
                    'description' => $canReadIssues ? $issue->description : null,
                ])
                ->all()),
        ];
    }

    /**
     * Odometer readings taken at handover and return of the chassis line, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function odometerReadings(Vehicle $vehicle, User $user, bool $canManage): array
    {
        return array_values(ConditionReport::query()
            ->where('station_id', $vehicle->station_id)
            ->where('equipment_item_id', $vehicle->equipment_item_id)
            ->whereNotNull('odometer_km')
            ->with(['actor:id,name', 'reservation:id,title,requested_by_id,responsible_user_id'])
            ->latest('reported_at')
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (ConditionReport $report) use ($user, $canManage): array {
                $reservation = $report->reservation;
                $canViewDetails = $canManage || $reservation->concerns($user);

                return [
                    'id' => $report->id,
                    'odometer_km' => $report->odometer_km,
                    'phase' => $report->phase->value,
                    'phase_label' => $report->phase->label(),
                    'reported_at' => $report->reported_at->toIso8601String(),
                    'actor' => $canViewDetails ? $report->actor?->name : null,
                    'reservation' => [
                        'id' => $reservation->id,
                        'title' => $canViewDetails ? $reservation->title : 'Réservé',
                        'can_view_details' => $canViewDetails,
                    ],
                ];
            })
            ->all());
    }

    /**
     * Form options: the equipment that can be fitted (in service, not a chassis, with its current kit)
     * and, for a new van, the vehicle locations no van uses yet.
     *
     * @return array<string, mixed>
     */
    private function formOptions(Station $station, ?Vehicle $vehicle): array
    {
        $chassisIds = $station->vehicles()->pluck('equipment_item_id')->all();
        $fittedIds = $vehicle?->kit?->equipmentItems->modelKeys() ?? [];

        return [
            'vehicle' => $vehicle === null ? null : [
                ...$vehicle->only(['id', 'plate', 'vin', 'seats', 'payload_kg', 'license_category', 'fuel_type', 'odometer_km', 'notes', 'kit_id']),
                'location' => $vehicle->location?->only(['id', 'name']),
                'chassis' => [
                    ...$vehicle->equipmentItem->only(['id', 'asset_tag', 'name', 'manufacturer', 'model', 'serial_number', 'description', 'image_url']),
                    'acquired_on' => $vehicle->equipmentItem->acquired_on?->toDateString(),
                ],
                'fitted_equipment_item_ids' => $vehicle->kit?->equipmentItems
                    ->pluck('id')
                    ->reject(fn (string $id): bool => $id === $vehicle->equipment_item_id)
                    ->values()
                    ->all() ?? [],
            ],
            'equipment' => array_values($station->equipmentItems()
                ->where(fn (Builder $query) => $query
                    ->where('lifecycle_status', '!=', EquipmentLifecycleStatus::Retired)
                    ->when($fittedIds !== [], fn (Builder $query) => $query->orWhereIn('id', $fittedIds)))
                ->whereNotIn('id', $chassisIds)
                ->with(['kits:id,name', 'currentLocation:id,name', 'category:id,name', 'attachments'])
                ->orderBy('asset_tag')
                ->get(['id', 'asset_tag', 'name', 'equipment_category_id', 'current_location_id', 'lifecycle_status'])
                ->map(function (EquipmentItem $item): array {
                    $kit = $item->kits->first();

                    return [
                        'id' => $item->id,
                        'asset_tag' => $item->asset_tag,
                        'name' => $item->name,
                        'thumbnail_url' => $item->thumbnail_url ?? $item->image_url,
                        'category' => $item->category?->name,
                        'location' => $item->currentLocation?->name,
                        'retired' => $item->lifecycle_status === EquipmentLifecycleStatus::Retired,
                        'kit' => $kit === null ? null : ['id' => $kit->id, 'name' => $kit->name],
                    ];
                })
                ->all()),
            'freeLocations' => $vehicle === null
                ? $station->locations()
                    ->where('type', LocationType::Vehicle)
                    ->where('is_active', true)
                    ->whereDoesntHave('vehicle')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : [],
            'fuelTypes' => collect(StoreVehicleRequest::FUEL_TYPES)
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values(),
            'licenseCategories' => StoreVehicleRequest::LICENSE_CATEGORIES,
        ];
    }
}
