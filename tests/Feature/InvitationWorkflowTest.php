<?php

namespace Tests\Feature;

use App\Models\StationInvitation;
use App\Models\User;
use App\Notifications\StationInvitationNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class InvitationWorkflowTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_managers_invite_members_and_the_signed_invitation_is_mailed(): void
    {
        Notification::fake();
        $station = $this->createStation(['name' => 'Studio Lac']);
        $manager = $this->createStationMember($station, 'manager');

        $this->actingAs($manager)
            ->post(route('station.invitations.store'), [
                'email' => '  Crew@Example.com ',
                'role' => 'member',
                'can_auto_approve' => '1',
                'can_self_service' => '0',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Invitation envoyée.']);

        $invitation = StationInvitation::query()->sole();
        $this->assertSame('crew@example.com', $invitation->email);
        $this->assertSame($station->id, $invitation->station_id);
        $this->assertSame($manager->id, $invitation->invited_by_id);
        $this->assertTrue($invitation->can_auto_approve);
        $this->assertFalse($invitation->can_self_service);
        $this->assertTrue($invitation->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));

        Notification::assertSentOnDemand(
            StationInvitationNotification::class,
            function (StationInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($invitation): bool {
                $mail = $notification->toMail($notifiable);

                return $notifiable->routes['mail'] === 'crew@example.com'
                    && $notification->invitation->is($invitation)
                    && $channels === ['mail']
                    && $mail->subject === 'Invitation à rejoindre Studio Lac'
                    && $mail->greeting === 'Vous avez reçu une invitation Kizai'
                    && $mail->actionText === 'Consulter l’invitation'
                    && $mail->outroLines === ['Cette invitation expire dans 7 jours.']
                    && str_contains((string) $mail->actionUrl, '/invitations/'.$invitation->id)
                    && str_contains((string) $mail->actionUrl, 'signature=');
            },
        );
    }

    public function test_the_invitation_mail_states_the_configured_expiry(): void
    {
        config(['stations.invitation_expiry_days' => 3]);
        $station = $this->createStation();
        $invitation = StationInvitation::factory()->for($station)->create();

        $mail = (new StationInvitationNotification($invitation))->toMail(new AnonymousNotifiable);

        $this->assertSame(['Cette invitation expire dans 3 jours.'], $mail->outroLines);

        config(['stations.invitation_expiry_days' => 1]);
        $this->assertSame(['Cette invitation expire dans un jour.'], (new StationInvitationNotification($invitation))->toMail(new AnonymousNotifiable)->outroLines);
    }

    public function test_managers_invite_any_role_and_technicians_cannot_invite(): void
    {
        Notification::fake();
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $technician = $this->createStationMember($station, 'technician');

        $this->actingAs($technician)
            ->post(route('station.invitations.store'), ['email' => 'crew@example.com', 'role' => 'member'])
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(route('station.invitations.store'), ['email' => 'boss@example.com', 'role' => 'manager'])
            ->assertSessionHasNoErrors();
        $this->post(route('station.invitations.store'), ['email' => 'desk@example.com', 'role' => 'technician'])
            ->assertSessionHasNoErrors();
        $this->post(route('station.invitations.store'), ['email' => 'former@example.com', 'role' => 'owner'])
            ->assertSessionHasErrors('role');

        $this->assertSame(
            ['boss@example.com' => 'manager', 'desk@example.com' => 'technician'],
            StationInvitation::query()->orderBy('email')->get()->mapWithKeys(fn (StationInvitation $invitation): array => [$invitation->email => $invitation->role->value])->all(),
        );
    }

    public function test_duplicate_invitations_and_existing_members_are_rejected(): void
    {
        Notification::fake();
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'member', userAttributes: ['email' => 'member@example.com']);
        StationInvitation::factory()->for($station)->create(['email' => 'pending@example.com', 'expires_at' => now()->addDay()]);
        StationInvitation::factory()->for($station)->create(['email' => 'expired@example.com', 'expires_at' => now()->subDay()]);

        $this->actingAs($owner)
            ->post(route('station.invitations.store'), ['email' => 'MEMBER@example.com', 'role' => 'member'])
            ->assertSessionHasErrors(['email' => 'Cette personne est déjà membre de la station.']);

        $this->post(route('station.invitations.store'), ['email' => 'pending@example.com', 'role' => 'member'])
            ->assertSessionHasErrors(['email' => 'Une invitation est déjà en attente pour cette adresse e-mail.']);

        $this->post(route('station.invitations.store'), ['email' => 'expired@example.com', 'role' => 'member'])
            ->assertSessionHasNoErrors();

        $this->post(route('station.invitations.store'), ['email' => 'pas-une-adresse', 'role' => 'member'])
            ->assertSessionHasErrors(['email' => 'Le champ adresse e-mail doit être une adresse e-mail valide.']);

        Notification::assertSentOnDemandTimes(StationInvitationNotification::class, 1);
    }

    public function test_invitation_creation_is_throttled(): void
    {
        Notification::fake();
        $owner = $this->createStationMember(role: 'manager');
        $this->actingAs($owner);

        foreach (range(1, 10) as $attempt) {
            $this->post(route('station.invitations.store'), ['email' => "crew{$attempt}@example.com", 'role' => 'member'])
                ->assertSessionHasNoErrors();
        }

        $this->post(route('station.invitations.store'), ['email' => 'crew11@example.com', 'role' => 'member'])
            ->assertTooManyRequests();
    }

    public function test_a_signed_invitation_requires_a_verified_account_with_the_invited_email(): void
    {
        $station = $this->createStation(['name' => 'Studio Invité']);
        $owner = $this->createStationMember($station, 'manager');
        $invitation = StationInvitation::factory()->for($station)->create([
            'email' => 'crew@example.com',
            'role' => 'member',
            'can_auto_approve' => true,
            'can_self_service' => true,
            'invited_by_id' => $owner->id,
            'expires_at' => now()->addDays(7),
        ]);
        $url = URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);
        $acceptUrl = URL::temporarySignedRoute('invitations.accept', now()->addDays(7), ['station_invitation' => $invitation]);

        $this->get($url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('invitations/Show')
                ->where('invitation.station.name', 'Studio Invité')
                ->where('invitation.email', 'crew@example.com')
                ->where('invitation.role', 'member')
                ->where('isAuthenticated', false)
                ->where('emailMatches', false)
                ->where('registrationEnabled', false)
                ->where('registrationUrl', null)
                ->has('acceptUrl'));
        $this->assertSame($url, session('pending_invitation_url'));

        $unverified = User::factory()->unverified()->create(['email' => 'crew@example.com']);
        $this->actingAs($unverified)->post($acceptUrl)->assertRedirect(route('verification.notice'));

        $wrongUser = User::factory()->create(['email' => 'other@example.com']);
        $this->actingAs($wrongUser)
            ->post($acceptUrl)
            ->assertSessionHasErrors(['invitation' => 'Connectez-vous avec l’adresse e-mail qui a reçu cette invitation.']);
        $this->actingAs($wrongUser)
            ->get($url)
            ->assertInertia(fn (Assert $page) => $page->where('isAuthenticated', true)->where('emailMatches', false));

        $unverified->markEmailAsVerified();
        $this->actingAs($unverified)
            ->post($acceptUrl)
            ->assertRedirect(route('dashboard'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Vous avez rejoint Studio Invité.']);

        $membership = $station->users()->whereKey($unverified->id)->firstOrFail()->getRelation('pivot');
        $this->assertSame('member', $membership->getAttribute('role'));
        $this->assertTrue((bool) $membership->getAttribute('can_auto_approve'));
        $this->assertTrue((bool) $membership->getAttribute('can_self_service'));
        $this->assertSame($station->id, $unverified->fresh()->current_station_id);
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertSame($unverified->id, $invitation->fresh()->accepted_by_id);
        $this->assertTrue($unverified->fresh()->hasRole((string) config('stations.team_role')));

        $this->actingAs($unverified)->post($acceptUrl)->assertGone();
    }

    public function test_expired_and_unsigned_invitation_links_are_rejected(): void
    {
        $invitation = StationInvitation::factory()->create(['expires_at' => now()->subMinute()]);

        $this->get(route('invitations.show', $invitation))->assertForbidden();
        $url = URL::temporarySignedRoute('invitations.show', now()->addMinute(), ['station_invitation' => $invitation]);
        $this->get($url)->assertGone();
    }

    public function test_a_revoked_invitation_cannot_create_a_station_membership(): void
    {
        $user = User::factory()->create(['email' => 'revoked.crew@example.com']);
        $invitation = StationInvitation::factory()->create([
            'email' => $user->email,
            'expires_at' => now()->addDays(7),
        ]);
        $acceptUrl = URL::temporarySignedRoute('invitations.accept', now()->addDays(7), [
            'station_invitation' => $invitation,
        ]);
        $invitation->update(['revoked_at' => now()]);

        $this->actingAs($user)->post($acceptUrl)->assertGone();

        $this->assertFalse($invitation->station->users()->whereKey($user->id)->exists());
    }

    public function test_an_invitation_to_an_archived_station_cannot_be_opened_or_accepted(): void
    {
        $user = User::factory()->create(['email' => 'late.crew@example.com']);
        $station = $this->createStation(['name' => 'Ancien car']);
        $invitation = StationInvitation::factory()->for($station)->create([
            'email' => $user->email,
            'expires_at' => now()->addDays(7),
        ]);
        $showUrl = URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);
        $acceptUrl = URL::temporarySignedRoute('invitations.accept', now()->addDays(7), ['station_invitation' => $invitation]);
        // Archived without going through ArchiveStation (older data): the invitation is still not revoked.
        $station->update(['archived_at' => now()]);

        $this->actingAs($user)->get($showUrl)->assertGone();
        $this->post($acceptUrl)->assertGone();

        $this->assertFalse($user->belongsToStation($station));
        $this->assertNull($invitation->fresh()?->accepted_at);
        $this->assertNull($user->fresh()?->current_station_id);
    }

    public function test_managers_revoke_pending_invitations(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $invitation = StationInvitation::factory()->for($station)->create(['email' => 'late@example.com']);

        $this->actingAs($manager)
            ->get(route('station.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('invitations.0.email', 'late@example.com')
                ->where('invitations.0.is_expired', false));

        $this->delete(route('station.invitations.destroy', $invitation))
            ->assertRedirect()
            ->assertInertiaFlash('toast.message', 'Invitation révoquée.');

        $this->assertNotNull($invitation->fresh()->revoked_at);
        $this->get(route('station.edit'))->assertInertia(fn (Assert $page) => $page->has('invitations', 0));

        $member = $this->createStationMember($station, 'member');
        $otherInvitation = StationInvitation::factory()->for($station)->create();
        $this->actingAs($member)->delete(route('station.invitations.destroy', $otherInvitation))->assertForbidden();
        $this->assertNull($otherInvitation->fresh()->revoked_at);
    }

    public function test_accepting_never_demotes_an_existing_manager(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager', userAttributes: ['email' => 'boss@example.com']);
        $invitation = StationInvitation::factory()->for($station)->create(['email' => 'boss@example.com', 'role' => 'member']);
        $acceptUrl = URL::temporarySignedRoute('invitations.accept', now()->addDays(7), ['station_invitation' => $invitation]);

        $this->actingAs($owner)->post($acceptUrl)->assertRedirect(route('dashboard'));

        $this->assertSame('manager', $owner->membershipFor($station)?->getAttribute('role'));
    }

    public function test_email_verification_returns_an_invited_user_to_the_signed_invitation(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'newcrew@example.com']);
        $invitation = StationInvitation::factory()->create([
            'email' => $user->email,
            'expires_at' => now()->addDays(7),
        ]);
        $invitationUrl = URL::temporarySignedRoute('invitations.show', now()->addDays(7), [
            'station_invitation' => $invitation,
        ]);
        $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->actingAs($user)->get($invitationUrl)->assertOk();
        $this->actingAs($user)->get($verificationUrl)->assertRedirect($invitationUrl);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertNull(session('pending_invitation_url'));
    }
}
