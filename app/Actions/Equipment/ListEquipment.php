<?php

namespace App\Actions\Equipment;

use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentItem;
use App\Models\Station;
use Illuminate\Database\Eloquent\Builder;

/**
 * The filtered catalogue of a station, shared by the catalogue page and its CSV export.
 *
 * @phpstan-type EquipmentFilters array{search: string|null, category: string|null, location: string|null, lifecycle: string|null, custody: string|null, without: string|null, view: string}
 */
class ListEquipment
{
    /** Lifecycle filter value that also lists retired equipment. */
    public const ALL_LIFECYCLES = 'all';

    /**
     * Retired equipment is hidden unless the lifecycle filter asks for it ("all" or "retired").
     *
     * @param  EquipmentFilters  $filters
     * @return Builder<EquipmentItem>
     */
    public function query(Station $station, array $filters): Builder
    {
        return EquipmentItem::query()
            ->where('station_id', $station->id)
            ->when($filters['search'] !== null, function (Builder $query) use ($filters): void {
                $pattern = '%'.$filters['search'].'%';
                $query->where(fn (Builder $query) => $query
                    ->where('asset_tag', 'like', $pattern)
                    ->orWhere('name', 'like', $pattern)
                    ->orWhere('manufacturer', 'like', $pattern)
                    ->orWhere('model', 'like', $pattern)
                    ->orWhere('serial_number', 'like', $pattern));
            })
            ->when($filters['category'] !== null, fn (Builder $query) => $query->where('equipment_category_id', (int) $filters['category']))
            ->when($filters['location'] !== null, fn (Builder $query) => $query->where('current_location_id', (int) $filters['location']))
            ->when($filters['lifecycle'] === null, fn (Builder $query) => $query->where('lifecycle_status', '!=', EquipmentLifecycleStatus::Retired))
            ->when(
                $filters['lifecycle'] !== null && $filters['lifecycle'] !== self::ALL_LIFECYCLES,
                fn (Builder $query) => $query->where('lifecycle_status', $filters['lifecycle']),
            )
            ->when($filters['custody'] !== null, fn (Builder $query) => $query->where('custody_status', $filters['custody']))
            ->when(in_array($filters['without'], ['category', 'both'], true), fn (Builder $query) => $query->whereNull('equipment_category_id'))
            ->when(in_array($filters['without'], ['location', 'both'], true), fn (Builder $query) => $query->whereNull('current_location_id'))
            ->orderBy('asset_tag')
            ->orderBy('id');
    }
}
