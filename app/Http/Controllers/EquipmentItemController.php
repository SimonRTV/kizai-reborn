<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Equipment\ImportEquipment;
use App\Actions\Equipment\ListEquipment;
use App\Actions\Equipment\QrCodeGenerator;
use App\Actions\Equipment\ReactivateEquipmentItem;
use App\Actions\Equipment\RetireEquipmentItem;
use App\Actions\Equipment\SaveEquipmentItem;
use App\Actions\Exports\ExportCsv;
use App\Actions\Issues\UpcomingReservationsForEquipment;
use App\Actions\Maintenance\EquipmentMaintenanceSummary;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Catalog\IndexEquipmentItemRequest;
use App\Http\Requests\Catalog\StoreEquipmentItemRequest;
use App\Http\Requests\Catalog\UpdateEquipmentConditionRequest;
use App\Http\Requests\Catalog\UpdateEquipmentItemRequest;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EquipmentItemController extends Controller
{
    /** Number of ledger entries per page of an item's ledger tab (as in the old app). */
    private const LEDGER_ENTRIES_PER_PAGE = 30;

    public function index(IndexEquipmentItemRequest $request, CheckoutCart $checkoutCart, ListEquipment $list): Response
    {
        $station = $this->currentStation($request);
        $filters = $request->filters();
        $canViewFinancials = Gate::allows('viewFinancials', EquipmentItem::class);

        $equipment = $list->query($station, $filters)
            ->with(['category:id,name,color', 'currentLocation:id,name', 'kits:id,name', 'kits.attachments', 'attachments'])
            ->paginate(24)
            ->withQueryString();

        if ($canViewFinancials) {
            $equipment->getCollection()->each(fn (EquipmentItem $item) => $item->makeVisible(EquipmentItem::MANAGER_ONLY_FIELDS));
        }

        Head::title('Matériel');

        return Inertia::render('equipment/Index', [
            'equipment' => $equipment,
            'filters' => $filters,
            'without' => $filters['without'],
            'categories' => $station->equipmentCategories()->orderBy('name')->get(['id', 'name', 'is_active']),
            'locations' => $station->locations()->orderBy('name')->get(['id', 'name', 'is_active']),
            'canManage' => Gate::allows('create', EquipmentItem::class),
            'canPrintLabels' => Gate::allows('printLabels', EquipmentItem::class),
            'checkoutCart' => $checkoutCart->summaryFor($request, $station),
        ]);
    }

    /**
     * CSV export of the filtered catalogue; value and warranty columns are added for station managers only.
     */
    public function export(IndexEquipmentItemRequest $request, ListEquipment $list, ExportCsv $csv): StreamedResponse
    {
        $station = $this->currentStation($request);
        $canViewFinancials = Gate::allows('viewFinancials', EquipmentItem::class);
        $amount = fn (?int $cents): ?string => $cents === null ? null : number_format($cents / 100, 2, '.', '');

        $rows = $list->query($station, $request->filters())
            ->with(['category:id,name', 'currentLocation:id,name'])
            ->limit(ExportCsv::MAX_ROWS + 1)
            ->get()
            ->map(fn (EquipmentItem $item): array => [
                $item->asset_tag,
                $item->name,
                $item->category?->name,
                $item->currentLocation?->name,
                $item->manufacturer,
                $item->model,
                $item->serial_number,
                $item->acquired_on?->toDateString(),
                $item->condition->label(),
                $item->lifecycle_status->label(),
                $item->custody_status->label(),
                ...($canViewFinancials ? [
                    $amount($item->purchase_price_cents),
                    $amount($item->replacement_value_cents),
                    $item->warranty_until?->toDateString(),
                    $item->supplier,
                    $item->invoice_reference,
                ] : []),
            ]);

        return $csv->download($rows, 'materiel.csv', [
            'Identifiant', 'Nom', 'Catégorie', 'Emplacement', 'Fabricant', 'Modèle', 'Numéro de série',
            'Date d’acquisition', 'État', 'Cycle de vie', 'Garde',
            ...($canViewFinancials ? ['Prix d’achat', 'Valeur de remplacement', 'Fin de garantie', 'Fournisseur', 'Référence de facture'] : []),
        ]);
    }

    /**
     * Empty CSV template for the catalogue import, with one example row.
     */
    public function importTemplate(Request $request, ExportCsv $csv): StreamedResponse
    {
        $this->currentStation($request);
        Gate::authorize('create', EquipmentItem::class);

        return $csv->download([[
            'CAM-001', 'Caméra FX9', 'Caméras', 'Dépôt principal', 'Sony', 'PXW-FX9', 'SN-123456',
            '2024-03-15', 'Bon', 'Boîtier avec poignée', '9500.00', '10500.00', '2027-03-15', 'Fournisseur SA', 'F-2024-0042',
        ]], 'modele-import-materiel.csv', array_values(ImportEquipment::FIELDS));
    }

    public function create(Request $request): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('create', EquipmentItem::class);

        Head::title('Nouveau matériel');

        return Inertia::render('equipment/Form', $this->formOptions($station));
    }

    public function store(StoreEquipmentItemRequest $request, SaveEquipmentItem $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $equipmentItem = $save->handle($this->currentStation($request), $user, $request->payload());

        return $this->withSuccessToast(to_route('equipment.show', $equipmentItem), 'Matériel créé.');
    }

    public function show(Request $request, EquipmentItem $equipmentItem, QrCodeGenerator $qrCodes, UpcomingReservationsForEquipment $upcomingReservations): Response
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);
        Gate::authorize('view', $equipmentItem);

        /** @var User $user */
        $user = $request->user();
        $canManage = $user->canInStation($station, StationCapability::OperateDesk);
        $equipmentItem->load(['category', 'currentLocation', 'kits', 'kits.attachments', 'attachments']);
        $canRetire = Gate::allows('retire', $equipmentItem);
        $canReturnToService = Gate::allows('returnToService', [EquipmentIssue::class, $equipmentItem]);

        if (Gate::allows('viewFinancials', EquipmentItem::class)) {
            $equipmentItem->makeVisible(EquipmentItem::MANAGER_ONLY_FIELDS);
        }

        if ($canManage && Gate::allows('viewAny', EquipmentIssue::class)) {
            $equipmentItem->load([
                'issues' => fn ($query) => $query->with('reservation:id,title')->latest('opened_at'),
            ]);
        }

        if ($canManage && Gate::allows('viewAny', Reservation::class)) {
            $equipmentItem->load([
                'reservationItems' => fn ($query) => $query->with(['reservation.responsibleUser:id,name,email'])->latest('id'),
            ]);
        }

        Head::title($equipmentItem->name);

        return Inertia::render('equipment/Show', [
            'equipmentItem' => $equipmentItem,
            'bookingReservations' => $this->bookingReservations($equipmentItem, $user, $canManage),
            'ledger' => Gate::allows('viewAny', LedgerEntry::class) ? $this->ledgerEntries($station, $equipmentItem) : null,
            'timezone' => $station->timezone,
            'canManage' => $canManage,
            'permissions' => [
                'update' => Gate::allows('update', $equipmentItem),
                'updateCondition' => Gate::allows('updateCondition', $equipmentItem),
                'retire' => $canRetire,
                'reactivate' => $canRetire && $equipmentItem->lifecycle_status === EquipmentLifecycleStatus::Retired,
                'returnToService' => $canReturnToService,
                'startMaintenance' => Gate::allows('startMaintenance', [EquipmentIssue::class, $equipmentItem]),
                'printLabels' => Gate::allows('printLabels', EquipmentItem::class),
                'exportLedger' => Gate::allows('export', LedgerEntry::class),
                'viewIssues' => Gate::allows('viewAny', EquipmentIssue::class),
                'reportIssue' => Gate::allows('report', [EquipmentIssue::class, $equipmentItem]),
            ],
            'conditions' => Gate::allows('updateCondition', $equipmentItem) ? $this->conditionOptions($equipmentItem) : [],
            'maintenance' => app(EquipmentMaintenanceSummary::class)->handle($equipmentItem, $user),
            'qrCode' => $qrCodes->dataUri(route('scan.equipment.show', $equipmentItem)),
            // The return-to-service dialog only exists for equipment in maintenance or declared missing.
            'serviceLocations' => $canReturnToService && in_array($equipmentItem->lifecycle_status, [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing], true)
                ? $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'retirementBlockers' => $canRetire && $equipmentItem->lifecycle_status !== EquipmentLifecycleStatus::Retired
                ? $upcomingReservations->handle($equipmentItem)
                    ->map(fn (Reservation $reservation): array => [
                        'id' => $reservation->id,
                        'title' => $reservation->title,
                        'starts_at' => $reservation->starts_at->toIso8601String(),
                        'ends_at' => $reservation->ends_at->toIso8601String(),
                    ])
                    ->values()
                    ->all()
                : [],
        ]);
    }

    public function edit(Request $request, EquipmentItem $equipmentItem): Response
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);
        Gate::authorize('update', $equipmentItem);

        $equipmentItem->load('attachments');
        $equipmentItem->makeVisible(EquipmentItem::MANAGER_ONLY_FIELDS);
        Head::title('Modifier '.$equipmentItem->name);

        return Inertia::render('equipment/Form', [
            ...$this->formOptions($station, $equipmentItem),
            'equipmentItem' => $equipmentItem,
        ]);
    }

    public function update(UpdateEquipmentItemRequest $request, EquipmentItem $equipmentItem, SaveEquipmentItem $save): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);

        /** @var User $user */
        $user = $request->user();
        $save->handle($station, $user, $request->payload(), $equipmentItem);

        return $this->withSuccessToast(to_route('equipment.show', $equipmentItem), 'Matériel mis à jour.');
    }

    /**
     * Technicians keep the condition and the catalog photo up to date without the rest of the catalogue form.
     */
    public function updateCondition(UpdateEquipmentConditionRequest $request, EquipmentItem $equipmentItem, SaveEquipmentItem $save): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);

        /** @var User $user */
        $user = $request->user();
        $save->handle($station, $user, $request->payload(), $equipmentItem);

        return $this->withSuccessToast(to_route('equipment.show', $equipmentItem), 'État du matériel mis à jour.');
    }

    public function destroy(Request $request, EquipmentItem $equipmentItem, RetireEquipmentItem $retire): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);
        Gate::authorize('retire', $equipmentItem);

        /** @var User $user */
        $user = $request->user();
        $retire->handle($equipmentItem, $user);

        return $this->withSuccessToast(to_route('equipment.index'), 'Matériel retiré du service.');
    }

    /**
     * Undo a retirement: the item becomes active again, as an individual element.
     */
    public function reactivate(Request $request, EquipmentItem $equipmentItem, ReactivateEquipmentItem $reactivate): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);
        Gate::authorize('retire', $equipmentItem);

        /** @var User $user */
        $user = $request->user();
        $reactivate->handle($equipmentItem, $user);

        return $this->withSuccessToast(to_route('equipment.show', $equipmentItem), 'Matériel réactivé.');
    }

    /**
     * Blocking reservation windows of the item; details are hidden from unrelated members.
     *
     * @return list<array<string, mixed>>
     */
    private function bookingReservations(EquipmentItem $equipmentItem, User $user, bool $canManage): array
    {
        return array_values($equipmentItem->reservationItems()
            ->whereIn('status', [
                ReservationItemStatus::Reserved,
                ReservationItemStatus::Issued,
                ReservationItemStatus::ReturnReported,
            ])
            ->whereHas('reservation', fn (Builder $query) => $query->whereIn('status', [
                ReservationStatus::Requested,
                ReservationStatus::Approved,
                ReservationStatus::CheckedOut,
                ReservationStatus::ReturnPending,
            ]))
            ->with('reservation.responsibleUser:id,name,email')
            ->oldest('id')
            ->get()
            ->map(function (ReservationItem $reservationItem) use ($canManage, $user): array {
                $reservation = $reservationItem->reservation;
                $canViewDetails = $canManage || $reservation->concerns($user);

                return [
                    'id' => $reservation->id,
                    'title' => $canViewDetails ? $reservation->title : 'Réservé',
                    'starts_at' => $reservation->starts_at,
                    'ends_at' => $reservation->ends_at,
                    'status' => $reservation->status->value,
                    'item_status' => $reservationItem->status->value,
                    'can_view_details' => $canViewDetails,
                    'responsible_user' => $canViewDetails
                        ? $reservation->responsibleUser?->only(['id', 'name', 'email'])
                        : null,
                ];
            })
            ->all());
    }

    /**
     * Ledger entries touching the item, newest first and paginated with `ledger_page`, with only this item's state snapshots.
     *
     * @return LengthAwarePaginator<int, array{id: int, sequence: int, event_type: string, actor_name: string, actor_email: string|null, summary: string, payload: array<string, mixed>, occurred_at: string, corrects_entry_id: int|null, items: array<int, array{id: int, equipment_item_id: string, before_state: array<string, mixed>|null, after_state: array<string, mixed>|null}>, reservation: array{id: string, title: string}|null}>
     */
    private function ledgerEntries(Station $station, EquipmentItem $equipmentItem): LengthAwarePaginator
    {
        return LedgerEntry::query()
            ->where('station_id', $station->id)
            ->whereHas('items', fn (Builder $query) => $query->where('equipment_item_id', $equipmentItem->id))
            ->with([
                'items' => fn ($query) => $query->where('equipment_item_id', $equipmentItem->id),
                'reservation:id,title',
            ])
            ->latest('sequence')
            ->paginate(self::LEDGER_ENTRIES_PER_PAGE, pageName: 'ledger_page')
            ->withQueryString()
            ->through(fn (LedgerEntry $entry): array => [
                'id' => $entry->id,
                'sequence' => $entry->sequence,
                'event_type' => $entry->event_type->value,
                'actor_name' => $entry->actor_name,
                'actor_email' => $entry->actor_email,
                'summary' => $entry->summary,
                'payload' => $entry->payload,
                'occurred_at' => $entry->occurred_at->toIso8601String(),
                'corrects_entry_id' => $entry->corrects_entry_id,
                'items' => $entry->items->map(fn (LedgerEntryItem $item): array => [
                    'id' => $item->id,
                    'equipment_item_id' => $item->equipment_item_id,
                    'before_state' => $item->before_state,
                    'after_state' => $item->after_state,
                ])->values()->all(),
                'reservation' => $entry->reservation?->only(['id', 'title']),
            ]);
    }

    /**
     * Conditions offered for an item, as select options.
     *
     * @return list<array{value: string, label: string}>
     */
    private function conditionOptions(?EquipmentItem $equipmentItem = null): array
    {
        return array_map(
            fn (EquipmentCondition $condition): array => ['value' => $condition->value, 'label' => $condition->label()],
            StoreEquipmentItemRequest::allowedConditions($equipmentItem),
        );
    }

    /**
     * Options of the catalogue form. Only active categories and locations are offered, plus the
     * item's current ones when they were deactivated (flagged inactive). "Inutilisable" and
     * "Manquant" are declared through the issue workflow, so they are only listed when the item
     * already is in that condition.
     *
     * @return array<string, mixed>
     */
    private function formOptions(Station $station, ?EquipmentItem $equipmentItem = null): array
    {
        return [
            'categories' => $station->equipmentCategories()
                ->where(fn (Builder $query) => $query->where('is_active', true)->orWhere('id', $equipmentItem?->equipment_category_id))
                ->orderBy('name')
                ->get(['id', 'name', 'is_active']),
            'locations' => $station->locations()
                ->where(fn (Builder $query) => $query->where('is_active', true)->orWhere('id', $equipmentItem?->current_location_id))
                ->orderBy('name')
                ->get(['id', 'name', 'is_active']),
            'conditions' => $this->conditionOptions($equipmentItem),
            'maximumAcquisitionDate' => now($station->timezone)->toDateString(),
            'currency' => $station->currency,
        ];
    }
}
