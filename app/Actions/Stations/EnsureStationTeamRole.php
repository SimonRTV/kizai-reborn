<?php

namespace App\Actions\Stations;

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
use App\Policies\StationPolicy;
use App\Policies\VehiclePolicy;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Create the baseline station team role and grant it every material permission.
 *
 * Station membership (manager, technician, member) still decides what a holder may do inside a station.
 */
class EnsureStationTeamRole
{
    /** @var list<class-string> */
    public const MATERIAL_POLICIES = [
        StationPolicy::class,
        LocationPolicy::class,
        EquipmentCategoryPolicy::class,
        EquipmentItemPolicy::class,
        KitPolicy::class,
        ReservationPolicy::class,
        LedgerEntryPolicy::class,
        EquipmentIssuePolicy::class,
        InventoryAuditPolicy::class,
        ProductionPolicy::class,
        VehiclePolicy::class,
        MaintenancePlanPolicy::class,
    ];

    public function __construct(private PermissionRegistrar $permissionRegistrar) {}

    /**
     * Every permission declared by the material policies, in declaration order.
     *
     * Administrator-level permissions (StationPolicy::ADMINISTRATION_PERMISSIONS) stay out of the baseline role.
     *
     * @return list<string>
     */
    public static function permissions(): array
    {
        return array_values(array_diff(array_unique(array_merge(...array_map(
            fn (string $policy): array => $policy::PERMISSIONS,
            self::MATERIAL_POLICIES,
        ))), StationPolicy::ADMINISTRATION_PERMISSIONS));
    }

    public function handle(): Role
    {
        $role = DB::transaction(function (): Role {
            $role = Role::query()->firstOrCreate(['name' => (string) config('stations.team_role'), 'guard_name' => 'web']);
            $permissions = array_map(
                fn (string $permission): Permission => Permission::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']),
                self::permissions(),
            );
            $role->givePermissionTo($permissions);

            return $role;
        });

        $this->permissionRegistrar->forgetCachedPermissions();

        return $role;
    }
}
