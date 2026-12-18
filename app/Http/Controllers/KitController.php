<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Equipment\QrCodeGenerator;
use App\Actions\Kits\ArchiveKit;
use App\Actions\Kits\RestoreKit;
use App\Actions\Kits\SaveKit;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Catalog\IndexKitRequest;
use App\Http\Requests\Catalog\StoreKitRequest;
use App\Http\Requests\Catalog\UpdateKitRequest;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class KitController extends Controller
{
    public function index(IndexKitRequest $request, CheckoutCart $checkoutCart, VehicleLoadoutAvailability $loadouts): Response
    {
        $station = $this->currentStation($request);
        $filters = $request->filters();
        $canManage = Gate::allows('create', Kit::class);

        Head::title('Kits');

        return Inertia::render('kits/Index', [
            'kits' => $this->withLoadoutGaps($station, $loadouts, $station->kits()
                ->when($filters['archived'], fn (Builder $query) => $query->whereNotNull('archived_at'), fn (Builder $query) => $query->whereNull('archived_at'))
                ->when($filters['search'] !== null, function (Builder $query) use ($filters): void {
                    $pattern = '%'.$filters['search'].'%';
                    $query->where(fn (Builder $query) => $query
                        ->where('asset_tag', 'like', $pattern)
                        ->orWhere('name', 'like', $pattern)
                        ->orWhere('description', 'like', $pattern)
                        ->orWhereHas('equipmentItems', fn (Builder $query) => $query
                            ->where(fn (Builder $query) => $query
                                ->where('equipment_items.asset_tag', 'like', $pattern)
                                ->orWhere('equipment_items.name', 'like', $pattern))));
                })
                ->with(['homeLocation:id,name', 'equipmentItems.category:id,name', 'equipmentItems.attachments', 'attachments', 'vehicle:id,kit_id,equipment_item_id,plate'])
                ->orderBy('name')
                ->get()),
            'filters' => $filters,
            'archivedCount' => $station->kits()->whereNotNull('archived_at')->count(),
            ...$this->formOptions($station, $canManage),
            'canManage' => $canManage,
            'canPrintLabels' => Gate::allows('printLabels', EquipmentItem::class),
            'checkoutCart' => $checkoutCart->summaryFor($request, $station),
        ]);
    }

    public function store(StoreKitRequest $request, SaveKit $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $save->handle($this->currentStation($request), $user, $request->payload());

        return $this->withSuccessToast(back(), 'Kit créé.');
    }

    public function show(Request $request, Kit $kit, QrCodeGenerator $qrCodes, CheckoutCart $checkoutCart, VehicleLoadoutAvailability $loadouts): Response
    {
        $station = $this->currentStation($request);
        abort_unless($kit->station_id === $station->id, 404);
        Gate::authorize('view', $kit);

        /** @var User $user */
        $user = $request->user();
        $canUpdate = Gate::allows('update', $kit);
        $kit->load([
            'homeLocation:id,name',
            'attachments',
            'vehicle:id,kit_id,equipment_item_id,plate',
            'equipmentItems' => fn ($query) => $query
                ->with(['category:id,name', 'currentLocation:id,name', 'attachments'])
                ->orderBy('asset_tag'),
        ]);
        $this->withLoadoutGaps($station, $loadouts, new EloquentCollection([$kit]));

        Head::title($kit->name);

        return Inertia::render('kits/Show', [
            'kit' => $kit,
            'upcomingReservations' => $this->upcomingReservations($kit, $user, $user->canInStation($station, StationCapability::OperateDesk)),
            'timezone' => $station->timezone,
            'qrCode' => $qrCodes->dataUri(route('scan.kits.show', $kit)),
            'vehicleUrl' => $kit->vehicle !== null && Route::has('vehicles.show')
                ? route('vehicles.show', $kit->vehicle, absolute: false)
                : null,
            ...$this->formOptions($station, $canUpdate),
            'permissions' => [
                'update' => $canUpdate,
                // A van's loadout comes back with its vehicle (RestoreVehicle), never on its own.
                'restore' => $kit->vehicle === null && Gate::allows('restore', $kit),
                'printLabels' => Gate::allows('printLabels', EquipmentItem::class),
            ],
            'checkoutCart' => $checkoutCart->summaryFor($request, $station),
        ]);
    }

    public function update(UpdateKitRequest $request, Kit $kit, SaveKit $save): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($kit->station_id === $station->id, 404);

        /** @var User $user */
        $user = $request->user();
        $save->handle($station, $user, $request->payload(), $kit);

        return $this->withSuccessToast(back(), 'Kit mis à jour.');
    }

    public function destroy(Request $request, Kit $kit, ArchiveKit $archive): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($kit->station_id === $station->id, 404);
        Gate::authorize('update', $kit);

        /** @var User $user */
        $user = $request->user();
        $archive->handle($kit, $user);

        return $this->withSuccessToast(back(), 'Kit archivé.');
    }

    public function restore(Request $request, Kit $kit, RestoreKit $restore): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($kit->station_id === $station->id, 404);
        Gate::authorize('restore', $kit);

        /** @var User $user */
        $user = $request->user();
        $restored = $restore->handle($kit, $user);
        $count = $restored->equipmentItems->count();

        return $this->withSuccessToast(to_route('kits.show', $kit), match ($count) {
            0 => 'Kit restauré sans élément : complétez sa composition.',
            1 => 'Kit restauré avec 1 élément.',
            default => "Kit restauré avec {$count} éléments.",
        });
    }

    /**
     * Options of the kit form, for managers only. They are closures so that partial reloads of the
     * list (search) never rebuild them, and the equipment is a slim list instead of full models.
     *
     * Locations are the active ones plus deactivated locations that are still the home of a kit
     * (flagged inactive), so editing such a kit never silently clears its home location.
     *
     * @return array<string, mixed>
     */
    private function formOptions(Station $station, bool $canManage): array
    {
        return [
            'equipment' => fn (): array => $canManage ? $this->equipmentOptions($station) : [],
            'locations' => fn () => $canManage
                ? $station->locations()
                    ->where(fn (Builder $query) => $query
                        ->where('is_active', true)
                        ->orWhereIn('id', Kit::query()
                            ->where('station_id', $station->id)
                            ->whereNotNull('home_location_id')
                            ->select('home_location_id')))
                    ->orderBy('name')
                    ->get(['id', 'name', 'is_active'])
                : [],
        ];
    }

    /**
     * The equipment a manager can put in a kit: everything in service, with its current kit.
     *
     * @return list<array{id: string, asset_tag: string, name: string, thumbnail_url: string|null, kit: array{id: string, name: string}|null}>
     */
    private function equipmentOptions(Station $station): array
    {
        return array_values($station->equipmentItems()
            ->where('lifecycle_status', '!=', EquipmentLifecycleStatus::Retired)
            ->with(['kits:id,name', 'attachments'])
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag', 'name'])
            ->map(function (EquipmentItem $item): array {
                $kit = $item->kits->first();

                return [
                    'id' => $item->id,
                    'asset_tag' => $item->asset_tag,
                    'name' => $item->name,
                    'thumbnail_url' => $item->thumbnail_url ?? $item->image_url,
                    'kit' => $kit === null ? null : ['id' => $kit->id, 'name' => $kit->name],
                ];
            })
            ->all());
    }

    /**
     * Current and upcoming reservations holding the kit; details are hidden from unrelated members.
     *
     * @return list<array<string, mixed>>
     */
    private function upcomingReservations(Kit $kit, User $user, bool $canManage): array
    {
        return array_values(Reservation::query()
            ->where('station_id', $kit->station_id)
            ->whereIn('status', [
                ReservationStatus::Requested,
                ReservationStatus::Approved,
                ReservationStatus::CheckedOut,
                ReservationStatus::ReturnPending,
            ])
            ->where(fn (Builder $query) => $query
                ->where('ends_at', '>=', now())
                ->orWhereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending]))
            ->whereHas('items', fn (Builder $query) => $query
                ->where('source_kit_id', $kit->id)
                ->whereIn('status', [
                    ReservationItemStatus::Reserved,
                    ReservationItemStatus::Issued,
                    ReservationItemStatus::ReturnReported,
                ]))
            ->with('responsibleUser:id,name,email')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(function (Reservation $reservation) use ($canManage, $user): array {
                $canViewDetails = $canManage || $reservation->concerns($user);

                return [
                    'id' => $reservation->id,
                    'title' => $canViewDetails ? $reservation->title : 'Réservé',
                    'starts_at' => $reservation->starts_at->toIso8601String(),
                    'ends_at' => $reservation->ends_at->toIso8601String(),
                    'status' => $reservation->status->value,
                    'can_view_details' => $canViewDetails,
                    'responsible_user' => $canViewDetails
                        ? $reservation->responsibleUser?->only(['id', 'name'])
                        : null,
                ];
            })
            ->all());
    }

    /**
     * Give each van loadout kit in service the fitted items it would leave without now
     * (`left_out_fitted_items`): they stay at the depot and do not keep the van from leaving.
     *
     * @param  EloquentCollection<int, Kit>  $kits  With `equipmentItems` and `vehicle` loaded.
     * @return EloquentCollection<int, Kit>
     */
    private function withLoadoutGaps(Station $station, VehicleLoadoutAvailability $loadouts, EloquentCollection $kits): EloquentCollection
    {
        $leftOutByKit = $loadouts->blockedNowByKit($station, $kits->whereNull('archived_at'));

        return $kits->each(function (Kit $kit) use ($leftOutByKit): void {
            if ($kit->vehicle !== null) {
                $kit->setAttribute('left_out_fitted_items', $leftOutByKit[$kit->id] ?? []);
            }
        });
    }
}
