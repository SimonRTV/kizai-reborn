<?php

namespace Tests\Feature;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Stations\AssignStationTeamRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Station;
use App\Models\User;
use App\Policies\StationPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Head\HeadManager;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationCreationAuthorizationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    /**
     * @return array<string, string>
     */
    private function inertiaHeaders(): array
    {
        return [
            Header::INERTIA => 'true',
            Header::VERSION => app(HandleInertiaRequests::class)->version(Request::create('/')) ?? '',
        ];
    }

    private function userWithTeamRole(): User
    {
        $user = User::factory()->create();
        $user->assignRole((string) config('stations.team_role'));

        return $user;
    }

    public function test_users_without_a_station_can_create_their_first_station(): void
    {
        $user = $this->userWithTeamRole();

        $this->actingAs($user)
            ->get(route('stations.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('stations/Create')
                ->where('defaultTimezone', 'Europe/Zurich')
                ->where('timezones', timezone_identifiers_list()));

        $this->post(route('stations.store'), [
            'name' => 'Première station',
            'timezone' => 'Europe/Zurich',
            'self_return_requires_inspection' => true,
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Espace de travail créé.']);

        $station = Station::query()->sole();

        $this->assertSame($station->id, $user->fresh()->current_station_id);
        $this->assertSame('manager', $user->membershipFor($station)?->getAttribute('role'));
        $this->assertEquals(1, $user->membershipFor($station)?->getAttribute('can_auto_approve'));
        $this->assertEquals(1, $user->membershipFor($station)?->getAttribute('can_self_service'));
        $this->assertSame('premiere-station', $station->slug);
        $this->assertTrue($station->self_return_requires_inspection);
        $this->assertSame(['Local matériel principal'], $station->locations()->pluck('name')->all());
        $this->assertSame('storage', $station->locations()->sole()->type->value);
        $this->assertSame(
            ['Caméras', 'Objectifs', 'Audio', 'Éclairage', 'Machinerie'],
            $station->equipmentCategories()->orderBy('id')->pluck('name')->all(),
        );
    }

    public function test_the_station_title_is_server_owned(): void
    {
        $response = $this->actingAs($this->userWithTeamRole())
            ->get(route('stations.create'), $this->inertiaHeaders())
            ->assertOk();

        $head = implode("\n", $response->json('props.'.HeadManager::INERTIA_PROP));

        $this->assertStringContainsString('>Créer une station - '.config('app.name').'</title>', $head);
        $this->assertStringContainsString('name="robots" content="none"', $head);
    }

    public function test_managers_can_create_another_station(): void
    {
        $user = $this->createStationMember(role: 'manager');

        $this->actingAs($user)->get(route('stations.create'))->assertOk();

        $this->post(route('stations.store'), [
            'name' => 'Seconde station',
            'timezone' => 'Europe/Zurich',
            'self_return_requires_inspection' => true,
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $createdStation = Station::query()->where('name', 'Seconde station')->sole();

        $this->assertSame('manager', $user->membershipFor($createdStation)?->getAttribute('role'));
        $this->assertSame($createdStation->id, $user->fresh()->current_station_id);
    }

    public function test_station_slugs_are_deduplicated_and_inspection_can_be_disabled(): void
    {
        $user = $this->createStationMember(role: 'manager');
        Station::factory()->create(['name' => 'Studio Nord', 'slug' => 'studio-nord']);

        $this->actingAs($user)->post(route('stations.store'), [
            'name' => 'Studio Nord',
            'timezone' => 'Europe/Zurich',
            'self_return_requires_inspection' => '0',
        ])->assertSessionHasNoErrors();

        $station = Station::query()->where('slug', 'studio-nord-2')->sole();
        $this->assertFalse($station->self_return_requires_inspection);
    }

    public function test_station_creation_is_validated_in_french(): void
    {
        $user = $this->userWithTeamRole();

        $this->actingAs($user)->post(route('stations.store'), [
            'name' => '',
            'timezone' => 'Pas/Un_Fuseau',
        ])->assertSessionHasErrors([
            'name' => 'Le champ nom est obligatoire.',
            'timezone' => 'La valeur sélectionnée pour fuseau horaire est invalide.',
        ]);

        $this->assertSame(0, Station::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonOwnerRoles(): array
    {
        return [
            'technician' => ['technician'],
            'member' => ['member'],
        ];
    }

    #[DataProvider('nonOwnerRoles')]
    public function test_non_managers_cannot_access_or_submit_station_creation(string $role): void
    {
        $user = $this->createStationMember(role: $role);

        $this->actingAs($user)->get(route('stations.create'))->assertForbidden();
        $this->post(route('stations.store'), [
            'name' => 'Station interdite',
            'timezone' => 'Europe/Zurich',
            'self_return_requires_inspection' => true,
        ])->assertForbidden();

        $this->assertSame(1, Station::query()->count());
    }

    public function test_users_without_the_station_creation_permission_cannot_create_stations(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('stations.create'))->assertForbidden();
        $this->post(route('stations.store'), [
            'name' => 'Station interdite',
            'timezone' => 'Europe/Zurich',
        ])->assertForbidden();

        $owner = $this->createStationMember(role: 'manager');
        $this->revokeMaterialPermission($owner, 'stations.create');

        $this->actingAs($owner)->get(route('stations.create'))->assertForbidden();
        $this->assertSame(1, Station::query()->count());
    }

    public function test_station_less_users_cannot_open_a_parallel_station_once_one_exists(): void
    {
        $this->createStation();
        $user = $this->userWithTeamRole();

        $this->assertTrue($user->can('stations.create'));
        $this->actingAs($user)->get(route('stations.create'))->assertForbidden();
        $this->post(route('stations.store'), [
            'name' => 'Station parallèle',
            'timezone' => 'Europe/Zurich',
        ])->assertForbidden();

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.mode', 'no_station')
            ->where('auth.can.createStation', false));
        $this->assertSame(1, Station::query()->count());
    }

    public function test_archived_stations_do_not_block_the_first_active_station(): void
    {
        $this->createStation(['archived_at' => now()]);
        $user = $this->userWithTeamRole();

        $this->actingAs($user)->get(route('stations.create'))->assertOk();
        $this->post(route('stations.store'), [
            'name' => 'Nouvelle station',
            'timezone' => 'Europe/Zurich',
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $this->assertSame('manager', $user->membershipFor(Station::query()->where('name', 'Nouvelle station')->sole())?->getAttribute('role'));
    }

    public function test_station_administrators_can_always_create_a_station(): void
    {
        $station = $this->createStation();
        $stationLess = $this->userWithTeamRole();
        $stationLess->givePermissionTo(StationPolicy::ADMINISTER);

        $this->actingAs($stationLess)->get(route('stations.create'))->assertOk();
        $this->post(route('stations.store'), [
            'name' => 'Station de l’administration',
            'timezone' => 'Europe/Zurich',
        ])->assertSessionHasNoErrors();

        $member = $this->createStationMember($station, 'member');
        $member->givePermissionTo(StationPolicy::ADMINISTER);

        $this->actingAs($member)->get(route('stations.create'))->assertOk();

        $withoutCreatePermission = User::factory()->create();
        $withoutCreatePermission->givePermissionTo(StationPolicy::ADMINISTER);

        $this->actingAs($withoutCreatePermission)->get(route('stations.create'))->assertForbidden();
    }

    public function test_creating_a_station_assigns_the_team_role(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('stations.create');

        $this->actingAs($user)->post(route('stations.store'), [
            'name' => 'Station équipe',
            'timezone' => 'Europe/Zurich',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($user->fresh()->hasRole((string) config('stations.team_role')));
    }

    public function test_registration_assigns_the_team_role_atomically(): void
    {
        $user = app(CreateNewUser::class)->create([
            'name' => 'Nouvelle Équipière',
            'email' => 'Equipe@Example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
        $this->assertTrue($user->hasRole((string) config('stations.team_role')));

        $this->mock(AssignStationTeamRole::class)
            ->shouldReceive('handle')
            ->once()
            ->andThrow(new RuntimeException('Rôle indisponible.'));

        try {
            app(CreateNewUser::class)->create([
                'name' => 'Sans rôle',
                'email' => 'sans-role@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);
            $this->fail('The registration should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Rôle indisponible.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('users', ['email' => 'sans-role@example.com']);
    }

    public function test_public_registration_never_joins_a_station_automatically(): void
    {
        config(['stations.auto_join' => true]);
        $this->createStation();

        $user = app(CreateNewUser::class)->create([
            'name' => 'Inscription Publique',
            'email' => 'inscription@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertSame(0, $user->stations()->count());
        $this->assertNull($user->fresh()?->current_station_id);
        $this->assertFalse($user->can('create', Station::class));
    }
}
