<?php

namespace App\Http\Controllers;

use App\Actions\Equipment\QrCodeGenerator;
use App\Enums\EquipmentLifecycleStatus;
use App\Http\Requests\Catalog\PrintQrLabelsRequest;
use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class QrLabelController extends Controller
{
    public function index(Request $request): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('printLabels', EquipmentItem::class);

        return Inertia::render('qr-labels/Index', [
            'equipment' => $station->equipmentItems()
                ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
                ->orderBy('asset_tag')
                ->get(['id', 'asset_tag', 'name'])
                ->map(fn (EquipmentItem $equipmentItem): array => $equipmentItem->only(['id', 'asset_tag', 'name']))
                ->values(),
            'kits' => $station->kits()
                ->whereNull('archived_at')
                ->withCount('equipmentItems')
                ->orderBy('asset_tag')
                ->get(['id', 'asset_tag', 'name'])
                ->map(fn (Kit $kit): array => $kit->only(['id', 'asset_tag', 'name', 'equipment_items_count']))
                ->values(),
            'locations' => $this->filterOptions($station->locations()->getQuery(), 'current_location_id'),
            'categories' => $this->filterOptions($station->equipmentCategories()->getQuery(), 'equipment_category_id'),
            'maximumLabels' => PrintQrLabelsRequest::MAXIMUM_LABELS,
        ]);
    }

    /**
     * Locations or categories that hold active equipment, with the number of labels a whole-group print makes.
     *
     * @param  Builder<Location>|Builder<EquipmentCategory>  $query
     * @param  'current_location_id'|'equipment_category_id'  $foreignKey
     * @return list<array{id: int, name: string, equipment_count: int}>
     */
    private function filterOptions(Builder $query, string $foreignKey): array
    {
        /** @var Collection<int, Location|EquipmentCategory> $records */
        $records = $query->orderBy('name')->get(['id', 'name']);
        $counts = EquipmentItem::query()
            ->whereIn($foreignKey, $records->modelKeys())
            ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
            ->groupBy($foreignKey)
            ->selectRaw($foreignKey.' as group_id, count(*) as aggregate')
            ->pluck('aggregate', 'group_id');

        return array_values($records
            ->map(fn (Location|EquipmentCategory $record): array => [
                'id' => $record->id,
                'name' => $record->name,
                'equipment_count' => (int) ($counts[$record->id] ?? 0),
            ])
            ->filter(fn (array $option): bool => $option['equipment_count'] > 0)
            ->all());
    }

    public function print(PrintQrLabelsRequest $request, QrCodeGenerator $qrCodes): Response
    {
        $station = $this->currentStation($request);
        $selection = $request->payload();
        $equipment = $station->equipmentItems()
            ->whereIn('id', $selection['equipment_item_ids'])
            ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag', 'name']);
        $kits = $station->kits()
            ->whereIn('id', $selection['kit_ids'])
            ->whereNull('archived_at')
            ->withCount('equipmentItems')
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag', 'name']);

        $labels = [
            ...$equipment->map(function (EquipmentItem $equipmentItem) use ($qrCodes): array {
                $url = route('scan.equipment.show', $equipmentItem);

                return [
                    'type' => 'Matériel',
                    'asset_tag' => $equipmentItem->asset_tag,
                    'name' => $equipmentItem->name,
                    'detail' => 'Élément suivi individuellement',
                    'url' => $url,
                    'qr_code' => $qrCodes->dataUri($url),
                ];
            })->all(),
            ...$kits->map(function (Kit $kit) use ($qrCodes): array {
                $url = route('scan.kits.show', $kit);
                $count = (int) $kit->getAttribute('equipment_items_count');

                return [
                    'type' => 'Kit',
                    'asset_tag' => $kit->asset_tag,
                    'name' => $kit->name,
                    'detail' => $count === 1 ? '1 élément suivi' : "{$count} éléments suivis",
                    'url' => $url,
                    'qr_code' => $qrCodes->dataUri($url),
                ];
            })->all(),
        ];

        return Inertia::render('qr-labels/Print', [
            'station' => $station->only(['id', 'name']),
            'labels' => $labels,
        ]);
    }
}
