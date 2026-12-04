<?php

namespace Tests\Feature\Material;

use App\Models\Production;
use App\Models\Station;
use App\Models\User;
use App\Policies\ProductionPolicy;
use App\Policies\RolePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ProductionPolicyTest extends TestCase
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
        $this->assertSame(['productions.view', 'productions.manage'], ProductionPolicy::PERMISSIONS);
        $this->assertSame(ProductionPolicy::PERMISSIONS, array_keys(ProductionPolicy::PERMISSION_DESCRIPTIONS));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stationRoles(): array
    {
        return ['member' => ['member'], 'manager' => ['manager'], 'owner' => ['owner']];
    }

    #[DataProvider('stationRoles')]
    public function test_every_station_member_can_list_view_and_create_productions(string $role): void
    {
        $user = $this->createStationMember($this->station, $role);
        $production = Production::factory()->for($this->station)->create();

        $this->assertTrue($user->can('viewAny', Production::class));
        $this->assertTrue($user->can('view', $production));
        $this->assertTrue($user->can('create', Production::class));
    }

    public function test_viewing_needs_the_view_permission(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $production = Production::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($manager, ProductionPolicy::VIEW);

        $this->assertFalse($manager->can('viewAny', Production::class));
        $this->assertFalse($manager->can('view', $production));
        $this->assertTrue($manager->can('update', $production));
    }

    public function test_writing_needs_the_manage_permission(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $production = Production::factory()->for($this->station)->create(['created_by_id' => $manager->id]);
        $this->revokeMaterialPermission($manager, ProductionPolicy::MANAGE);

        $this->assertTrue($manager->can('view', $production));
        $this->assertFalse($manager->can('create', Production::class));
        $this->assertFalse($manager->can('update', $production));
        $this->assertFalse($manager->can('archive', $production));
    }

    public function test_users_without_a_current_station_cannot_list_or_create_productions(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName((string) config('stations.team_role'), 'web'));

        $this->assertTrue($user->can(ProductionPolicy::VIEW));
        $this->assertFalse($user->can('viewAny', Production::class));
        $this->assertFalse($user->can('create', Production::class));
    }

    public function test_productions_of_another_station_are_out_of_reach(): void
    {
        $owner = $this->createStationMember($this->station, 'owner');
        $foreignStation = $this->createStation();
        $this->attachToStation($owner, $foreignStation, 'owner');
        $foreign = Production::factory()->for($foreignStation)->create([
            'created_by_id' => $owner->id,
            'lead_user_id' => $owner->id,
        ]);

        $this->assertFalse($owner->can('view', $foreign));
        $this->assertFalse($owner->can('update', $foreign));
        $this->assertFalse($owner->can('archive', $foreign));
    }

    #[DataProvider('managingRoles')]
    public function test_station_managers_can_update_and_archive_any_production_of_their_station(string $role): void
    {
        $manager = $this->createStationMember($this->station, $role);
        $production = Production::factory()->for($this->station)->create();

        $this->assertTrue($manager->can('update', $production));
        $this->assertTrue($manager->can('archive', $production));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function managingRoles(): array
    {
        return ['manager' => ['manager'], 'owner' => ['owner']];
    }

    public function test_a_member_can_update_and_archive_only_the_productions_they_created_or_lead(): void
    {
        $member = $this->createStationMember($this->station);
        $created = Production::factory()->for($this->station)->create(['created_by_id' => $member->id]);
        $led = Production::factory()->for($this->station)->ledBy($member)->create();
        $other = Production::factory()->for($this->station)->create();
        $crewed = Production::factory()->for($this->station)->create();
        $crewed->crew()->attach($member, ['role_label' => 'Cadreur']);

        foreach ([$created, $led] as $production) {
            $this->assertTrue($member->can('update', $production));
            $this->assertTrue($member->can('archive', $production));
        }

        foreach ([$other, $crewed] as $production) {
            $this->assertTrue($member->can('view', $production));
            $this->assertFalse($member->can('update', $production));
            $this->assertFalse($member->can('archive', $production));
        }
    }

    public function test_administrators_without_membership_get_no_bypass(): void
    {
        $production = Production::factory()->for($this->station)->create();
        $administrator = $this->createStationMember(role: 'owner', withTeamRole: false);
        $administrator->assignRole(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web'));

        $this->assertTrue($administrator->can(ProductionPolicy::MANAGE));
        $this->assertFalse($administrator->can('view', $production));
        $this->assertFalse($administrator->can('update', $production));
    }
}
