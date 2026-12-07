<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Reservations\IndivisibleKitMembership;
use App\Enums\EquipmentCustodyStatus;
use App\Http\Requests\Checkouts\AddToCartRequest;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CheckoutCartController extends Controller
{
    /**
     * A member of an indivisible kit (a van's fitted loadout) only leaves with its kit: the whole kit is added instead.
     */
    public function storeEquipment(AddToCartRequest $request, EquipmentItem $equipmentItem, CheckoutCart $checkoutCart, IndivisibleKitMembership $memberships): RedirectResponse
    {
        $this->prepareStation($request, $equipmentItem->station, $checkoutCart);
        if ($request->boolean('scanned') && $equipmentItem->custody_status === EquipmentCustodyStatus::CheckedOut) {
            return to_route('scan.equipment.show', $equipmentItem);
        }

        $membership = $memberships->forEquipment($equipmentItem->station, [$equipmentItem->id])[$equipmentItem->id] ?? null;
        $kit = $membership === null ? null : Kit::query()->find($membership['kit_id']);

        if ($membership !== null && $kit instanceof Kit) {
            $checkoutCart->addKit($request, $kit);
            $holder = $membership['vehicle_plate'] !== null
                ? "de la dotation du véhicule {$membership['vehicle_plate']} : le véhicule complet"
                : "du kit indivisible « {$kit->name} » : le kit complet";

            return $this->withSuccessToast($this->destination($request), "{$equipmentItem->asset_tag} fait partie {$holder} ({$kit->asset_tag}) a été ajouté au panier de sortie.");
        }

        $checkoutCart->addEquipment($request, $equipmentItem);

        return $this->withSuccessToast($this->destination($request), "{$equipmentItem->asset_tag} ajouté au panier de sortie.");
    }

    public function storeKit(AddToCartRequest $request, Kit $kit, CheckoutCart $checkoutCart): RedirectResponse
    {
        $this->prepareStation($request, $kit->station, $checkoutCart);
        $checkoutCart->addKit($request, $kit);

        return $this->withSuccessToast($this->destination($request), "{$kit->asset_tag} ajouté au panier de sortie.");
    }

    public function destroyEquipment(Request $request, EquipmentItem $equipmentItem, CheckoutCart $checkoutCart): RedirectResponse
    {
        abort_unless($equipmentItem->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('useQrCheckout', Reservation::class);
        $checkoutCart->removeEquipment($request, $equipmentItem);

        return $this->withSuccessToast($this->destination($request), "{$equipmentItem->asset_tag} retiré du panier de sortie.");
    }

    public function destroyKit(Request $request, Kit $kit, CheckoutCart $checkoutCart): RedirectResponse
    {
        abort_unless($kit->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('useQrCheckout', Reservation::class);
        $checkoutCart->removeKit($request, $kit);

        return $this->withSuccessToast($this->destination($request), "{$kit->asset_tag} retiré du panier de sortie.");
    }

    public function destroy(Request $request, CheckoutCart $checkoutCart): RedirectResponse
    {
        $this->currentStation($request);
        Gate::authorize('useQrCheckout', Reservation::class);
        $checkoutCart->clear($request);

        return $this->withSuccessToast(to_route('checkouts.create'), 'Panier de sortie vidé.');
    }

    private function destination(Request $request): RedirectResponse
    {
        return $request->boolean('continue_browsing') ? back() : to_route('checkouts.create');
    }

    /**
     * Adding an asset of another station (or while the cart holds another station's assets) switches the active
     * station and replaces the cart, but only after the user confirmed it with `replace_station`.
     */
    private function prepareStation(AddToCartRequest $request, Station $station, CheckoutCart $checkoutCart): void
    {
        /** @var User $user */
        $user = $request->user();
        $requiresSwitch = $user->current_station_id !== $station->id
            || $checkoutCart->belongsToAnotherStation($request, $station);

        if ($requiresSwitch && ! $request->confirmsStationReplacement()) {
            throw ValidationException::withMessages([
                'station' => "Passez à {$station->name} et remplacez le panier de sortie actuel pour ajouter ce matériel.",
            ]);
        }

        if ($requiresSwitch) {
            $checkoutCart->clear($request);
            $user->update(['current_station_id' => $station->id]);
        }
    }
}
