<?php

namespace Tests\Feature\Auth;

use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationLoginRedirectTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_logging_in_with_a_pending_invitation_returns_to_the_invitation(): void
    {
        $user = User::factory()->create(['email' => 'crew@example.com']);
        $invitation = StationInvitation::factory()->create(['email' => 'crew@example.com']);
        $invitationUrl = URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);

        $this->get($invitationUrl)->assertOk();
        $this->assertSame($invitationUrl, session('pending_invitation_url'));

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect($invitationUrl);

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('pending_invitation_url'));
    }

    public function test_two_factor_logins_with_a_pending_invitation_return_to_the_invitation(): void
    {
        Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
        $user = User::factory()->withTwoFactor()->create(['email' => 'crew@example.com']);
        $invitation = StationInvitation::factory()->create(['email' => 'crew@example.com']);
        $invitationUrl = URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);

        $this->get($invitationUrl)->assertOk();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])
            ->assertRedirect($invitationUrl);

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('pending_invitation_url'));
    }

    public function test_two_factor_logins_without_an_invitation_keep_the_fortify_responses(): void
    {
        Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
        $user = User::factory()->withTwoFactor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])
            ->assertRedirect(route('dashboard', absolute: false));

        auth()->logout();
        $otherUser = User::factory()->withTwoFactor()->create();
        $this->post(route('login.store'), ['email' => $otherUser->email, 'password' => 'password']);
        $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertNoContent();
    }

    public function test_unverified_users_with_a_pending_invitation_are_sent_to_email_verification(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'crew@example.com']);
        $invitation = StationInvitation::factory()->create(['email' => 'crew@example.com']);
        $invitationUrl = URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);

        $this->get($invitationUrl)->assertOk();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('verification.notice'));

        $this->assertSame($invitationUrl, session('pending_invitation_url'));
    }

    public function test_logging_in_without_an_invitation_keeps_the_dashboard_redirect(): void
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_json_logins_keep_the_fortify_payload(): void
    {
        $user = User::factory()->create();

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertExactJson(['two_factor' => false]);
    }

    public function test_logging_in_loads_the_first_available_station_when_none_is_active(): void
    {
        $user = User::factory()->create();
        $secondStation = $this->createStation(['name' => 'Zurich']);
        $firstStation = $this->createStation(['name' => 'Alpine']);
        $user->stations()->attach($secondStation, ['role' => 'member']);
        $user->stations()->attach($firstStation, ['role' => 'member']);

        $response = $this->followingRedirects()->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('auth.activeStation.id', $firstStation->id));
        $this->assertSame($firstStation->id, $user->fresh()->current_station_id);
    }
}
