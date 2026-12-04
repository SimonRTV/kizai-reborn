<?php

namespace App\Http\Controllers;

use App\Actions\Reservations\PrepareReservationItems;
use App\Actions\Reservations\ResetReservationPreparation;
use App\Enums\ReservationItemStatus;
use App\Http\Requests\Reservations\StoreReservationPackingScanRequest;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class ReservationPackingController extends Controller
{
    /**
     * Mobile packing list of the lines still reserved.
     */
    public function show(Request $request, Reservation $reservation): Response
    {
        $station = $this->currentStation($request);
        abort_unless($reservation->station_id === $station->id, 404);
        Gate::authorize('pack', $reservation);

        $reservation->load(['responsibleUser:id,name', 'vehicle:id,plate,equipment_item_id', 'vehicle.equipmentItem:id,name', 'items' => fn ($query) => $query
            ->where('status', ReservationItemStatus::Reserved)
            ->with(['equipmentItem.currentLocation', 'equipmentItem.attachments', 'sourceKit:id,name', 'preparedBy:id,name'])]);
        $reservation->items->each(function (ReservationItem $item): void {
            $item->equipmentItem->makeHidden('attachments');
            $item->sourceKit?->withoutAppends();
        });
        $reservation->vehicle?->equipmentItem->withoutAppends();

        // With a van, the packing list doubles as its loading checklist (fitted loadout and extra load).
        Head::title($reservation->vehicle !== null
            ? "Charger {$reservation->vehicle->plate} · {$reservation->title}"
            : "Préparer {$reservation->title}");

        return Inertia::render('reservations/Packing', [
            'reservation' => $reservation,
            'timezone' => $station->timezone,
        ]);
    }

    /**
     * Record one scanned code and return the packing progress (422 `code` for unexpected equipment).
     */
    public function store(StoreReservationPackingScanRequest $request, Reservation $reservation, PrepareReservationItems $prepare): JsonResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);
        /** @var User $user */
        $user = $request->user();
        $reservation = $prepare->handle($reservation, $user, $request->code());

        return response()->json($this->progress($reservation));
    }

    public function destroy(Request $request, Reservation $reservation, ResetReservationPreparation $reset): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($reservation->station_id === $station->id, 404);
        Gate::authorize('pack', $reservation);
        /** @var User $user */
        $user = $request->user();
        $reset->handle($reservation, $user);

        return $this->withSuccessToast(back(), 'Préparation réinitialisée.');
    }

    /**
     * @return array{items: list<array{id: int, equipment_item_id: string, prepared_at: string|null, prepared_by: array<string, mixed>|null}>, prepared_count: int, remaining_count: int}
     */
    private function progress(Reservation $reservation): array
    {
        $items = $reservation->items
            ->where('status', ReservationItemStatus::Reserved)
            ->map(fn (ReservationItem $item): array => [
                'id' => $item->id,
                'equipment_item_id' => $item->equipment_item_id,
                'prepared_at' => $item->prepared_at?->toIso8601String(),
                'prepared_by' => $item->preparedBy?->only(['id', 'name']),
            ])
            ->values();

        return [
            'items' => array_values($items->all()),
            'prepared_count' => $items->whereNotNull('prepared_at')->count(),
            'remaining_count' => $items->whereNull('prepared_at')->count(),
        ];
    }
}
