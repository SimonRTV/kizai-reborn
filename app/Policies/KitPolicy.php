<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\Kit;
use App\Models\User;

class KitPolicy
{
    public const VIEW = 'kits.view';

    public const MANAGE = 'kits.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les kits.',
        self::MANAGE => 'Créer, modifier et archiver les kits.',
    ];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    public function view(User $user, Kit $kit): bool
    {
        return $user->can(self::VIEW) && $user->current_station_id === $kit->station_id;
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->canInStation($station, StationCapability::ManageCatalog);
    }

    /**
     * Archived kits are frozen: they can no longer be edited or archived again.
     */
    public function update(User $user, Kit $kit): bool
    {
        return $this->view($user, $kit)
            && $kit->archived_at === null
            && $user->can(self::MANAGE)
            && $user->canInStation($kit->station, StationCapability::ManageCatalog);
    }

    /**
     * Only an archived kit can be restored, by a manager of its station.
     */
    public function restore(User $user, Kit $kit): bool
    {
        return $this->view($user, $kit)
            && $kit->archived_at !== null
            && $user->can(self::MANAGE)
            && $user->canInStation($kit->station, StationCapability::ManageCatalog);
    }
}
