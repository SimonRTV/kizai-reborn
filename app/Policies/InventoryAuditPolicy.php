<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\InventoryAudit;
use App\Models\User;

class InventoryAuditPolicy
{
    public const VIEW = 'inventory_audits.view';

    public const MANAGE = 'inventory_audits.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les inventaires physiques.',
        self::MANAGE => 'Démarrer, scanner, clôturer et annuler les inventaires.',
    ];

    public function viewAny(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::VIEW) && $station !== null && $user->canInStation($station, StationCapability::RunInventoryAudits);
    }

    public function view(User $user, InventoryAudit $inventoryAudit): bool
    {
        return $user->can(self::VIEW) && $this->operatesAuditStation($user, $inventoryAudit);
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->canInStation($station, StationCapability::RunInventoryAudits);
    }

    public function scan(User $user, InventoryAudit $inventoryAudit): bool
    {
        return $user->can(self::MANAGE) && $this->operatesAuditStation($user, $inventoryAudit);
    }

    public function complete(User $user, InventoryAudit $inventoryAudit): bool
    {
        return $user->can(self::MANAGE) && $this->operatesAuditStation($user, $inventoryAudit);
    }

    /**
     * Abandon an inventory in progress without reconciling anything.
     */
    public function cancel(User $user, InventoryAudit $inventoryAudit): bool
    {
        return $user->can(self::MANAGE) && $this->operatesAuditStation($user, $inventoryAudit);
    }

    private function operatesAuditStation(User $user, InventoryAudit $inventoryAudit): bool
    {
        return $user->current_station_id === $inventoryAudit->station_id
            && $user->canInStation($inventoryAudit->station, StationCapability::RunInventoryAudits);
    }
}
