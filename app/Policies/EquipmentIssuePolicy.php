<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\User;

class EquipmentIssuePolicy
{
    public const VIEW = 'equipment_issues.view';

    public const MANAGE = 'equipment_issues.manage';

    public const REPORT = 'equipment_issues.report';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE, self::REPORT];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les incidents de la station.',
        self::MANAGE => 'Démarrer une maintenance, remettre le matériel en service et résoudre les incidents.',
        self::REPORT => 'Signaler une panne ou un problème sur le matériel de la station.',
    ];

    public function viewAny(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::VIEW) && $station !== null && $user->canInStation($station, StationCapability::ManageMaintenance);
    }

    /**
     * Members who do not operate the station open the incident page limited to the incidents assigned to them.
     */
    public function viewAssigned(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    /**
     * Managers and technicians see every incident of their station; another member only the incidents assigned to them.
     */
    public function view(User $user, EquipmentIssue $issue): bool
    {
        if (! $user->can(self::VIEW)) {
            return false;
        }

        return $this->operatesIssueStation($user, $issue)
            || ($user->current_station_id === $issue->station_id && $issue->assignees()->whereKey($user->id)->exists());
    }

    public function resolve(User $user, EquipmentIssue $issue): bool
    {
        return $user->can(self::MANAGE) && $this->operatesIssueStation($user, $issue);
    }

    public function startMaintenance(User $user, EquipmentItem $equipmentItem): bool
    {
        return $user->can(self::MANAGE)
            && $user->current_station_id === $equipmentItem->station_id
            && $user->canInStation($equipmentItem->station, StationCapability::ManageMaintenance);
    }

    public function returnToService(User $user, EquipmentItem $equipmentItem): bool
    {
        return $this->startMaintenance($user, $equipmentItem);
    }

    /**
     * Any member of the active station may report a fault, on one of its items when an item is given.
     */
    public function report(User $user, ?EquipmentItem $equipmentItem = null): bool
    {
        return $user->can(self::REPORT)
            && $user->currentStation !== null
            && ($equipmentItem === null || $user->current_station_id === $equipmentItem->station_id);
    }

    private function operatesIssueStation(User $user, EquipmentIssue $issue): bool
    {
        return $user->current_station_id === $issue->station_id
            && $user->canInStation($issue->station, StationCapability::ManageMaintenance);
    }
}
