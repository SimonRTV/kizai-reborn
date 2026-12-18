<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\User;

class EquipmentItemPolicy
{
    public const VIEW = 'equipment.view';

    public const MANAGE = 'equipment.manage';

    public const RETIRE = 'equipment.retire';

    public const PRINT_LABELS = 'equipment.print_labels';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE, self::RETIRE, self::PRINT_LABELS];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter le matériel de ses stations.',
        self::MANAGE => 'Créer et modifier le matériel, son état et ses photos.',
        self::RETIRE => 'Retirer du matériel du service.',
        self::PRINT_LABELS => 'Imprimer les étiquettes QR.',
    ];

    /** @var list<string> */
    public const SENSITIVE_PERMISSIONS = [self::RETIRE];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    public function view(User $user, EquipmentItem $equipmentItem): bool
    {
        return $user->can(self::VIEW) && $user->current_station_id === $equipmentItem->station_id;
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->canInStation($station, StationCapability::ManageCatalog);
    }

    public function update(User $user, EquipmentItem $equipmentItem): bool
    {
        return $this->view($user, $equipmentItem)
            && $user->can(self::MANAGE)
            && $user->canInStation($equipmentItem->station, StationCapability::ManageCatalog);
    }

    /**
     * Managers and technicians keep the condition and the catalog photo of an item up to date.
     */
    public function updateCondition(User $user, EquipmentItem $equipmentItem): bool
    {
        return $this->view($user, $equipmentItem)
            && $user->can(self::MANAGE)
            && $user->canInStation($equipmentItem->station, StationCapability::ManageMaintenance);
    }

    public function retire(User $user, EquipmentItem $equipmentItem): bool
    {
        return $this->update($user, $equipmentItem) && $user->can(self::RETIRE);
    }

    /**
     * Purchase value, warranty and supplier details are reserved to the managers of the station.
     */
    public function viewFinancials(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::VIEW) && $station !== null && $user->canInStation($station, StationCapability::ViewFinancials);
    }

    public function printLabels(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::PRINT_LABELS) && $station !== null && $user->canInStation($station, StationCapability::PrintLabels);
    }
}
