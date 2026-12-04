<?php

namespace Tests\Feature\Auth;

use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class InvitationRegistrationEnabledTest extends TestCase
{
    use InteractsWithStations, RefreshDatabase;

    public function createApplication(): Application
    {
        putenv('FORTIFY_REGISTRATION_ENABLED=true');
        $_ENV['FORTIFY_REGISTRATION_ENABLED'] = 'true';
        $_SERVER['FORTIFY_REGISTRATION_ENABLED'] = 'true';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();
    }

    public function test_guests_can_register_from_an_invitation_and_come_back_to_it_after_verification(): void
    {
        Notification::fake();
        $invitation = StationInvitation::factory()->create(['email' => 'newcrew@example.com']);
        $invitationUrl = URL::temporarySignedRoute('invitations.show', now()->addDays(7), ['station_invitation' => $invitation]);

        $this->get($invitationUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('invitations/Show')
                ->where('registrationEnabled', true)
                ->where('registrationUrl', route('register', absolute: false)));

        $this->post(route('register.store'), [
            'name' => 'Nouvelle Équipière',
            'email' => 'newcrew@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('verification.notice'));

        $user = User::query()->where('email', 'newcrew@example.com')->sole();
        $this->assertTrue($user->hasRole((string) config('stations.team_role')));

        $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->get($verificationUrl)->assertRedirect($invitationUrl);
    }
}
