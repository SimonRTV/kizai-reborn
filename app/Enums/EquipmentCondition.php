<?php

namespace App\Enums;

enum EquipmentCondition: string
{
    case Good = 'good';
    case Worn = 'worn';
    case DamagedUsable = 'damaged_usable';
    case Unusable = 'unusable';
    case Missing = 'missing';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Good => 'Bon',
            self::Worn => 'Usé mais utilisable',
            self::DamagedUsable => 'Endommagé mais utilisable',
            self::Unusable => 'Inutilisable',
            self::Missing => 'Manquant',
        };
    }

    /**
     * Conditions that are followed up through an equipment issue (damage or loss).
     *
     * Whether a report needs an evidence photo is a separate rule (ConditionReportService::needsPhoto):
     * a missing item opens an issue but cannot be photographed.
     */
    public function opensIssue(): bool
    {
        return in_array($this, [self::DamagedUsable, self::Unusable, self::Missing], true);
    }
}
