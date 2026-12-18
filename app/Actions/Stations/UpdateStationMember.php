<?php

namespace App\Actions\Stations;

use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Change a member's station role and flags, keeping at least one manager whose account is not suspended.
 */
class UpdateStationMember
{
    public function __construct(private EnsureStationManagerContinuity $stationManagerContinuity) {}

    /**
     * @param  array{role: string, can_auto_approve: bool, can_self_service: bool}  $data
     */
    public function handle(Station $station, User $actor, User $member, array $data): void
    {
        DB::transaction(function () use ($station, $actor, $member, $data): void {
            Station::query()->lockForUpdate()->findOrFail($station->id);
            Gate::forUser($actor)->authorize('manageMember', [$station, $member]);

            /** @var User $membershipUser */
            $membershipUser = $station->users()->whereKey($member->id)->firstOrFail();
            $currentRole = $membershipUser->getRelation('pivot')->getAttribute('role');

            if ($currentRole === MembershipRole::Manager->value && $data['role'] !== MembershipRole::Manager->value
                && ! $this->stationManagerContinuity->hasAnotherActiveManager($station, $member)) {
                throw ValidationException::withMessages([
                    'role' => 'Une station doit conserver au moins un responsable actif.',
                ]);
            }

            $station->users()->updateExistingPivot($member->id, [
                'role' => $data['role'],
                'can_auto_approve' => $data['can_auto_approve'],
                'can_self_service' => $data['can_self_service'],
            ]);
        });
    }
}
