<?php

namespace App\Http\Controllers;

use App\Actions\Stations\SwitchStation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class NotificationOpenController extends Controller
{
    /**
     * Open an inbox notification: mark it read, switch to its station and follow its action path.
     *
     * Only the authenticated user's workspace notifications can be opened (404 otherwise).
     */
    public function __invoke(Request $request, SwitchStation $switchStation, string $notification): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $item = $user->notifications()->where('type', 'workspace')->whereKey($notification)->firstOrFail();

        if ($item->read_at === null) {
            $item->markAsRead();
        }

        $data = $item->data;
        $stationId = $data['station_id'] ?? null;

        if (is_int($stationId) || (is_string($stationId) && ctype_digit($stationId))) {
            $station = $user->stations()->whereNull('stations.archived_at')->whereKey((int) $stationId)->first();

            if (! $station instanceof Station) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'Vous n’avez plus accès à la station de cette notification.']);

                return to_route('notifications.index');
            }

            if ($user->current_station_id !== $station->id) {
                $switchStation->handle($user, $station);
            }
        }

        $actionPath = $data['action_path'] ?? null;

        if (is_string($actionPath) && self::isLocalPath($actionPath)) {
            return redirect($actionPath);
        }

        return to_route('dashboard');
    }

    private static function isLocalPath(string $path): bool
    {
        return str_starts_with($path, '/')
            && ! str_starts_with($path, '//')
            && preg_match('/[\\\\\x00-\x20\x7F]/', $path) !== 1;
    }
}
