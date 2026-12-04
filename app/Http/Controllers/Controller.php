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
