<?php

namespace Tests\Feature;

use App\Actions\Stations\JoinStation;
use App\Actions\Users\CreateUser;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationAutoJoinTest extends TestCase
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

    private function administrator(): User
    {
        $administrator = User::factory()->create();
        $administrator->givePermissionTo(Permission::findOrCreate(UserPolicy::CREATE, 'web'));

        return $administrator;
    }

    private function createColleague(string $email = 'collegue@example.com'): User
    {
        return app(CreateUser::class)->handle(
            ['name' => 'Nouvelle Collègue', 'email' => $email, 'email_verified_at' => null],
            [],
        );
    }

    public function test_auto_join_is_enabled_by_default(): void
    {
        $this->assertTrue(config('stations.auto_join'));
    }

    public function test_accounts_created_by_an_administrator_join_the_only_station_as_plain_members(): void
    {
        $station = $this->createStation();
        $this->createStationMember($station, 'manager');

        $this->actingAs($this->administrator())
            ->post(route('users.store'), [
                'name' => 'Nouvelle Collègue',
                'email' => 'collegue@example.com',
                'email_verified' => false,
                'roles' => [],
            ])
            ->assertSessionHasNoErrors();

        $colleague = User::query()->where('email', 'collegue@example.com')->sole();
        $membership = $colleague->membershipFor($station);

        $this->assertSame($station->id, $colleague->current_station_id);
        $this->assertSame('member', $membership?->getAttribute('role'));
        $this->assertFalse((bool) $membership?->getAttribute('can_auto_approve'));
        $this->assertFalse((bool) $membership?->getAttribute('can_self_service'));
        $this->assertTrue($colleague->hasRole((string) config('stations.team_role')));
        $this->assertFalse($colleague->managesStation($station));

        $colleague->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($colleague)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.activeStation.id', $station->id)
            ->where('auth.membership.role', 'member')
            ->where('auth.can.createStation', false));
    }

    public function test_the_creation_event_does_not_record_the_station(): void
    {
        $station = $this->createStation();
        $this->createStationMember($station, 'manager');
        $colleague = $this->createColleague();

        $this->assertTrue($colleague->belongsToStation($station));

        $this->assertDatabaseHas('user_management_events', ['user_id' => $colleague->id, 'action' => 'created']);
        $this->assertSame(
            ['roles' => []],
            json_decode((string) DB::table('user_management_events')->where('user_id', $colleague->id)->where('action', 'created')->value('metadata'), true),
        );
    }

    public function test_nobody_joins_automatically_without_a_station(): void
    {
        $colleague = $this->createColleague();

        $this->assertSame(0, $colleague->stations()->count());
        $this->assertNull($colleague->fresh()?->current_station_id);
        $this->assertFalse($colleague->hasRole((string) config('stations.team_role')));
    }

    public function test_nobody_joins_automatically_when_several_stations_exist(): void
    {
        $this->createStation();
        $this->createStation();

        $colleague = $this->createColleague();

        $this->assertSame(0, $colleague->stations()->count());
        $this->assertNull(app(JoinStation::class)->automaticStation());
    }

    public function test_archived_stations_are_ignored_when_looking_for_the_only_station(): void
    {
        $archived = $this->createStation(['archived_at' => now()]);
        $this->createStationMember($archived, 'manager');
        $station = $this->createStation();
        $this->createStationMember($station, 'manager');

        $colleague = $this->createColleague();

        $this->assertTrue($colleague->belongsToStation($station));
        $this->assertSame($station->id, $colleague->current_station_id);
    }

    public function test_auto_join_can_be_disabled(): void
    {
        config(['stations.auto_join' => false]);
        $this->createStationMember($this->createStation(), 'manager');

        $colleague = $this->createColleague();

        $this->assertSame(0, $colleague->stations()->count());
        $this->assertNull(app(JoinStation::class)->automaticStation());
    }

    public function test_nobody_joins_a_station_without_any_manager(): void
    {
        $station = $this->createStation();
        $this->createStationMember($station, 'technician');

        $colleague = $this->createColleague();

        $this->assertNull(app(JoinStation::class)->automaticStation());
        $this->assertSame(0, $colleague->stations()->count());
        $this->assertNull($colleague->fresh()?->current_station_id);
    }

    public function test_nobody_joins_a_station_whose_only_manager_is_suspended(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);

        $colleague = $this->createColleague();

        $this->assertNull(app(JoinStation::class)->automaticStation());
        $this->assertFalse($colleague->belongsToStation($station));

        $owner->forceFill(['disabled_at' => null])->save();

        $this->assertTrue(app(JoinStation::class)->automaticStation()?->is($station));
    }

    public function test_one_active_manager_among_suspended_ones_is_enough(): void
    {
        $station = $this->createStation();
        $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);
        $this->createStationMember($station, 'manager');

        $colleague = $this->createColleague();

        $this->assertTrue($colleague->belongsToStation($station));
    }

    public function test_the_creation_page_announces_the_station_the_account_will_join(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $this->createStationMember($station, 'manager');

        $this->actingAs($this->administrator())
            ->get(route('users.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('users/Create')
                ->where('automaticStation', 'Studio Lausanne'));
    }

    public function test_the_creation_page_announces_nothing_when_no_station_is_joined(): void
    {
        $administrator = $this->administrator();

        $this->actingAs($administrator)->get(route('users.create'))
            ->assertInertia(fn (Assert $page) => $page->where('automaticStation', null));

        $station = $this->createStation();
        $this->actingAs($administrator)->get(route('users.create'))
            ->assertInertia(fn (Assert $page) => $page->where('automaticStation', null));

        $this->createStationMember($station, 'manager');
        config(['stations.auto_join' => false]);
        $this->actingAs($administrator)->get(route('users.create'))
            ->assertInertia(fn (Assert $page) => $page->where('automaticStation', null));

        config(['stations.auto_join' => true]);
        $this->createStationMember($this->createStation(), 'manager');
        $this->actingAs($administrator)->get(route('users.create'))
            ->assertInertia(fn (Assert $page) => $page->where('automaticStation', null));
    }

    public function test_the_creation_page_shows_the_notice_from_the_server_prop(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/users/Create.vue'));

        $this->assertStringContainsString('automaticStation: string | null;', $page);
        $this->assertStringContainsString('v-if="automaticStation"', $page);
        $this->assertMatchesRegularExpression(
            '/Ce compte rejoindra automatiquement la station «\s+\{\{ automaticStation \}\} »\./u',
            $page,
        );
    }

    public function test_joining_keeps_an_existing_membership_untouched(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'technician', canAutoApprove: true);
        $other = $this->createStation();
        $manager->update(['current_station_id' => null]);

        app(JoinStation::class)->handle($station, $manager);

        $this->assertSame('technician', $manager->membershipFor($station)?->getAttribute('role'));
        $this->assertSame($station->id, $manager->fresh()?->current_station_id);
        $this->assertSame(1, $station->users()->whereKey($manager->id)->count());
        $this->assertFalse($manager->belongsToStation($other));
    }
}
