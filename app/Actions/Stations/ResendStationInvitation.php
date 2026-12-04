<?php

namespace App\Actions\Stations;

use App\Models\StationInvitation;
use App\Notifications\StationInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Send a pending or expired invitation again with a fresh expiry.
 */
class ResendStationInvitation
{
    /**
     * Accepted and revoked invitations are gone (404); the invitee must not have joined or been re-invited meanwhile.
     */
    public function handle(StationInvitation $invitation): StationInvitation
    {
        return DB::transaction(function () use ($invitation): StationInvitation {
            $invitation = StationInvitation::query()
                ->with('station')
                ->lockForUpdate()
                ->findOrFail($invitation->id);

            abort_unless($invitation->accepted_at === null && $invitation->revoked_at === null, 404);

            $station = $invitation->station;

            if ($station->users()->where('email', $invitation->email)->exists()) {
                throw ValidationException::withMessages([
                    'invitation' => 'Cette personne est déjà membre de la station.',
                ]);
            }

            $hasOtherPendingInvitation = $station->invitations()
                ->whereKeyNot($invitation->id)
                ->where('email', $invitation->email)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->exists();

            if ($hasOtherPendingInvitation) {
                throw ValidationException::withMessages([
                    'invitation' => 'Une invitation plus récente est déjà en attente pour cette adresse e-mail.',
                ]);
            }

            $invitation->update(['expires_at' => now()->addDays(InviteStationMember::expiryDays())]);

            Notification::route('mail', $invitation->email)->notify(new StationInvitationNotification($invitation));

            return $invitation;
        }, attempts: 3);
    }
}
