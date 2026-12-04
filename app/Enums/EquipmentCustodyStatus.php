<?php

namespace App\Enums;

enum EquipmentCustodyStatus: string
{
    case Available = 'available';
    case CheckedOut = 'checked_out';
    case PendingInspection = 'pending_inspection';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Available => 'Disponible',
            self::CheckedOut => 'Sorti',
            self::PendingInspection => 'Inspection en attente',
        };
    }
}
