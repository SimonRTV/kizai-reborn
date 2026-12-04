<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Material permissions introduced together with productions, vehicles, maintenance plans and fault reporting.
     *
     * @var list<string>
     */
    private const PERMISSIONS = [
        'productions.view',
        'productions.manage',
        'vehicles.view',
        'vehicles.manage',
        'maintenance_plans.view',
        'maintenance_plans.manage',
        'equipment_issues.report',
    ];

    /**
     * Top up a station team role that already exists, so current members reach the new features.
     *
     * A database without the role needs nothing: EnsureStationTeamRole grants every material permission on creation.
     */
    public function up(): void
    {
        $role = Role::query()
            ->where('name', (string) config('stations.team_role'))
            ->where('guard_name', 'web')
            ->first();

        if ($role === null) {
            return;
        }

        $role->givePermissionTo(array_map(
            fn (string $permission): Permission => Permission::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']),
            self::PERMISSIONS,
        ));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The grants are kept: a role edited since then cannot be told apart from the topped-up one.
     */
    public function down(): void {}
};
