<?php

namespace App\Actions\Users;

use App\Actions\Stations\EnsureStationManagerContinuity;
use App\Actions\Stations\OpenReservationResponsibilities;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteUser
{
    public function __construct(
        private EnsureAdministratorContinuity $administratorContinuity,
        private RevokeUserSessions $revokeUserSessions,
        private RecordUserManagementEvent $recordEvent,
        private EnsureStationManagerContinuity $stationManagerContinuity,
        private OpenReservationResponsibilities $openReservationResponsibilities,
    ) {}

    /**
     * Delete the user.
     */
    public function handle(User $user, ?User $actor = null): void
    {
        DB::transaction(function () use ($user, $actor): void {
            $lockedUser = User::query()
                ->lockForUpdate()
                ->whereKey($user->getKey())
                ->firstOrFail();

            $this->ensureNoStationResponsibilities($lockedUser, $actor);
            $this->administratorContinuity->deleting($lockedUser);
            $this->revokeUserSessions->handle($lockedUser);
            $this->recordEvent->handle(
                $actor,
                $lockedUser,
                'deleted',
                __('Permanently deleted the account.'),
            );
            $lockedUser->notifications()->delete();
            $this->stationManagerContinuity->archiveStationsOnlyUsedBy($lockedUser);
            Reservation::query()->where('responsible_user_id', $lockedUser->getKey())->toBase()->update(['responsible_user_id' => null]);
            Reservation::query()->where('requested_by_id', $lockedUser->getKey())->toBase()->update(['requested_by_id' => null]);
            $lockedUser->delete();
        });
    }

    /**
     * The only active manager of a shared station and users still responsible for open reservations or equipment cannot be deleted.
     *
     * A station whose only member is the deleted account is archived instead (nobody else can reach it).
     * Self-service deletion reports under `password` (profile form); admin deletion under `user`.
     */
    private function ensureNoStationResponsibilities(User $user, ?User $actor): void
    {
        $isSelfService = $actor !== null && $actor->is($user);
        $errorKey = $isSelfService ? 'password' : 'user';
        $station = $this->stationManagerContinuity->stationRelyingOn($user);

        if ($station !== null) {
            throw ValidationException::withMessages([
                $errorKey => $isSelfService
                    ? "Vous êtes le seul responsable actif de la station « {$station->name} » : nommez un autre responsable dans les paramètres de la station (ou demandez à un administrateur de le faire dans Administration → Stations) avant de supprimer votre compte."
                    : "Ce compte est le seul responsable actif de la station « {$station->name} » : un autre responsable doit d’abord être nommé, dans les paramètres de la station ou par un administrateur dans Administration → Stations.",
            ]);
        }

        if ($this->openReservationResponsibilities->exists($user)) {
            throw ValidationException::withMessages([
                $errorKey => $isSelfService
                    ? 'Annulez ou réglez d’abord vos réservations et gardes de matériel actives avant de supprimer votre compte.'
                    : 'Ce compte a encore des réservations ou des gardes de matériel actives : annulez-les ou réglez-les d’abord.',
            ]);
        }
    }
}
