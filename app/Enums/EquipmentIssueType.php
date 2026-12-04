<?php

namespace App\Enums;

enum EquipmentIssueType: string
{
    case Damage = 'damage';
    case Missing = 'missing';
    case Maintenance = 'maintenance';
    case Preventive = 'preventive';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Damage => 'Dommage',
            self::Missing => 'Manquant',
            self::Maintenance => 'Maintenance',
            self::Preventive => 'Entretien préventif',
        };
    }
}
