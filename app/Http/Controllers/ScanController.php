<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Reservations\IndivisibleKitMembership;
use App\Models\EquipmentItem;
use App\Models\Kit;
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
        $user = $this->authorizeScan($request, $equipmentItem->station);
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
        $user = $this->authorizeScan($request, $kit->station);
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

    /**
     * Assets of stations the user does not belong to are hidden (404); members still need the checkout permission.
     */
    private function authorizeScan(Request $request, Station $station): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->belongsToStation($station), 404);
        abort_unless($user->can(ReservationPolicy::CHECKOUTS_CREATE), 403);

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
