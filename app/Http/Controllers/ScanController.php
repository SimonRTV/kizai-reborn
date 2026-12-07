<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Reservations\IndivisibleKitMembership;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class ScanController extends Controller
{
    /**
     * A scanned member of an indivisible kit (a van's fitted loadout) points to its kit (and van): it only leaves with it.
     */
    public function showEquipment(Request $request, EquipmentItem $equipmentItem, CheckoutCart $checkoutCart, IndivisibleKitMembership $memberships): Response
    {
        $user = $this->stationMember($request, $equipmentItem->station);
        $returnReservation = $this->returnReservation($user, $equipmentItem);
        abort_unless($returnReservation !== null || $user->can(ReservationPolicy::CHECKOUTS_CREATE), 403);
        $equipmentItem->load(['category:id,name', 'currentLocation:id,name', 'attachments']);
        $membership = $memberships->forEquipment($equipmentItem->station, [$equipmentItem->id])[$equipmentItem->id] ?? null;

        return $this->render($user, $request, $equipmentItem->station, $checkoutCart, [
            'type' => 'equipment',
            'id' => $equipmentItem->id,
            'asset_tag' => $equipmentItem->asset_tag,
            'name' => $equipmentItem->name,
            'image_url' => $equipmentItem->image_url,
            'thumbnail_url' => $equipmentItem->thumbnail_url,
            'condition' => $equipmentItem->condition->value,
            'lifecycle_status' => $equipmentItem->lifecycle_status->value,
            'custody_status' => $equipmentItem->custody_status->value,
            'return_reservation_id' => $returnReservation?->id,
            'category' => $equipmentItem->category?->only(['id', 'name']),
            'current_location' => $equipmentItem->currentLocation?->only(['id', 'name']),
            'item_count' => 1,
            'indivisible_kit' => $membership === null ? null : [
                'id' => $membership['kit_id'],
                'asset_tag' => $membership['kit_asset_tag'],
                'name' => $membership['kit_name'],
                'vehicle_plate' => $membership['vehicle_plate'],
                'reason' => $memberships->reason($membership),
            ],
        ]);
    }

    public function showKit(Request $request, Kit $kit, CheckoutCart $checkoutCart): Response
    {
        $user = $this->stationMember($request, $kit->station);
        abort_unless($user->can(ReservationPolicy::CHECKOUTS_CREATE), 403);
        $kit->load([
            'attachments',
            'homeLocation:id,name',
            'equipmentItems' => fn ($query) => $query->with('attachments')->orderBy('asset_tag'),
        ]);

        return $this->render($user, $request, $kit->station, $checkoutCart, [
            'type' => 'kit',
            'id' => $kit->id,
            'asset_tag' => $kit->asset_tag,
            'name' => $kit->name,
            'image_url' => $kit->image_url,
            'thumbnail_url' => $kit->thumbnail_url,
            'archived_at' => $kit->archived_at?->toIso8601String(),
            'home_location' => $kit->homeLocation?->only(['id', 'name']),
            'item_count' => $kit->equipmentItems->count(),
            'equipment_items' => $kit->equipmentItems->map(fn (EquipmentItem $equipmentItem): array => [
                'id' => $equipmentItem->id,
                'asset_tag' => $equipmentItem->asset_tag,
                'name' => $equipmentItem->name,
                'image_url' => $equipmentItem->image_url,
                'thumbnail_url' => $equipmentItem->thumbnail_url,
                'condition' => $equipmentItem->condition->value,
                'lifecycle_status' => $equipmentItem->lifecycle_status->value,
                'custody_status' => $equipmentItem->custody_status->value,
            ])->values()->all(),
        ]);
    }

    private function returnReservation(User $user, EquipmentItem $equipment): ?Reservation
    {
        if ($equipment->custody_status !== EquipmentCustodyStatus::CheckedOut || $user->current_station_id !== $equipment->station_id) {
            return null;
        }

        $reservation = $equipment->station->reservations()
            ->whereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending])
            ->whereHas('items', fn ($items) => $items->where('equipment_item_id', $equipment->id)->where('status', ReservationItemStatus::Issued))
            ->first();

        return $reservation !== null && $user->can('returnEquipment', $reservation) && $user->can('view', $reservation)
            ? $reservation
            : null;
    }

    private function stationMember(Request $request, Station $station): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->belongsToStation($station), 404);

        return $user;
    }

    /** @param  array<string, mixed>  $target */
    private function render(User $user, Request $request, Station $station, CheckoutCart $checkoutCart, array $target): Response
    {
        Head::title("Scanné : {$target['asset_tag']}");

        return Inertia::render('checkouts/Scan', [
            'target' => $target,
            'station' => $station->only(['id', 'name']),
            'requiresStationSwitch' => $user->current_station_id !== $station->id
                || $checkoutCart->belongsToAnotherStation($request, $station),
        ]);
    }
}
