<?php

namespace App\Policies;

use App\Models\EquipmentCategory;
use App\Models\User;

class EquipmentCategoryPolicy
{
    public const MANAGE = 'equipment_categories.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::MANAGE => 'Créer et modifier les catégories de matériel.',
    ];

    public function viewAny(User $user): bool
    {
        return $user->currentStation !== null;
    }

    public function view(User $user, EquipmentCategory $category): bool
    {
        return $user->current_station_id === $category->station_id;
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->managesStation($station);
    }

    public function update(User $user, EquipmentCategory $category): bool
    {
        return $user->can(self::MANAGE) && $this->view($user, $category) && $user->managesStation($category->station);
    }
}
