<?php

namespace Tests\Feature\Material;

use App\Actions\Permissions\DiscoverPolicyPermissions;
use App\Actions\Stations\AssignStationTeamRole;
use App\Actions\Stations\EnsureStationTeamRole;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Production;
use App\Models\User;
use App\Policies\EquipmentCategoryPolicy;
use App\Policies\EquipmentIssuePolicy;
use App\Policies\EquipmentItemPolicy;
use App\Policies\InventoryAuditPolicy;
use App\Policies\KitPolicy;
use App\Policies\LedgerEntryPolicy;
use App\Policies\LocationPolicy;
use App\Policies\MaintenancePlanPolicy;
use App\Policies\ProductionPolicy;
use App\Policies\ReservationPolicy;
use App\Policies\RolePolicy;
use App\Policies\StationPolicy;
use App\Policies\VehiclePolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class MaterialPermissionsTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Material permissions of the baseline team role: administrator-level ones (StationPolicy::ADMINISTRATION_PERMISSIONS) are left out.
     *
     * @return list<string>
     */
    private function materialPermissions(): array
    {
        return array_values(array_diff($this->declaredMaterialPermissions(), StationPolicy::ADMINISTRATION_PERMISSIONS));
    }

    /**
     * @return list<string>
     */
    private function declaredMaterialPermissions(): array
    {
        return [
            ...StationPolicy::PERMISSIONS,
            ...LocationPolicy::PERMISSIONS,
            ...EquipmentCategoryPolicy::PERMISSIONS,
            ...EquipmentItemPolicy::PERMISSIONS,
            ...KitPolicy::PERMISSIONS,
            ...ReservationPolicy::PERMISSIONS,
            ...LedgerEntryPolicy::PERMISSIONS,
            ...EquipmentIssuePolicy::PERMISSIONS,
            ...InventoryAuditPolicy::PERMISSIONS,
            ...ProductionPolicy::PERMISSIONS,
            ...VehiclePolicy::PERMISSIONS,
            ...MaintenancePlanPolicy::PERMISSIONS,
        ];
    }

    public function test_permission_sync_creates_every_material_permission_with_a_french_description(): void
    {
        $this->artisan('permissions:sync')->assertSuccessful();

        $permissions = $this->materialPermissions();

        $this->assertCount(31, array_unique($permissions));
        $this->assertSame($permissions, EnsureStationTeamRole::permissions());

        foreach ($permissions as $permission) {
            $this->assertTrue(Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists(), $permission);
        }

        $descriptions = [
            ...StationPolicy::PERMISSION_DESCRIPTIONS,
            ...LocationPolicy::PERMISSION_DESCRIPTIONS,
            ...EquipmentCategoryPolicy::PERMISSION_DESCRIPTIONS,
            ...EquipmentItemPolicy::PERMISSION_DESCRIPTIONS,
            ...KitPolicy::PERMISSION_DESCRIPTIONS,
            ...ReservationPolicy::PERMISSION_DESCRIPTIONS,
            ...LedgerEntryPolicy::PERMISSION_DESCRIPTIONS,
            ...EquipmentIssuePolicy::PERMISSION_DESCRIPTIONS,
            ...InventoryAuditPolicy::PERMISSION_DESCRIPTIONS,
            ...ProductionPolicy::PERMISSION_DESCRIPTIONS,
            ...VehiclePolicy::PERMISSION_DESCRIPTIONS,
            ...MaintenancePlanPolicy::PERMISSION_DESCRIPTIONS,
        ];
        $this->assertSame([], array_values(array_diff($permissions, array_keys($descriptions))));
        $this->assertSame('Exporter le registre en CSV.', $descriptions[LedgerEntryPolicy::EXPORT]);
        $this->assertSame('equipment_issues.report', EquipmentIssuePolicy::REPORT);
        $this->assertContains(EquipmentIssuePolicy::REPORT, $permissions);

        $administrator = Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web');
        $this->assertTrue($administrator->hasAllPermissions($permissions));
    }

    public function test_the_station_administration_permission_is_reserved_for_administrators(): void
    {
        $this->artisan('permissions:sync')->assertSuccessful();
        $teamRole = app(EnsureStationTeamRole::class)->handle();

        $this->assertSame([StationPolicy::ADMINISTER], StationPolicy::ADMINISTRATION_PERMISSIONS);
        $this->assertContains(StationPolicy::ADMINISTER, StationPolicy::PERMISSIONS);
        $this->assertContains(StationPolicy::ADMINISTER, StationPolicy::SENSITIVE_PERMISSIONS);
        $this->assertArrayHasKey(StationPolicy::ADMINISTER, StationPolicy::PERMISSION_DESCRIPTIONS);
        $this->assertNotContains(StationPolicy::ADMINISTER, EnsureStationTeamRole::permissions());
        $this->assertFalse($teamRole->hasPermissionTo(StationPolicy::ADMINISTER));
        $this->assertTrue(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web')->hasPermissionTo(StationPolicy::ADMINISTER));
    }

    public function test_permission_labels_are_translated_in_the_role_manager_catalog(): void
    {
        $this->assertSame('Registre', __('Ledger'));
        $this->assertSame('Imprimer les étiquettes', __('Print Labels'));
        $this->assertSame('Inspecter les retours', __('Inspect Returns'));
        $this->assertSame('Catégories de matériel', __('Equipment Categories'));
        $this->assertSame('Véhicules', __('Vehicles'));
        $this->assertSame('Plans de maintenance', __('Maintenance Plans'));
        $this->assertSame('Signaler', __('Report'));
    }

    public function test_new_material_permissions_are_grouped_and_described_in_the_role_manager_catalog(): void
    {
        $catalog = app(DiscoverPolicyPermissions::class)->handle();

        $this->assertSame([
            'label' => 'Signaler',
            'description' => 'Signaler une panne ou un problème sur le matériel de la station.',
            'group' => 'equipment_issues',
            'group_label' => 'Incidents',
            'sensitive' => false,
        ], $catalog->find(EquipmentIssuePolicy::REPORT));
        $this->assertSame('Productions', $catalog->find(ProductionPolicy::MANAGE)['group_label'] ?? null);
        $this->assertSame('Véhicules', $catalog->find(VehiclePolicy::VIEW)['group_label'] ?? null);
        $this->assertSame('Plans de maintenance', $catalog->find(MaintenancePlanPolicy::MANAGE)['group_label'] ?? null);
        $this->assertSame('Gérer', $catalog->find(MaintenancePlanPolicy::MANAGE)['label'] ?? null);
    }

    public function test_the_station_team_role_is_idempotent_and_holds_every_material_permission(): void
    {
        $first = app(EnsureStationTeamRole::class)->handle();
        $second = app(EnsureStationTeamRole::class)->handle();

        $this->assertTrue($first->is($second));
        $this->assertSame('Équipe de station', $first->name);
        $this->assertSame(1, Role::query()->where('name', 'Équipe de station')->count());
        $this->assertSame(31, $second->permissions()->count());
        $this->assertTrue($second->fresh()?->hasAllPermissions($this->materialPermissions()));
        $this->assertNotContains('users.view', $second->permissions->pluck('name')->all());
    }

    /**
     * @return list<string>
     */
    private function foundationPermissions(): array
    {
        return [
            ...ProductionPolicy::PERMISSIONS,
            ...VehiclePolicy::PERMISSIONS,
            ...MaintenancePlanPolicy::PERMISSIONS,
            EquipmentIssuePolicy::REPORT,
        ];
    }

    private function foundationPermissionsMigration(): Migration
    {
        $migration = require database_path('migrations/2026_12_05_100010_grant_foundation_permissions_to_station_team_role.php');

        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }

    public function test_an_existing_team_role_is_topped_up_with_the_foundation_permissions(): void
    {
        $this->artisan('permissions:sync')->assertSuccessful();
        $role = app(EnsureStationTeamRole::class)->handle();
        $role->revokePermissionTo($this->foundationPermissions());
        Permission::query()->where('name', VehiclePolicy::MANAGE)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $member = $this->createStationMember();

        $this->assertSame(24, $role->permissions()->count());
        $this->assertFalse($member->can('viewAny', Production::class));

        $this->foundationPermissionsMigration()->up();
        $this->foundationPermissionsMigration()->up();

        $role = Role::findByName('Équipe de station', 'web');
        $member = $member->fresh() ?? $member;

        $this->assertSame(31, $role->permissions()->count());
        $this->assertTrue($role->hasAllPermissions($this->materialPermissions()));
        $this->assertSame(1, Permission::query()->where('name', VehiclePolicy::MANAGE)->count());
        $this->assertTrue($member->can('viewAny', Production::class));
        $this->assertTrue($member->can('report', EquipmentIssue::class));
    }

    public function test_the_foundation_permissions_migration_keeps_customised_grants_and_other_roles(): void
    {
        $this->artisan('permissions:sync')->assertSuccessful();
        $role = app(EnsureStationTeamRole::class)->handle();
        $role->revokePermissionTo([LedgerEntryPolicy::EXPORT, ...$this->foundationPermissions()]);
        $other = Role::findOrCreate('Stagiaires', 'web');
        $administratorPermissions = Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web')->permissions()->count();

        $this->foundationPermissionsMigration()->up();

        $role = Role::findByName('Équipe de station', 'web');

        $this->assertTrue($role->hasAllPermissions($this->foundationPermissions()));
        $this->assertFalse($role->hasPermissionTo(LedgerEntryPolicy::EXPORT));
        $this->assertSame(0, $other->permissions()->count());
        $this->assertSame($administratorPermissions, Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web')->permissions()->count());
    }

    public function test_the_foundation_permissions_migration_does_nothing_without_a_team_role(): void
    {
        $this->foundationPermissionsMigration()->up();

        $this->assertSame(0, Role::query()->count());
        $this->assertSame(0, Permission::query()->count());
    }

    public function test_assigning_the_team_role_is_idempotent(): void
    {
        $user = User::factory()->create();

        app(AssignStationTeamRole::class)->handle($user);
        app(AssignStationTeamRole::class)->handle($user);

        $this->assertSame(['Équipe de station'], $user->fresh()?->getRoleNames()->all());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function ledgerAccessMatrix(): array
    {
        return [
            'member with the team role' => ['member', true],
            'manager without ledger.view' => ['manager', false],
        ];
    }

    #[DataProvider('ledgerAccessMatrix')]
    public function test_ledger_access_needs_both_the_permission_and_a_managing_membership(string $role, bool $withLedgerPermission): void
    {
        $this->setUpStationPermissions();
        $user = $this->createStationMember(role: $role);

        if (! $withLedgerPermission) {
            $this->revokeMaterialPermission($user, LedgerEntryPolicy::VIEW);
        }

        $this->assertFalse($user->can('viewAny', LedgerEntry::class));
    }

    public function test_manager_with_the_team_role_can_view_the_ledger(): void
    {
        $this->setUpStationPermissions();
        $manager = $this->createStationMember(role: 'manager');

        $this->assertTrue($manager->can('viewAny', LedgerEntry::class));
    }

    public function test_administrator_without_membership_cannot_view_station_equipment(): void
    {
        $this->setUpStationPermissions();
        $station = $this->createStation();
        $equipment = EquipmentItem::factory()->for($station)->create();
        $administrator = $this->createStationMember(role: 'manager', withTeamRole: false);
        $administrator->assignRole(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web'));
        $this->assertFalse($administrator->belongsToStation($station));

        $this->assertTrue($administrator->can(EquipmentItemPolicy::VIEW));
        $this->assertFalse($administrator->can('view', $equipment));
        $this->assertFalse($administrator->can('update', $equipment));
    }

    public function test_policies_are_auto_discovered_for_material_models(): void
    {
        $this->setUpStationPermissions();
        $member = $this->createStationMember();
        $equipment = EquipmentItem::factory()->for($member->currentStation)->create();

        $this->assertTrue($member->can('view', $equipment));
        $this->assertFalse($member->can('update', $equipment));
        $this->assertFalse($member->can('create', EquipmentItem::class));
    }
}
