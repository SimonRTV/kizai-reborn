<?php

namespace Tests\Feature;

use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class InvitationSwitchAccountTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    private function invitation(string $email = 'invited@example.com'): StationInvitation
    {
        return StationInvitation::factory()->create(['email' => $email, 'expires_at' => now()->addDays(7)]);
    }

    private function showUrl(StationInvitation $invitation): string
    {
        return URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);
    }

    private function switchAccountUrl(StationInvitation $invitation): string
    {
        return URL::temporarySignedRoute('invitations.switch-account', now()->addDays(7), ['station_invitation' => $invitation]);
    }

    public function test_the_invitation_page_offers_to_switch_account_when_signed_in_with_another_email(): void
    {
        $invitation = $this->invitation();
        $other = User::factory()->create(['email' => 'other@example.com']);
        $switchAccountUrl = '';

        $this->actingAs($other)->get($this->showUrl($invitation))->assertOk()->assertInertia(function (Assert $page) use (&$switchAccountUrl): void {
            $page->component('invitations/Show')
                ->where('isAuthenticated', true)
                ->where('emailMatches', false)
                ->where('currentEmail', 'other@example.com')
                ->where('switchAccountUrl', function (string $url) use (&$switchAccountUrl): bool {
                    $switchAccountUrl = $url;

                    return str_contains($url, '/switch-account') && str_contains($url, 'signature=');
                });
        });

        $this->post($switchAccountUrl)
            ->assertRedirect(route('login'))
            ->assertSessionHas('pending_invitation_url', fn (string $url): bool => str_contains($url, '/invitations/'.$invitation->id)
                && str_contains($url, 'signature='));

        $this->assertGuest();

        $pendingInvitationUrl = (string) session('pending_invitation_url');
        $this->get($pendingInvitationUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('isAuthenticated', false)
            ->where('currentEmail', null)
            ->where('switchAccountUrl', null));
    }

    public function test_logging_in_with_the_invited_account_after_switching_returns_to_the_invitation(): void
    {
        $invitation = $this->invitation();
        $other = User::factory()->create(['email' => 'other@example.com']);
        $invited = User::factory()->create(['email' => 'invited@example.com', 'password' => 'password']);

        $this->actingAs($other)->post($this->switchAccountUrl($invitation))->assertRedirect(route('login'));
        $pendingInvitationUrl = (string) session('pending_invitation_url');

        $this->post(route('login.store'), ['email' => 'invited@example.com', 'password' => 'password'])
            ->assertRedirect($pendingInvitationUrl);

        $this->assertAuthenticatedAs($invited);
        $this->get($pendingInvitationUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('emailMatches', true)
            ->where('currentEmail', 'invited@example.com')
            ->where('switchAccountUrl', null));
    }

    public function test_switching_account_requires_a_signed_link_an_account_and_a_pending_invitation(): void
    {
        $invitation = $this->invitation();
        $other = User::factory()->create(['email' => 'other@example.com']);

        $this->post($this->switchAccountUrl($invitation))->assertRedirect(route('login'));
        $this->actingAs($other)->post(route('invitations.switch-account', $invitation))->assertForbidden();
        $this->assertAuthenticatedAs($other);

        $url = $this->switchAccountUrl($invitation);
        $invitation->update(['revoked_at' => now()]);

        $this->actingAs($other)->post($url)->assertGone();
        $this->assertAuthenticatedAs($other);
    }
}
