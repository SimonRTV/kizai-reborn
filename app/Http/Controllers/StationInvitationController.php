<?php

namespace App\Http\Controllers;

use App\Actions\Stations\AcceptStationInvitation;
use App\Actions\Stations\InviteStationMember;
use App\Actions\Stations\ResendStationInvitation;
use App\Actions\Stations\RevokeStationInvitation;
use App\Http\Requests\Stations\StoreStationInvitationRequest;
use App\Http\Requests\Stations\UpdateStationMemberRequest;
use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class StationInvitationController extends Controller
{
    public function store(StoreStationInvitationRequest $request, InviteStationMember $inviteStationMember): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $inviteStationMember->handle($this->currentStation($request), $actor, $request->payload());

        return $this->withSuccessToast(back(), 'Invitation envoyée.');
    }

    public function show(Request $request, StationInvitation $stationInvitation): Response
    {
        abort_unless($stationInvitation->isPending(), 410);

        $user = $request->user();

        if (! $user instanceof User || ! $user->hasVerifiedEmail()) {
            $request->session()->put('pending_invitation_url', $request->fullUrl());
        }

        $registrationUrl = Features::enabled(Features::registration()) && Route::has('register')
            ? route('register', absolute: false)
            : null;
        $emailMatches = $user instanceof User
            && User::normalizeEmail($user->email) === User::normalizeEmail($stationInvitation->email);

        return Inertia::render('invitations/Show', [
            'invitation' => [
                'station' => ['name' => $stationInvitation->station->name],
                'email' => $stationInvitation->email,
                'role' => $stationInvitation->role->value,
                'expires_at' => $stationInvitation->expires_at->toIso8601String(),
            ],
            'acceptUrl' => URL::temporarySignedRoute(
                'invitations.accept',
                $stationInvitation->expires_at,
                ['station_invitation' => $stationInvitation->id],
            ),
            'isAuthenticated' => $user instanceof User,
            'emailMatches' => $emailMatches,
            'currentEmail' => $user instanceof User ? $user->email : null,
            'switchAccountUrl' => $user instanceof User && ! $emailMatches
                ? URL::temporarySignedRoute(
                    'invitations.switch-account',
                    $stationInvitation->expires_at,
                    ['station_invitation' => $stationInvitation->id],
                )
                : null,
            'registrationEnabled' => $registrationUrl !== null,
            'registrationUrl' => $registrationUrl,
            'loginUrl' => route('login', absolute: false),
        ]);
    }

    public function accept(Request $request, StationInvitation $stationInvitation, AcceptStationInvitation $acceptStationInvitation): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $invitation = $acceptStationInvitation->handle($stationInvitation, $user);

        return $this->withSuccessToast(to_route('dashboard'), "Vous avez rejoint {$invitation->station->name}.");
    }

    /**
     * Sign out an account that is not the invited one and send it to the login page, keeping the invitation pending.
     */
    public function switchAccount(Request $request, StationInvitation $stationInvitation): RedirectResponse
    {
        abort_unless($stationInvitation->isPending(), 410);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('pending_invitation_url', URL::temporarySignedRoute(
            'invitations.show',
            $stationInvitation->expires_at,
            ['station_invitation' => $stationInvitation->id],
        ));

        return to_route('login');
    }

    /**
     * Send a pending or expired invitation again; managers may only resend invitations they could have created.
     */
    public function resend(Request $request, StationInvitation $stationInvitation, ResendStationInvitation $resendStationInvitation): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->current_station_id === $stationInvitation->station_id, 404);
        Gate::authorize('manageMembers', $stationInvitation->station);
        abort_unless(in_array($stationInvitation->role->value, UpdateStationMemberRequest::allowedRoles($user), true), 403);
        $resendStationInvitation->handle($stationInvitation);

        return $this->withSuccessToast(back(), 'Invitation renvoyée.');
    }

    public function destroy(Request $request, StationInvitation $stationInvitation, RevokeStationInvitation $revokeStationInvitation): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->current_station_id === $stationInvitation->station_id, 404);
        Gate::authorize('manageMembers', $stationInvitation->station);
        $revokeStationInvitation->handle($stationInvitation);

        return $this->withSuccessToast(back(), 'Invitation révoquée.');
    }
}
