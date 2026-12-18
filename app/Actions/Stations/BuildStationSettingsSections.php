<?php

namespace App\Actions\Stations;

use App\Models\EquipmentCategory;
use App\Models\Location;
use App\Models\User;

/**
 * List the station settings pages the user may open, in the order of the settings tabs.
 *
 * @phpstan-type StationSettingsSection array{key: string, title: string, href: string}
 */
class BuildStationSettingsSections
{
    /**
     * @return list<StationSettingsSection>
     */
    public function handle(User $user): array
    {
        $sections = [
            ['key' => 'station', 'title' => 'Station et équipe', 'href' => route('station.edit', absolute: false)],
        ];
        $station = $user->currentStation;

        if ($station !== null && $user->can('manageRoles', $station)) {
            $sections[] = ['key' => 'roles', 'title' => 'Rôles', 'href' => route('station.roles.edit', absolute: false)];
        }

        if ($user->can('create', Location::class)) {
            $sections[] = ['key' => 'locations', 'title' => 'Emplacements', 'href' => route('locations.index', absolute: false)];
        }

        if ($user->can('create', EquipmentCategory::class)) {
            $sections[] = ['key' => 'categories', 'title' => 'Catégories', 'href' => route('equipment-categories.index', absolute: false)];
        }

        return $sections;
    }
}
