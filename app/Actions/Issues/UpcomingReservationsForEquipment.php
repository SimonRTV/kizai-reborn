<?php

namespace App\Actions\Issues;

use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Requested or approved reservations that still expect to pick up the given equipment.
 *
 * Used to warn before taking equipment out of service and to tell the crews concerned afterwards.
 */
class UpcomingReservationsForEquipment
{
    /**
     * @param  CarbonInterface|null  $until  Only reservations starting before this moment (the expected return of the equipment), in any timezone.
     * @return Collection<int, Reservation>
     */
    public function handle(EquipmentItem $equipmentItem, ?CarbonInterface $until = null): Collection
    {
        $untilUtc = $until === null ? null : CarbonImmutable::instance($until)->utc();

        return Reservation::query()
            ->where('station_id', $equipmentItem->station_id)
            ->whereIn('status', [ReservationStatus::Requested, ReservationStatus::Approved])
            ->where('ends_at', '>', now())
            ->when($untilUtc !== null, fn (Builder $query) => $query->where('starts_at', '<=', $untilUtc))
            ->whereHas('items', fn (Builder $query) => $query
                ->where('equipment_item_id', $equipmentItem->id)
                ->where('status', ReservationItemStatus::Reserved))
            ->with(['station', 'requestedBy', 'responsibleUser'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }
}
