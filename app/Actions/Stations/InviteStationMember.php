<?php

namespace App\Actions\Stations;

use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\User;
use App\Notifications\StationInvitationNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Invite an e-mail address to join a station and send the signed invitation link.
 */
class InviteStationMember
{
    /**
     * @param  array{email: string, role: string, can_auto_approve?: bool, can_self_service?: bool}  $data
     */
    public function handle(Station $station, User $actor, array $data): StationInvitation
    {
        $email = User::normalizeEmail($data['email']);

        if ($station->users()->where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Cette personne est déjà membre de la station.',
            ]);
        }

        $hasPendingInvitation = $station->invitations()
            ->where('email', $email)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->exists();

        if ($hasPendingInvitation) {
            throw ValidationException::withMessages([
                'email' => 'Une invitation est déjà en attente pour cette adresse e-mail.',
            ]);
        }

        /** @var StationInvitation $invitation */
        $invitation = $station->invitations()->create([
            'email' => $email,
            'role' => $data['role'],
            'can_auto_approve' => $data['can_auto_approve'] ?? false,
            'can_self_service' => $data['can_self_service'] ?? false,
            'invited_by_id' => $actor->id,
            'expires_at' => now()->addDays(self::expiryDays()),
        ]);

        Notification::route('mail', $email)->notify(new StationInvitationNotification($invitation));

        return $invitation;
    }

    /**
     * Validity of an invitation in days (`stations.invitation_expiry_days`, at least one day).
     */
    public static function expiryDays(): int
    {
        return max(1, (int) config('stations.invitation_expiry_days', 7));
    }
}
