<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use App\Models\Station;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationRoleCapabilityTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
    }

    public function test_a_station_without_custom_rights_follows_the_default_roles(): void
    {
        $this->assertTrue($this->station->allows(MembershipRole::Manager, StationCapability::ViewLedger));
        $this->assertTrue($this->station->allows(MembershipRole::Technician, StationCapability::OperateDesk));
        $this->assertFalse($this->station->allows(MembershipRole::Technician, StationCapability::ViewLedger));
        $this->assertFalse($this->station->allows(MembershipRole::Member, StationCapability::OperateDesk));
    }

    public function test_a_manager_grants_a_right_to_technicians_of_their_station_only(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $technician = $this->createStationMember($this->station, 'technician');
        $otherStation = $this->createStation();
        $otherTechnician = $this->createStationMember($otherStation, 'technician');

        $this->actingAs($technician)->get(route('ledger.index'))->assertForbidden();

        $this->actingAs($manager)
            ->put(route('station.roles.update'), ['capabilities' => [
                'technician' => [...$this->defaultsFor(MembershipRole::Technician), StationCapability::ViewLedger->value],
                'member' => [],
            ]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(['technician' => ['view_ledger' => true]], $this->station->refresh()->role_capabilities);
        $this->actingAs($technician)->get(route('ledger.index'))->assertOk();
        $this->actingAs($otherTechnician)->get(route('ledger.index'))->assertForbidden();
    }

    public function test_a_manager_withdraws_a_default_right_from_technicians(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $technician = $this->createStationMember($this->station, 'technician');

        $this->actingAs($technician)->get(route('inventory-audits.index'))->assertOk();

        $this->actingAs($manager)
            ->put(route('station.roles.update'), ['capabilities' => [
                'technician' => array_values(array_diff(
                    $this->defaultsFor(MembershipRole::Technician),
                    [StationCapability::RunInventoryAudits->value],
                )),
                'member' => [],
            ]])
            ->assertSessionHasNoErrors();

        $this->actingAs($technician)->get(route('inventory-audits.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('inventory-audits.index'))->assertOk();
    }

    public function test_saving_the_default_rights_stores_no_customisation(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $this->station->update(['role_capabilities' => ['member' => ['print_labels' => true]]]);

        $this->actingAs($manager)
            ->put(route('station.roles.update'), ['capabilities' => [
                'technician' => $this->defaultsFor(MembershipRole::Technician),
                'member' => $this->defaultsFor(MembershipRole::Member),
            ]])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->station->refresh()->role_capabilities);
    }

    public function test_a_right_cannot_be_granted_without_the_right_it_requires(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');

        $this->actingAs($manager)
            ->put(route('station.roles.update'), ['capabilities' => [
                'technician' => $this->defaultsFor(MembershipRole::Technician),
                'member' => [StationCapability::ManageReservations->value],
            ]])
            ->assertSessionHasErrors('capabilities.member');

        $this->assertNull($this->station->refresh()->role_capabilities);
    }

    public function test_the_rights_of_managers_and_unknown_rights_are_rejected(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');

        $this->actingAs($manager)
            ->put(route('station.roles.update'), ['capabilities' => [
                'manager' => [],
                'technician' => [],
                'member' => [],
            ]])
            ->assertSessionHasErrors('capabilities');

        $this->put(route('station.roles.update'), ['capabilities' => [
            'technician' => ['stations.administer'],
            'member' => [],
        ]])->assertSessionHasErrors('capabilities.technician.0');
    }

    public function test_only_managers_open_and_change_the_role_rights(): void
    {
        $technician = $this->createStationMember($this->station, 'technician');
        $manager = $this->createStationMember($this->station, 'manager');

        $this->actingAs($technician)->get(route('station.roles.edit'))->assertForbidden();
        $this->put(route('station.roles.update'), ['capabilities' => ['technician' => [], 'member' => []]])->assertForbidden();

        $this->actingAs($manager)
            ->get(route('station.roles.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('stations/Roles')
                ->has('capabilities', count(StationCapability::cases()))
                ->where('granted.technician', $this->defaultsFor(MembershipRole::Technician))
                ->where('granted.member', [])
                ->where('sections.1.key', 'roles'));
    }

    public function test_members_granted_the_equipment_desk_collect_equipment_themselves(): void
    {
        $member = $this->createStationMember($this->station);

        $this->assertFalse($member->canSelfServiceFor($this->station));

        $this->station->update(['role_capabilities' => ['member' => ['operate_desk' => true]]]);

        $this->assertTrue($member->canSelfServiceFor($this->station));
        $this->assertSame(['manager', 'technician', 'member'], $this->station->rolesAllowedTo(StationCapability::OperateDesk));
    }

    /**
     * @return list<string>
     */
    private function defaultsFor(MembershipRole $role): array
    {
        return array_values(array_map(
            fn (StationCapability $capability): string => $capability->value,
            array_filter(StationCapability::cases(), fn (StationCapability $capability): bool => in_array($role, $capability->defaultRoles(), true)),
        ));
    }
}
