<?php

namespace App\Http\Controllers;

use App\Actions\Issues\UpcomingReservationsForEquipment;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EquipmentMaintenanceImpactController extends Controller
{
    /**
     * The upcoming reservations that would lose the equipment if its maintenance started now.
     */
    public function __invoke(Request $request, EquipmentItem $equipmentItem, UpcomingReservationsForEquipment $upcomingReservations): JsonResponse
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);
        Gate::authorize('startMaintenance', [EquipmentIssue::class, $equipmentItem]);

        return response()->json([
            'reservations' => $upcomingReservations->handle($equipmentItem)
                ->map(fn (Reservation $reservation): array => [
                    'id' => $reservation->id,
                    'title' => $reservation->title,
                    'status' => $reservation->status->value,
                    'starts_at' => $reservation->starts_at->toIso8601String(),
                    'ends_at' => $reservation->ends_at->toIso8601String(),
                    'responsible_user' => $reservation->responsibleUser?->only(['id', 'name']),
                ])
                ->values(),
        ]);
    }
}
