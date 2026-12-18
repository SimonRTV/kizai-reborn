<?php

namespace App\Actions\Users;

use App\Actions\Stations\EnsureStationManagerContinuity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DisableUser
{
    public function __construct(
        private EnsureAdministratorContinuity $administratorContinuity,
        private RevokeUserSessions $revokeUserSessions,
        private RecordUserManagementEvent $recordEvent,
        private EnsureStationManagerContinuity $stationManagerContinuity,
    ) {}

    /**
     * Suspend the account, unless it is the last Administrator or the only active manager of a shared station.
     */
    public function handle(User $user, ?User $actor = null): User
    {
        return DB::transaction(function () use ($user, $actor): User {
            $lockedUser = User::query()
                ->lockForUpdate()
                ->whereKey($user->getKey())
                ->firstOrFail();

            if ($lockedUser->disabled_at !== null) {
                return $lockedUser;
            }

            $this->administratorContinuity->disabling($lockedUser);
            $station = $this->stationManagerContinuity->stationRelyingOn($lockedUser);

            if ($station !== null) {
                throw ValidationException::withMessages([
                    'user' => "Ce compte est le seul responsable actif de la station « {$station->name} » : un autre responsable doit d’abord être nommé, dans les paramètres de la station ou par un administrateur dans Administration → Stations.",
                ]);
            }

            $lockedUser->forceFill(['disabled_at' => now()])->save();
            $this->revokeUserSessions->handle($lockedUser);
            $this->recordEvent->handle(
                $actor,
                $lockedUser,
                'disabled',
                __('Disabled the account and revoked its sessions.'),
            );

            return $lockedUser->refresh();
        });
    }
}
