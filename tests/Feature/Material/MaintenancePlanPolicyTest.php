<?php

namespace Tests\Feature\Material;

use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Policies\MaintenancePlanPolicy;
use App\Policies\RolePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class MaintenancePlanPolicyTest extends TestCase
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
        $this->assertSame(['maintenance_plans.view', 'maintenance_plans.manage'], MaintenancePlanPolicy::PERMISSIONS);
        $this->assertSame(MaintenancePlanPolicy::PERMISSIONS, array_keys(MaintenancePlanPolicy::PERMISSION_DESCRIPTIONS));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function stationRoles(): array
    {
        return ['member' => ['member', false], 'technician' => ['technician', true], 'manager' => ['manager', true]];
    }

    #[DataProvider('stationRoles')]
    public function test_members_view_plans_and_only_the_equipment_desk_writes_them(string $role, bool $canWrite): void
    {
        $user = $this->createStationMember($this->station, $role);
        $plan = MaintenancePlan::factory()->for($this->station)->create();

        $this->assertTrue($user->can('viewAny', MaintenancePlan::class));
        $this->assertTrue($user->can('view', $plan));
        $this->assertSame($canWrite, $user->can('create', MaintenancePlan::class));
        $this->assertSame($canWrite, $user->can('update', $plan));
        $this->assertSame($canWrite, $user->can('delete', $plan));
    }

    public function test_viewing_needs_the_view_permission(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $plan = MaintenancePlan::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($manager, MaintenancePlanPolicy::VIEW);

        $this->assertFalse($manager->can('viewAny', MaintenancePlan::class));
        $this->assertFalse($manager->can('view', $plan));
        $this->assertTrue($manager->can('update', $plan));
    }

    public function test_writing_needs_the_manage_permission(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $plan = MaintenancePlan::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($owner, MaintenancePlanPolicy::MANAGE);

        $this->assertTrue($owner->can('view', $plan));
        $this->assertFalse($owner->can('create', MaintenancePlan::class));
        $this->assertFalse($owner->can('update', $plan));
        $this->assertFalse($owner->can('delete', $plan));
    }

    public function test_users_without_a_current_station_cannot_list_or_create_plans(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName((string) config('stations.team_role'), 'web'));

        $this->assertFalse($user->can('viewAny', MaintenancePlan::class));
        $this->assertFalse($user->can('create', MaintenancePlan::class));
    }

    public function test_plans_of_another_station_are_out_of_reach(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $foreignStation = $this->createStation();
        $this->attachToStation($owner, $foreignStation, 'manager');
        $foreign = MaintenancePlan::factory()->for($foreignStation)->create();

        $this->assertFalse($owner->can('view', $foreign));
        $this->assertFalse($owner->can('update', $foreign));
        $this->assertFalse($owner->can('delete', $foreign));
    }

    public function test_administrators_without_membership_get_no_bypass(): void
    {
        $plan = MaintenancePlan::factory()->for($this->station)->create();
        $administrator = $this->createStationMember(role: 'manager', withTeamRole: false);
        $administrator->assignRole(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web'));

        $this->assertTrue($administrator->can(MaintenancePlanPolicy::MANAGE));
        $this->assertFalse($administrator->can('view', $plan));
        $this->assertFalse($administrator->can('update', $plan));
    }
}
