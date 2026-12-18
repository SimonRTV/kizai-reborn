<?php

namespace App\Actions\Stations;

use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Join the invited station with the invitation's role and flags.
 */
class AcceptStationInvitation
{
    /** @var array<string, int> */
    private const ROLE_RANKS = ['member' => 1, 'technician' => 2, 'manager' => 3];

    public function __construct(private AssignStationTeamRole $assignStationTeamRole) {}

    /**
     * Returns the accepted invitation with its station loaded.
     */
    public function handle(StationInvitation $invitation, User $user): StationInvitation
    {
        $accepted = DB::transaction(function () use ($invitation, $user): StationInvitation {
            $invitation = StationInvitation::query()
                ->with('station')
                ->lockForUpdate()
                ->findOrFail($invitation->id);

            abort_unless($invitation->isPending(), 410);
            abort_unless($user->hasVerifiedEmail(), 403);

            if (User::normalizeEmail($user->email) !== User::normalizeEmail($invitation->email)) {
                throw ValidationException::withMessages([
                    'invitation' => 'Connectez-vous avec l’adresse e-mail qui a reçu cette invitation.',
                ]);
            }

            $station = $invitation->station;
            $existingMembership = $user->membershipFor($station);
            $role = $invitation->role->value;
            $canAutoApprove = $invitation->can_auto_approve;
            $canSelfService = $invitation->can_self_service;

            if ($existingMembership !== null) {
                $existingRole = (string) $existingMembership->getAttribute('role');

                if ((self::ROLE_RANKS[$existingRole] ?? 0) > self::ROLE_RANKS[$role]) {
                    $role = $existingRole;
                }

                $canAutoApprove = $canAutoApprove || (bool) $existingMembership->getAttribute('can_auto_approve');
                $canSelfService = $canSelfService || (bool) $existingMembership->getAttribute('can_self_service');
            }

            $station->users()->syncWithoutDetaching([
                $user->id => [
                    'role' => $role,
                    'can_auto_approve' => $canAutoApprove,
                    'can_self_service' => $canSelfService,
                ],
            ]);
            $invitation->update(['accepted_by_id' => $user->id, 'accepted_at' => now()]);
            $user->update(['current_station_id' => $station->id]);
            $user->setRelation('currentStation', $station);
            $this->assignStationTeamRole->handle($user);

            return $invitation;
        }, attempts: 3);

        return $accepted;
    }
}
