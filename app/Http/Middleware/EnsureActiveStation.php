<?php

namespace App\Http\Middleware;

use App\Models\Station;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Require an active station membership for station-scoped routes.
 *
 * Resolves (and persists) the user's current station. Users without a station are sent to the station
 * creation page when they may create one, otherwise to the dashboard onboarding state (never to a 403);
 * JSON clients receive a 409.
 */
class EnsureActiveStation
{
    public const NO_STATION_MESSAGE = 'Vous n’êtes membre d’aucune station pour le moment. Demandez à un responsable de vous inviter.';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->resolveCurrentStation() === null) {
            abort_if($request->expectsJson(), 409, 'Aucune station active.');

            if ($user instanceof User && Route::has('stations.create') && $user->can('create', Station::class)) {
                return to_route('stations.create');
            }

            Inertia::flash('toast', ['type' => 'info', 'message' => self::NO_STATION_MESSAGE]);

            return to_route('dashboard');
        }

        return $next($request);
    }
}
