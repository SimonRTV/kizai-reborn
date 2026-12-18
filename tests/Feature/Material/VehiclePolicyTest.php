<?php

namespace Tests\Feature\Material;

use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\RolePolicy;
use App\Policies\VehiclePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class VehiclePolicyTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStationPermissions();
        $this->station = $this->createStation();
    }

    public function test_it_declares_its_permissions_with_french_descriptions(): void
    {
        $this->assertSame(['vehicles.view', 'vehicles.manage'], VehiclePolicy::PERMISSIONS);
        $this->assertSame(VehiclePolicy::PERMISSIONS, array_keys(VehiclePolicy::PERMISSION_DESCRIPTIONS));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function stationRoles(): array
    {
        return ['member' => ['member', false], 'technician' => ['technician', false], 'manager' => ['manager', true]];
    }

    #[DataProvider('stationRoles')]
    public function test_members_view_vehicles_and_only_managers_write_them(string $role, bool $canWrite): void
    {
        $user = $this->createStationMember($this->station, $role);
        $vehicle = Vehicle::factory()->for($this->station)->create();

        $this->assertTrue($user->can('viewAny', Vehicle::class));
        $this->assertTrue($user->can('view', $vehicle));
        $this->assertSame($canWrite, $user->can('create', Vehicle::class));
        $this->assertSame($canWrite, $user->can('update', $vehicle));
        $this->assertSame($canWrite, $user->can('archive', $vehicle));
    }

    public function test_viewing_needs_the_view_permission(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $vehicle = Vehicle::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($manager, VehiclePolicy::VIEW);

        $this->assertFalse($manager->can('viewAny', Vehicle::class));
        $this->assertFalse($manager->can('view', $vehicle));
        $this->assertTrue($manager->can('update', $vehicle));
    }

    public function test_writing_needs_the_manage_permission(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $vehicle = Vehicle::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($owner, VehiclePolicy::MANAGE);

        $this->assertTrue($owner->can('view', $vehicle));
        $this->assertFalse($owner->can('create', Vehicle::class));
        $this->assertFalse($owner->can('update', $vehicle));
        $this->assertFalse($owner->can('archive', $vehicle));
    }

    public function test_users_without_a_current_station_cannot_list_or_create_vehicles(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName((string) config('stations.team_role'), 'web'));

        $this->assertFalse($user->can('viewAny', Vehicle::class));
        $this->assertFalse($user->can('create', Vehicle::class));
    }

    public function test_vehicles_of_another_station_are_out_of_reach(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $foreignStation = $this->createStation();
        $this->attachToStation($owner, $foreignStation, 'manager');
        $foreign = Vehicle::factory()->for($foreignStation)->create();

        $this->assertFalse($owner->can('view', $foreign));
        $this->assertFalse($owner->can('update', $foreign));
        $this->assertFalse($owner->can('archive', $foreign));
    }

    public function test_administrators_without_membership_get_no_bypass(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create();
        $administrator = $this->createStationMember(role: 'manager', withTeamRole: false);
        $administrator->assignRole(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web'));

        $this->assertTrue($administrator->can(VehiclePolicy::MANAGE));
        $this->assertFalse($administrator->can('view', $vehicle));
        $this->assertFalse($administrator->can('update', $vehicle));
    }
}
