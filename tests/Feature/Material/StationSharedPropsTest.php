<?php

namespace Tests\Feature\Material;

use App\Actions\Navigation\BuildMaterialNavigation;
use App\Actions\Stations\AssignStationTeamRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EquipmentItem;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationSharedPropsTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();
    }

    /**
     * Stand-ins for routes that feature packages register later.
     */
    private function registerMaterialRoutes(): void
    {
        foreach ([
            'checkouts.create' => 'checkouts/create',
            'reservations.index' => 'reservations',
            'equipment.index' => 'equipment',
            'kits.index' => 'kits',
            'inventory-audits.index' => 'inventory-audits',
            'issues.index' => 'issues',
            'ledger.index' => 'ledger',
            'qr-labels.index' => 'qr-labels',
            'station.edit' => 'station/settings',
            'stations.create' => 'stations/create',
            'planning.index' => 'planning',
            'productions.index' => 'productions',
            'vehicles.index' => 'vehicles',
            'maintenance.index' => 'maintenance',
        ] as $name => $uri) {
            Route::get($uri, fn () => null)->name($name);
        }
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_guests_receive_empty_station_props(): void
    {
        $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.stations', [])
            ->where('auth.activeStation', null)
            ->where('auth.membership', null)
            ->where('auth.can.createStation', false)
            ->where('auth.can.viewEquipment', false)
            ->where('auth.can.checkout', false)
            ->where('navigation.material', []));
    }

    public function test_station_less_users_get_no_active_station_but_may_create_one(): void
    {
        $user = User::factory()->create();
        app(AssignStationTeamRole::class)->handle($user);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('auth.stations', [])
            ->where('auth.activeStation', null)
            ->where('auth.membership', null)
            ->where('auth.can.createStation', true)
            ->where('auth.can.viewEquipment', false)
            ->where('auth.can.manageStation', false)
            ->where('navigation.material', [])
            ->where('navigation.stationCreateUrl', '/stations/create'));
    }

    public function test_station_less_users_may_not_create_a_station_once_one_exists(): void
    {
        $this->createStation();
        $user = User::factory()->create();
        app(AssignStationTeamRole::class)->handle($user);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.activeStation', null)
            ->where('auth.can.createStation', false)
            ->where('navigation.material', []));
    }

    public function test_members_receive_their_stations_active_station_and_membership(): void
    {
        $station = $this->createStation(['name' => 'B Studio', 'slug' => 'b-studio', 'timezone' => 'Europe/Zurich', 'self_return_requires_inspection' => false]);
        $member = $this->createStationMember($station, 'member', canAutoApprove: true);
        $other = $this->createStation(['name' => 'A Studio', 'slug' => 'a-studio']);
        $this->attachToStation($member, $other, 'manager');
        $archived = $this->createStation(['name' => 'C Archive', 'archived_at' => now()]);
        $this->attachToStation($member, $archived, 'manager');

        $this->actingAs($member)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.stations', [
                ['id' => $other->id, 'name' => 'A Studio', 'slug' => 'a-studio', 'role' => 'manager'],
                ['id' => $station->id, 'name' => 'B Studio', 'slug' => 'b-studio', 'role' => 'member'],
            ])
            ->where('auth.activeStation', [
                'id' => $station->id,
                'name' => 'B Studio',
                'slug' => 'b-studio',
                'timezone' => 'Europe/Zurich',
                'self_return_requires_inspection' => false,
                'currency' => 'CHF',
            ])
            ->where('auth.membership', [
                'role' => 'member',
                'can_auto_approve' => true,
                'can_self_service' => false,
                'can_manage' => false,
                'can_operate' => false,
            ]));
    }

    public function test_shared_props_look_the_membership_up_a_bounded_number_of_times(): void
    {
        $this->registerMaterialRoutes();
        $member = $this->createStationMember(role: 'member', canSelfService: true);
        $membershipQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$membershipQueries): void {
            if (str_contains($query->sql, 'station_user')) {
                $membershipQueries++;
            }
        });

        $this->actingAs($member)->get(route('profile.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.membership.role', 'member')
            ->where('auth.can.checkout', true)
            ->where('auth.can.manageStation', false)
            ->has('navigation.material', 7));

        // Abilities, navigation, station list, active station and membership: once each, not once per policy.
        $this->assertLessThanOrEqual(5, $membershipQueries, "{$membershipQueries} station_user queries for one page load.");
    }

    public function test_a_stale_current_station_falls_back_to_the_first_membership(): void
    {
        $member = $this->createStationMember($this->createStation(['name' => 'Zulu']));
        $alpha = $this->createStation(['name' => 'Alpha']);
        $this->attachToStation($member, $alpha);
        $member->currentStation?->users()->detach($member);

        $this->actingAs($member->fresh() ?? $member)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('auth.activeStation.id', $alpha->id));
        $this->assertSame($alpha->id, $member->fresh()?->current_station_id);
    }

    /**
     * @return array<string, array{string, bool, array<string, bool>}>
     */
    public static function abilityMatrix(): array
    {
        return [
            'member' => ['member', false, [
                'createStation' => false, 'manageStation' => false, 'viewEquipment' => true, 'manageEquipment' => false,
                'printLabels' => false, 'viewKits' => true, 'manageKits' => false, 'viewReservations' => true,
                'createReservations' => true, 'checkout' => true, 'viewIssues' => false, 'viewAssignedIssues' => false, 'viewAudits' => false, 'viewLedger' => false,
                'viewProductions' => true, 'manageProductions' => true, 'viewVehicles' => true, 'manageVehicles' => false,
                'viewPlanning' => true, 'viewMaintenance' => false, 'reportIssues' => true,
            ]],
            'self-service member' => ['member', true, [
                'createStation' => false, 'manageStation' => false, 'viewEquipment' => true, 'manageEquipment' => false,
                'printLabels' => false, 'viewKits' => true, 'manageKits' => false, 'viewReservations' => true,
                'createReservations' => true, 'checkout' => true, 'viewIssues' => false, 'viewAssignedIssues' => false, 'viewAudits' => false, 'viewLedger' => false,
                'viewProductions' => true, 'manageProductions' => true, 'viewVehicles' => true, 'manageVehicles' => false,
                'viewPlanning' => true, 'viewMaintenance' => false, 'reportIssues' => true,
            ]],
            'technician' => ['technician', false, [
                'createStation' => false, 'manageStation' => false, 'viewEquipment' => true, 'manageEquipment' => false,
                'printLabels' => true, 'viewKits' => true, 'manageKits' => false, 'viewReservations' => true,
                'createReservations' => true, 'checkout' => true, 'viewIssues' => true, 'viewAssignedIssues' => false, 'viewAudits' => true, 'viewLedger' => false,
                'viewProductions' => true, 'manageProductions' => true, 'viewVehicles' => true, 'manageVehicles' => false,
                'viewPlanning' => true, 'viewMaintenance' => true, 'reportIssues' => true,
            ]],
            'manager' => ['manager', false, [
                'createStation' => true, 'manageStation' => true, 'viewEquipment' => true, 'manageEquipment' => true,
                'printLabels' => true, 'viewKits' => true, 'manageKits' => true, 'viewReservations' => true,
                'createReservations' => true, 'checkout' => true, 'viewIssues' => true, 'viewAssignedIssues' => false, 'viewAudits' => true, 'viewLedger' => true,
                'viewProductions' => true, 'manageProductions' => true, 'viewVehicles' => true, 'manageVehicles' => true,
                'viewPlanning' => true, 'viewMaintenance' => true, 'reportIssues' => true,
            ]],
        ];
    }

    /**
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('abilityMatrix')]
    public function test_auth_can_reflects_policies_per_station_role(string $role, bool $selfService, array $expected): void
    {
        $user = $this->createStationMember(role: $role, canSelfService: $selfService);

        $this->assertSame(BuildMaterialNavigation::ABILITY_KEYS, array_keys($expected));
        $this->actingAs($user)->get(route('dashboard'))->assertInertia(function (Assert $page) use ($expected): void {
            foreach ($expected as $ability => $value) {
                $page->where("auth.can.{$ability}", $value);
            }
            $page->has('auth.can.manageUsers');
        });
    }

    public function test_members_without_self_service_reach_the_checkout_page_from_the_navigation(): void
    {
        $member = $this->createStationMember(role: 'member', canSelfService: false);

        $this->actingAs($member)->get(route('checkouts.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.can.checkout', true)
            ->where('canCheckoutImmediately', false)
            ->where('navigation.material.0.key', 'checkout'));
    }

    public function test_abilities_require_the_global_permission_too(): void
    {
        $manager = $this->createStationMember(role: 'manager', withTeamRole: false);

        $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('auth.can.viewEquipment', false)
            ->where('auth.can.manageStation', false)
            ->where('auth.membership.can_manage', true));
    }

    public function test_material_navigation_is_empty_while_feature_routes_are_missing(): void
    {
        $manager = $this->createStationMember(role: 'manager');
        $abilities = array_fill_keys(BuildMaterialNavigation::ABILITY_KEYS, true);

        foreach (['planning.index', 'productions.index', 'vehicles.index', 'maintenance.index'] as $pendingRoute) {
            if (! Route::has($pendingRoute)) {
                $this->assertNotContains(
                    explode('.', $pendingRoute)[0],
                    array_column(app(BuildMaterialNavigation::class)->handle($manager, $abilities), 'key'),
                );
            }
        }

        $this->registerMaterialRoutes();

        $this->assertCount(14, app(BuildMaterialNavigation::class)->handle($manager, $abilities));

        Route::setRoutes(new RouteCollection);

        $this->assertSame([], app(BuildMaterialNavigation::class)->handle($manager, $abilities));
    }

    public function test_material_navigation_lists_registered_routes_gated_by_abilities_for_members(): void
    {
        $this->registerMaterialRoutes();
        $member = $this->createStationMember();

        $this->actingAs($member)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('navigation.stationCreateUrl', '/stations/create')
            ->where('navigation.material', [
                ['key' => 'checkout', 'title' => 'Scanner / sortir', 'href' => '/checkouts/create', 'icon' => 'qr-code', 'group' => 'workspace'],
                ['key' => 'reservations', 'title' => 'Mes réservations', 'href' => '/reservations?view=list&scope=mine', 'icon' => 'calendar-days', 'group' => 'workspace'],
                ['key' => 'planning', 'title' => 'Planning', 'href' => '/planning', 'icon' => 'chart-gantt', 'group' => 'workspace'],
                ['key' => 'productions', 'title' => 'Productions', 'href' => '/productions', 'icon' => 'clapperboard', 'group' => 'workspace'],
                ['key' => 'equipment', 'title' => 'Matériel', 'href' => '/equipment', 'icon' => 'package-search', 'group' => 'workspace'],
                ['key' => 'kits', 'title' => 'Kits', 'href' => '/kits', 'icon' => 'boxes', 'group' => 'workspace'],
                ['key' => 'vehicles', 'title' => 'Véhicules', 'href' => '/vehicles', 'icon' => 'truck', 'group' => 'workspace'],
            ]));
    }

    public function test_material_navigation_lists_every_item_for_managers_in_order(): void
    {
        $this->registerMaterialRoutes();
        $manager = $this->createStationMember(role: 'manager');

        $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('navigation.material', fn (mixed $items): bool => collect($items)->pluck('key')->all() === [
                'checkout', 'reservations', 'planning', 'productions', 'equipment', 'kits', 'vehicles',
                'inventory-audits', 'issues', 'maintenance', 'ledger', 'qr-labels', 'station-settings',
            ])
            ->where('navigation.material.1.title', 'Réservations')
            ->where('navigation.material.1.href', '/reservations')
            ->where('navigation.material.0.href', '/checkouts/create')
            ->where('navigation.material.2.title', 'Planning')
            ->where('navigation.material.3.title', 'Productions')
            ->where('navigation.material.6.title', 'Véhicules')
            ->where('navigation.material.9.title', 'Maintenance')
            ->where('navigation.material.12.title', 'Paramètres de la station'));
    }

    public function test_new_navigation_items_are_gated_by_their_abilities(): void
    {
        $this->registerMaterialRoutes();
        $manager = $this->createStationMember(role: 'manager');
        $navigation = app(BuildMaterialNavigation::class);
        $abilities = $navigation->abilities($manager);

        foreach ([
            'planning' => 'viewPlanning',
            'productions' => 'viewProductions',
            'vehicles' => 'viewVehicles',
            'maintenance' => 'viewMaintenance',
        ] as $key => $ability) {
            $this->assertContains($key, array_column($navigation->handle($manager, $abilities), 'key'));
            $this->assertNotContains($key, array_column($navigation->handle($manager, [...$abilities, $ability => false]), 'key'));
        }
    }

    public function test_new_abilities_follow_their_permissions(): void
    {
        $manager = $this->createStationMember(role: 'manager');
        $this->revokeMaterialPermission($manager, 'productions.view');
        $this->revokeMaterialPermissionFurther($manager, ['vehicles.manage', 'equipment_issues.report', 'reservations.view']);

        $abilities = app(BuildMaterialNavigation::class)->abilities($manager);

        $this->assertFalse($abilities['viewProductions']);
        $this->assertTrue($abilities['manageProductions']);
        $this->assertTrue($abilities['viewVehicles']);
        $this->assertFalse($abilities['manageVehicles']);
        $this->assertFalse($abilities['reportIssues']);
        $this->assertFalse($abilities['viewPlanning']);
        $this->assertTrue($abilities['viewMaintenance']);
    }

    /**
     * Remove more permissions from the narrowed role created by revokeMaterialPermission().
     *
     * @param  list<string>  $permissions
     */
    private function revokeMaterialPermissionFurther(User $user, array $permissions): void
    {
        $user->roles()->sole()->revokePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    public function test_partial_reloads_of_notifications_skip_station_props(): void
    {
        $member = $this->createStationMember();
        $version = app(HandleInertiaRequests::class)->version(request());

        $this->actingAs($member)->get(route('dashboard'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Data' => 'notifications',
        ])->assertOk()->assertJsonMissingPath('props.auth')->assertJsonPath('props.notifications.unreadCount', 0);
    }

    public function test_the_station_model_is_not_leaked_with_internal_columns(): void
    {
        $member = $this->createStationMember();

        $this->actingAs($member)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->missing('auth.activeStation.ledger_sequence')
            ->missing('auth.activeStation.archived_at'));
        $this->assertInstanceOf(Station::class, $member->currentStation);
    }

    public function test_the_shared_user_is_an_explicit_array_without_relations_or_internal_columns(): void
    {
        $member = $this->createStationMember(role: 'manager');
        $member->forceFill(['last_login_at' => now(), 'invitation_sent_at' => now()])->save();

        // Resolving the station and checking abilities loads currentStation, roles and permissions on the model.
        $this->assertNotNull($member->resolveCurrentStation());
        $this->assertTrue($member->can('viewAny', EquipmentItem::class));
        $this->assertTrue($member->relationLoaded('currentStation'));

        $this->actingAs($member)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.user', fn ($user): bool => array_keys(collect($user)->all()) === [
                'id', 'name', 'email', 'avatar', 'email_verified_at', 'appearance', 'admin_theme', 'created_at', 'updated_at',
            ])
            ->where('auth.user.id', $member->id)
            ->where('auth.user.name', $member->name)
            ->where('auth.user.email', $member->email)
            ->where('auth.user.email_verified_at', $member->email_verified_at?->toJSON())
            ->where('auth.user.appearance', 'system')
            ->where('auth.user.admin_theme', 'neutral')
            ->missing('auth.user.current_station')
            ->missing('auth.user.currentStation')
            ->missing('auth.user.current_station_id')
            ->missing('auth.user.roles')
            ->missing('auth.user.permissions')
            ->missing('auth.user.disabled_at')
            ->missing('auth.user.last_login_at')
            ->missing('auth.user.invitation_sent_at')
            ->missing('auth.user.password')
            ->missing('auth.user.two_factor_confirmed_at'));
    }

    public function test_guests_share_no_user(): void
    {
        $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('auth.user', null));
    }
}
