<?php

namespace App\Actions\Stations;

use App\Models\StationInvitation;

/**
 * Revoke an invitation; the row is kept for history.
 */
class RevokeStationInvitation
{
    public function handle(StationInvitation $invitation): void
    {
        $invitation->update(['revoked_at' => now()]);
    }
}
