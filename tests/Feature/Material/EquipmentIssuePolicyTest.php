<?php

namespace Tests\Feature\Material;

use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentIssuePolicyTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private EquipmentItem $equipment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStationPermissions();
        $this->station = $this->createStation();
        $this->equipment = EquipmentItem::factory()->for($this->station)->create();
    }

    public function test_it_declares_the_report_permission_with_a_french_description(): void
    {
        $this->assertSame(
            ['equipment_issues.view', 'equipment_issues.manage', 'equipment_issues.report'],
            EquipmentIssuePolicy::PERMISSIONS,
        );
        $this->assertSame(EquipmentIssuePolicy::PERMISSIONS, array_keys(EquipmentIssuePolicy::PERMISSION_DESCRIPTIONS));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stationRoles(): array
    {
        return ['member' => ['member'], 'technician' => ['technician'], 'manager' => ['manager']];
    }

    #[DataProvider('stationRoles')]
    public function test_every_station_member_can_report_a_fault_on_station_equipment(string $role): void
    {
        $user = $this->createStationMember($this->station, $role);

        $this->assertTrue($user->can('report', EquipmentIssue::class));
        $this->assertTrue($user->can('report', [EquipmentIssue::class, $this->equipment]));
    }

    public function test_reporting_needs_the_report_permission(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($manager, EquipmentIssuePolicy::REPORT);

        $this->assertFalse($manager->can('report', EquipmentIssue::class));
        $this->assertFalse($manager->can('report', [EquipmentIssue::class, $this->equipment]));
        $this->assertTrue($manager->can('startMaintenance', [EquipmentIssue::class, $this->equipment]));
    }

    public function test_equipment_of_another_station_cannot_be_reported(): void
    {
        $member = $this->createStationMember($this->station);
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();

        $this->assertFalse($member->can('report', [EquipmentIssue::class, $foreign]));
    }

    public function test_users_without_a_current_station_cannot_report(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName((string) config('stations.team_role'), 'web'));

        $this->assertTrue($user->can(EquipmentIssuePolicy::REPORT));
        $this->assertFalse($user->can('report', EquipmentIssue::class));
        $this->assertFalse($user->can('report', [EquipmentIssue::class, $this->equipment]));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function returnToServiceMatrix(): array
    {
        return ['member' => ['member', false], 'technician' => ['technician', true], 'manager' => ['manager', true]];
    }

    #[DataProvider('returnToServiceMatrix')]
    public function test_returning_equipment_to_service_follows_the_start_maintenance_rule(string $role, bool $allowed): void
    {
        $user = $this->createStationMember($this->station, $role);

        $this->assertSame($allowed, $user->can('returnToService', [EquipmentIssue::class, $this->equipment]));
        $this->assertSame(
            $user->can('startMaintenance', [EquipmentIssue::class, $this->equipment]),
            $user->can('returnToService', [EquipmentIssue::class, $this->equipment]),
        );
    }

    public function test_returning_to_service_needs_the_manage_permission_and_the_same_station(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();

        $this->assertFalse($manager->can('returnToService', [EquipmentIssue::class, $foreign]));

        $this->revokeMaterialPermission($manager, EquipmentIssuePolicy::MANAGE);

        $this->assertFalse($manager->can('returnToService', [EquipmentIssue::class, $this->equipment]));
    }
}
