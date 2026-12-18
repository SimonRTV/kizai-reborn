<?php

namespace App\Enums;

enum EquipmentIssueType: string
{
    case Damage = 'damage';
    case Missing = 'missing';
    case Maintenance = 'maintenance';
    case Preventive = 'preventive';

    /**
     * Whether the issue is workshop work followed on the maintenance page (incidents stay on the issues page).
     */
    public function isMaintenanceWork(): bool
    {
        return in_array($this, self::maintenanceWork(), true);
    }

    /**
     * The types that are maintenance work: a started maintenance and a preventive work order.
     *
     * @return list<self>
     */
    public static function maintenanceWork(): array
    {
        return [self::Maintenance, self::Preventive];
    }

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
