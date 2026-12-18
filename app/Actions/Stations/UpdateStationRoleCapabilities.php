<?php

namespace App\Actions\Stations;

use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use App\Models\Station;

/**
 * Store what the technicians and members of a station may do, keeping only what differs from the defaults
 * so that a capability added later still follows its default in stations that never touched it.
 */
class UpdateStationRoleCapabilities
{
    /**
     * Roles whose capabilities a station may change; managers always hold them all.
     *
     * @var list<MembershipRole>
     */
    public const CONFIGURABLE_ROLES = [MembershipRole::Technician, MembershipRole::Member];

    /**
     * @param  array<string, list<string>>  $grantedByRole  capability values granted to each configurable role
     */
    public function handle(Station $station, array $grantedByRole): void
    {
        $overrides = [];

        foreach (self::CONFIGURABLE_ROLES as $role) {
            $granted = $grantedByRole[$role->value] ?? [];

            foreach (StationCapability::cases() as $capability) {
                $isGranted = in_array($capability->value, $granted, true);

                if ($isGranted !== in_array($role, $capability->defaultRoles(), true)) {
                    $overrides[$role->value][$capability->value] = $isGranted;
                }
            }
        }

        $station->update(['role_capabilities' => $overrides === [] ? null : $overrides]);
    }
}
