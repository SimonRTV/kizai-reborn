<?php

namespace Tests\Feature;

use App\Models\StationInvitation;
use App\Notifications\StationInvitationNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class InvitationResendTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Notification::fake();
        $this->setUpStationPermissions();
    }

    public function test_managers_resend_an_expired_invitation_with_a_fresh_expiry(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $invitation = StationInvitation::factory()->for($station)->create([
            'email' => 'late@example.com',
            'expires_at' => now()->subDays(2),
        ]);

        $this->actingAs($manager)
            ->from(route('station.edit'))
            ->post(route('station.invitations.resend', $invitation))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('station.edit'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Invitation renvoyée.']);

        $invitation->refresh();
        $this->assertTrue($invitation->isPending());
        $this->assertTrue($invitation->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        $this->assertSame(1, StationInvitation::query()->count());

        Notification::assertSentOnDemand(
            StationInvitationNotification::class,
            fn (StationInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'late@example.com'
                && $notification->invitation->is($invitation)
                && str_contains((string) $notification->toMail($notifiable)->actionUrl, 'signature='),
        );
        Notification::assertSentOnDemandTimes(StationInvitationNotification::class, 1);

        $mailedUrl = '';
        Notification::assertSentOnDemand(
            StationInvitationNotification::class,
            function (StationInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$mailedUrl): bool {
                $mailedUrl = (string) $notification->toMail($notifiable)->actionUrl;

                return true;
            },
        );
        auth()->logout();
        $this->get($mailedUrl)->assertOk();
    }

    public function test_a_pending_invitation_can_be_resent_and_uses_the_configured_expiry(): void
    {
        config(['stations.invitation_expiry_days' => 3]);
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'owner');
        $invitation = StationInvitation::factory()->for($station)->create([
            'role' => 'manager',
            'expires_at' => now()->addHour(),
        ]);

        $this->actingAs($owner)
            ->post(route('station.invitations.resend', $invitation))
            ->assertSessionHasNoErrors();

        $this->assertTrue($invitation->fresh()->expires_at->between(now()->addDays(3)->subMinute(), now()->addDays(3)->addMinute()));
        Notification::assertSentOnDemandTimes(StationInvitationNotification::class, 1);
    }

    public function test_accepted_and_revoked_invitations_cannot_be_resent(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'owner');
        $accepted = StationInvitation::factory()->for($station)->create(['accepted_at' => now(), 'accepted_by_id' => $owner->id]);
        $revoked = StationInvitation::factory()->for($station)->create(['revoked_at' => now()]);

        $this->actingAs($owner)->post(route('station.invitations.resend', $accepted))->assertNotFound();
        $this->post(route('station.invitations.resend', $revoked))->assertNotFound();

        Notification::assertNothingSent();
    }

    public function test_resending_is_refused_once_the_person_joined_or_was_invited_again(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'owner');
        $this->createStationMember($station, 'member', userAttributes: ['email' => 'member@example.com']);
        $joined = StationInvitation::factory()->for($station)->create(['email' => 'member@example.com', 'expires_at' => now()->subDay()]);
        $superseded = StationInvitation::factory()->for($station)->create(['email' => 'again@example.com', 'expires_at' => now()->subDay()]);
        StationInvitation::factory()->for($station)->create(['email' => 'again@example.com', 'expires_at' => now()->addDay()]);

        $this->actingAs($owner)
            ->post(route('station.invitations.resend', $joined))
            ->assertSessionHasErrors(['invitation' => 'Cette personne est déjà membre de la station.']);
        $this->post(route('station.invitations.resend', $superseded))
            ->assertSessionHasErrors(['invitation' => 'Une invitation plus récente est déjà en attente pour cette adresse e-mail.']);

        $this->assertFalse($joined->fresh()->isPending());
        $this->assertFalse($superseded->fresh()->isPending());
        Notification::assertNothingSent();
    }

    public function test_resending_requires_station_management_rights_and_the_same_station(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station, 'member');
        $invitation = StationInvitation::factory()->for($station)->create(['expires_at' => now()->subDay()]);
        $elevated = StationInvitation::factory()->for($station)->create(['role' => 'owner', 'expires_at' => now()->subDay()]);
        $foreign = StationInvitation::factory()->create(['expires_at' => now()->subDay()]);

        $this->post(route('station.invitations.resend', $invitation))->assertRedirect(route('login'));
        $this->actingAs($member)->post(route('station.invitations.resend', $invitation))->assertForbidden();
        $this->actingAs($manager)->post(route('station.invitations.resend', $foreign))->assertNotFound();
        $this->actingAs($manager)->post(route('station.invitations.resend', $elevated))->assertForbidden();

        $this->revokeMaterialPermission($manager, 'stations.manage');
        $this->actingAs($manager)->post(route('station.invitations.resend', $invitation))->assertForbidden();

        $this->assertFalse($invitation->fresh()->isPending());
        $this->assertFalse($elevated->fresh()->isPending());
        Notification::assertNothingSent();
    }

    public function test_resending_is_throttled(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'owner');
        $invitation = StationInvitation::factory()->for($station)->create();
        $this->actingAs($owner);

        foreach (range(1, 6) as $attempt) {
            $this->post(route('station.invitations.resend', $invitation))->assertSessionHasNoErrors();
        }

        $this->post(route('station.invitations.resend', $invitation))->assertTooManyRequests();
        $this->post(route('station.invitations.store'), ['email' => 'crew@example.com', 'role' => 'member'])
            ->assertSessionHasNoErrors();
    }

    public function test_settings_flag_expired_invitations_and_expose_the_configured_validity(): void
    {
        config(['stations.invitation_expiry_days' => 5]);
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        StationInvitation::factory()->for($station)->create(['email' => 'a-pending@example.com', 'role' => 'member', 'expires_at' => now()->addDay(), 'created_at' => now()]);
        StationInvitation::factory()->for($station)->create(['email' => 'b-expired@example.com', 'role' => 'member', 'expires_at' => now()->subDay(), 'created_at' => now()->subMinute()]);
        StationInvitation::factory()->for($station)->create(['email' => 'c-owner@example.com', 'role' => 'owner', 'expires_at' => now()->subDay(), 'created_at' => now()->subMinutes(2)]);

        $this->actingAs($manager)->get(route('station.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('stations/Settings')
            ->where('invitationExpiryDays', 5)
            ->has('invitations', 3)
            ->where('invitations.0.email', 'a-pending@example.com')
            ->where('invitations.0.is_expired', false)
            ->where('invitations.0.can_resend', true)
            ->where('invitations.1.email', 'b-expired@example.com')
            ->where('invitations.1.is_expired', true)
            ->where('invitations.1.can_resend', true)
            ->where('invitations.2.email', 'c-owner@example.com')
            ->where('invitations.2.is_expired', true)
            ->where('invitations.2.can_resend', false));

        $owner = $this->createStationMember($station, 'owner');

        $this->actingAs($owner)->get(route('station.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('invitations.2.can_resend', true));

        config(['stations.invitation_expiry_days' => 0]);
        $this->get(route('station.edit'))->assertInertia(fn (Assert $page) => $page->where('invitationExpiryDays', 1));
    }
}
