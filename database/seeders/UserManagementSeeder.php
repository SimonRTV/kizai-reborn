<?php

namespace Database\Seeders;

use App\Actions\Permissions\SyncPolicyPermissions;
use App\Actions\Stations\EnsureStationTeamRole;
use Illuminate\Database\Seeder;

class UserManagementSeeder extends Seeder
{
    public function __construct(
        private SyncPolicyPermissions $syncPolicyPermissions,
        private EnsureStationTeamRole $ensureStationTeamRole,
    ) {}

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->syncPolicyPermissions->handle();
        $this->ensureStationTeamRole->handle();
    }
}
