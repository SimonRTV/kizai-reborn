<?php

namespace Tests\Feature\Material;

use App\Actions\Stations\AssignStationTeamRole;
use App\Http\Middleware\EnsureActiveStation;
use App\Models\User;
use App\Policies\StationPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EnsureActiveStationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStationPermissions();

        Route::middleware(['web', 'auth', EnsureActiveStation::class])
            ->get('test/active-station', fn () => response()->json(['station_id' => request()->user()?->current_station_id]))
            ->name('test.active-station');

        if (! Route::has('stations.create')) {
            Route::middleware('web')->get('stations/create', fn () => 'create')->name('stations.create');
        }

        Route::getRoutes()->refreshNameLookups();
    }

    private function userWithTeamRole(): User
    {
        $user = User::factory()->create();
        app(AssignStationTeamRole::class)->handle($user);

        return $user;
    }

    public function test_station_less_users_who_may_create_the_first_station_are_redirected_to_station_creation(): void
    {
        $this->actingAs($this->userWithTeamRole())
            ->get('/test/active-station')
            ->assertRedirect(route('stations.create'));
    }

    public function test_station_less_users_who_may_not_create_a_station_land_on_the_dashboard_onboarding(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/test/active-station')
            ->assertRedirect(route('dashboard'))
            ->assertInertiaFlash('toast', ['type' => 'info', 'message' => EnsureActiveStation::NO_STATION_MESSAGE]);

        $this->assertSame(
            'Vous n’êtes membre d’aucune station pour le moment. Demandez à un responsable de vous inviter.',
            EnsureActiveStation::NO_STATION_MESSAGE,
        );
    }

    public function test_station_less_users_are_not_sent_to_station_creation_once_a_station_exists(): void
    {
        $this->createStation();

        $this->actingAs($this->userWithTeamRole())
            ->get('/test/active-station')
            ->assertRedirect(route('dashboard'));
    }

    public function test_station_less_administrators_are_still_sent_to_station_creation(): void
    {
        $this->createStation();
        $administrator = $this->userWithTeamRole();
        $administrator->givePermissionTo(StationPolicy::ADMINISTER);

        $this->actingAs($administrator)
            ->get('/test/active-station')
            ->assertRedirect(route('stations.create'));
    }

    public function test_the_dashboard_onboarding_is_reachable_without_a_station(): void
    {
        $this->withoutVite();

        $this->actingAs(User::factory()->create())
            ->followingRedirects()
            ->get('/test/active-station')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('dashboard.mode', 'no_station')
                ->where('auth.can.createStation', false));
    }

    public function test_station_less_json_clients_receive_a_conflict(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/test/active-station')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Aucune station active.');
    }

    public function test_members_pass_and_their_current_station_is_resolved_and_persisted(): void
    {
        $station = $this->createStation();
        $user = User::factory()->create();
        $this->attachToStation($user, $station);

        $this->actingAs($user)
            ->get('/test/active-station')
            ->assertOk()
            ->assertJsonPath('station_id', $station->id);
        $this->assertSame($station->id, $user->fresh()?->current_station_id);
    }

    public function test_archived_stations_do_not_count_as_active(): void
    {
        $user = User::factory()->create();
        $this->attachToStation($user, $this->createStation(['archived_at' => now()]));

        $this->actingAs($user)->get('/test/active-station')->assertRedirect(route('dashboard'));
    }

    public function test_guests_are_sent_to_login_before_the_station_check(): void
    {
        $this->get('/test/active-station')->assertRedirect(route('login'));
    }
}
