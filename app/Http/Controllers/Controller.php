<?php

namespace App\Http\Controllers;

use App\Models\Station;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

abstract class Controller
{
    /**
     * Flash a success toast on the given redirect.
     */
    protected function withSuccessToast(RedirectResponse $response, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return $response;
    }

    /**
     * Flash a success toast, or a warning toast when the booked van(s) leave without some fitted items
     * (`$loadoutNote`, see VehicleLoadoutAvailability::note).
     */
    protected function withReservationToast(RedirectResponse $response, string $message, ?string $loadoutNote): RedirectResponse
    {
        if ($loadoutNote === null) {
            return $this->withSuccessToast($response, $message);
        }

        Inertia::flash('toast', ['type' => 'warning', 'message' => "{$message} {$loadoutNote}"]);

        return $response;
    }

    /**
     * The authenticated user's active station; 403 unless the user is still a member.
     */
    protected function currentStation(Request $request): Station
    {
        $user = $request->user();
        $station = $user instanceof User ? $user->currentStation : null;

        abort_unless($user instanceof User && $station !== null && $user->belongsToStation($station), 403);

        return $station;
    }
}
