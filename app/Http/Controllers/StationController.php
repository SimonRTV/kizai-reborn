<?php

namespace App\Http\Controllers;

use App\Actions\Stations\BuildStationSettingsSections;
use App\Actions\Stations\CreateStation;
use App\Actions\Stations\InviteStationMember;
use App\Actions\Stations\RemoveStationMember;
use App\Actions\Stations\SwitchStation;
use App\Actions\Stations\UpdateStationMember;
use App\Enums\MembershipRole;
use App\Http\Requests\Stations\StoreStationRequest;
use App\Http\Requests\Stations\UpdateStationMemberRequest;
use App\Http\Requests\Stations\UpdateStationRequest;
use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class StationController extends Controller
{
    public function create(): Response
    {
        Gate::authorize('create', Station::class);

        return Inertia::render('stations/Create', [
            'defaultTimezone' => (string) config('stations.default_timezone'),
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function store(StoreStationRequest $request, CreateStation $createStation): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $createStation->handle($user, $request->payload());

        return $this->withSuccessToast(to_route('dashboard'), 'Espace de travail créé.');
    }

    public function switch(Request $request, Station $station, SwitchStation $switchStation): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $switchStation->handle($user, $station);

        return $this->withSuccessToast(to_route('dashboard'), "Station active : {$station->name}.");
    }

    public function edit(Request $request, BuildStationSettingsSections $sections): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('manageMembers', $station);

        /** @var User $actor */
        $actor = $request->user();
        $actorOwnsStation = $actor->ownsStation($station);
        $canUpdateStation = $actor->can('update', $station);

        $members = $station->users()->orderBy('name')->get()->map(function (User $user) use ($actorOwnsStation): array {
            $membership = $user->getRelation('pivot');
            $role = (string) $membership->getAttribute('role');

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $role,
                'can_auto_approve' => (bool) $membership->getAttribute('can_auto_approve'),
                'can_self_service' => (bool) $membership->getAttribute('can_self_service'),
                'can_manage' => $actorOwnsStation || $role === 'member',
            ];
        })->values();

        return Inertia::render('stations/Settings', [
            'station' => $station->only(['id', 'name', 'slug', 'timezone', 'self_return_requires_inspection']),
            'members' => $members,
            'invitations' => $station->invitations()
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->latest()
                ->latest('id')
                ->get()
                ->map(fn (StationInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'can_auto_approve' => $invitation->can_auto_approve,
                    'can_self_service' => $invitation->can_self_service,
                    'expires_at' => $invitation->expires_at->toIso8601String(),
                    'is_expired' => ! $invitation->expires_at->isFuture(),
                    'can_resend' => $actorOwnsStation || $invitation->role === MembershipRole::Member,
                ])
                ->values(),
            'invitationExpiryDays' => InviteStationMember::expiryDays(),
            'sections' => $sections->handle($actor),
            'timezones' => $canUpdateStation ? timezone_identifiers_list() : [],
            'canManageMembers' => $actor->managesStation($station),
            'canUpdateStation' => $canUpdateStation,
        ]);
    }

    public function update(UpdateStationRequest $request): RedirectResponse
    {
        $this->currentStation($request)->update($request->payload());

        return $this->withSuccessToast(back(), 'Paramètres de la station mis à jour.');
    }

    public function updateMember(UpdateStationMemberRequest $request, User $user, UpdateStationMember $updateStationMember): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $updateStationMember->handle($this->currentStation($request), $actor, $user, $request->payload());

        return $this->withSuccessToast(back(), 'Accès du membre mis à jour.');
    }

    public function removeMember(Request $request, User $user, RemoveStationMember $removeStationMember): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($user->belongsToStation($station), 404);
        Gate::authorize('manageMember', [$station, $user]);

        /** @var User $actor */
        $actor = $request->user();
        $removeStationMember->handle($station, $actor, $user);

        return $this->withSuccessToast(back(), 'Membre retiré de la station.');
    }
}
