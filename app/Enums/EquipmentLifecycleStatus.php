<?php

namespace App\Enums;

enum EquipmentLifecycleStatus: string
{
    case Active = 'active';
    case Maintenance = 'maintenance';
    case Missing = 'missing';
    case Retired = 'retired';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'Actif',
            self::Maintenance => 'Maintenance',
            self::Missing => 'Manquant',
            self::Retired => 'Retiré du service',
        };
    }
}
