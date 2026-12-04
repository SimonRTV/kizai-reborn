<?php

namespace App\Http\Controllers;

use App\Actions\InventoryAudits\CancelInventoryAudit;
use App\Actions\InventoryAudits\CompleteInventoryAudit;
use App\Actions\InventoryAudits\CreateInventoryAudit;
use App\Actions\InventoryAudits\ScanInventoryAudit;
use App\Enums\InventoryAuditResult;
use App\Enums\InventoryAuditStatus;
use App\Http\Requests\Operations\CancelInventoryAuditRequest;
use App\Http\Requests\Operations\CompleteInventoryAuditRequest;
use App\Http\Requests\Operations\StoreInventoryAuditRequest;
use App\Http\Requests\Operations\StoreInventoryAuditScanRequest;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\InventoryAuditItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class InventoryAuditController extends Controller
{
    /**
     * Results counted as discrepancies everywhere (index cards, scan progress, show page).
     *
     * @var list<InventoryAuditResult>
     */
    public const DISCREPANCY_RESULTS = [
        InventoryAuditResult::Moved,
        InventoryAuditResult::Missing,
        InventoryAuditResult::Unknown,
    ];

    public function index(Request $request): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('viewAny', InventoryAudit::class);

        $audits = $station->inventoryAudits()
            ->with(['location:id,name', 'createdBy:id,name'])
            ->withCount([
                'items as expected_count' => fn ($query) => $query->where('expected', true),
                'items as scanned_count' => fn ($query) => $query->whereNotNull('scanned_at'),
                'items as discrepancy_count' => fn ($query) => $query->whereIn('result', self::DISCREPANCY_RESULTS),
            ])
            ->latest('started_at')
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('inventory-audits/Index', [
            'audits' => $audits,
            'timezone' => $station->timezone,
            'locations' => $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(StoreInventoryAuditRequest $request, CreateInventoryAudit $create): RedirectResponse
    {
        $audit = $create->handle($this->currentStation($request), $request->user(), $request->payload());

        return $this->withSuccessToast(to_route('inventory-audits.show', $audit), 'Inventaire démarré.');
    }

    public function show(Request $request, InventoryAudit $inventoryAudit): Response
    {
        $station = $this->currentStation($request);
        abort_unless($inventoryAudit->station_id === $station->id, 404);
        Gate::authorize('view', $inventoryAudit);

        $inventoryAudit->load([
            'location:id,name',
            'createdBy:id,name',
            'completedBy:id,name',
            'items' => fn ($query) => $query
                ->with(['equipmentItem.currentLocation:id,name', 'equipmentItem.attachments', 'scannedBy:id,name'])
                ->orderBy('id'),
        ]);

        Head::title($inventoryAudit->name);

        return Inertia::render('inventory-audits/Show', [
            'audit' => [
                'id' => $inventoryAudit->id,
                'name' => $inventoryAudit->name,
                'status' => $inventoryAudit->status->value,
                'started_at' => $inventoryAudit->started_at->toIso8601String(),
                'completed_at' => $inventoryAudit->completed_at?->toIso8601String(),
                'location' => $inventoryAudit->location->only(['id', 'name']),
                'created_by' => $inventoryAudit->createdBy?->only(['id', 'name']),
                'completed_by' => $inventoryAudit->completedBy?->only(['id', 'name']),
                'items' => $this->serializeItems($inventoryAudit),
            ],
            'isOpen' => $inventoryAudit->status === InventoryAuditStatus::InProgress,
            'isCancelled' => $inventoryAudit->status === InventoryAuditStatus::Cancelled,
            'timezone' => $station->timezone,
        ]);
    }

    public function scan(StoreInventoryAuditScanRequest $request, InventoryAudit $inventoryAudit, ScanInventoryAudit $scan): JsonResponse
    {
        $audit = $scan->handle($inventoryAudit, $request->user(), $request->code());
        $audit->loadMissing('items.equipmentItem.attachments');

        return response()->json([
            ...$this->progress($audit),
            'reactivated_asset_tags' => $audit->getRelation('reactivatedEquipment')->pluck('asset_tag')->values()->all(),
        ]);
    }

    public function complete(CompleteInventoryAuditRequest $request, InventoryAudit $inventoryAudit, CompleteInventoryAudit $complete): RedirectResponse
    {
        $complete->handle($inventoryAudit, $request->user(), $request->payload());

        return $this->withSuccessToast(to_route('inventory-audits.show', $inventoryAudit), 'Inventaire terminé et rapprochement enregistré.');
    }

    public function cancel(CancelInventoryAuditRequest $request, InventoryAudit $inventoryAudit, CancelInventoryAudit $cancel): RedirectResponse
    {
        $cancel->handle($inventoryAudit, $request->user());

        return $this->withSuccessToast(to_route('inventory-audits.index'), 'Inventaire annulé. Aucun écart n’a été reporté.');
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, expected_count: int, scanned_count: int, remaining_count: int, discrepancy_count: int}
     */
    private function progress(InventoryAudit $inventoryAudit): array
    {
        $items = $inventoryAudit->items->sortBy('id')->values();

        return [
            'items' => $this->serializeItems($inventoryAudit),
            'expected_count' => $items->where('expected', true)->count(),
            'scanned_count' => $items->whereNotNull('scanned_at')->count(),
            'remaining_count' => $items->filter(fn (InventoryAuditItem $item): bool => $item->result === InventoryAuditResult::Pending)->count(),
            'discrepancy_count' => $items->filter(fn (InventoryAuditItem $item): bool => in_array($item->result, self::DISCREPANCY_RESULTS, true))->count(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeItems(InventoryAudit $inventoryAudit): array
    {
        return $inventoryAudit->items
            ->sortBy('id')
            ->map(fn (InventoryAuditItem $item): array => [
                'id' => $item->id,
                'equipment_item_id' => $item->equipment_item_id,
                'expected_location_id' => $item->expected_location_id,
                'observed_location_id' => $item->observed_location_id,
                'expected' => $item->expected,
                'result' => $item->result->value,
                'raw_code' => $item->raw_code,
                'scanned_at' => $item->scanned_at?->toIso8601String(),
                'scanned_by' => $item->scannedBy?->only(['id', 'name']),
                'equipment_item' => $item->equipmentItem === null ? null : $this->serializeEquipment($item->equipmentItem),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeEquipment(EquipmentItem $equipmentItem): array
    {
        return [
            'id' => $equipmentItem->id,
            'asset_tag' => $equipmentItem->asset_tag,
            'name' => $equipmentItem->name,
            'condition' => $equipmentItem->condition->value,
            'lifecycle_status' => $equipmentItem->lifecycle_status->value,
            'custody_status' => $equipmentItem->custody_status->value,
            'current_location_id' => $equipmentItem->current_location_id,
            'current_location' => $equipmentItem->currentLocation?->only(['id', 'name']),
            'image_url' => $equipmentItem->image_url,
            'thumbnail_url' => $equipmentItem->thumbnail_url,
        ];
    }
}
