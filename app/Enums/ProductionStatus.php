<?php

namespace App\Enums;

enum ProductionStatus: string
{
    case Planned = 'planned';
    case Confirmed = 'confirmed';
    case Wrapped = 'wrapped';
    case Cancelled = 'cancelled';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Planned => 'Planifiée',
            self::Confirmed => 'Confirmée',
            self::Wrapped => 'Terminée',
            self::Cancelled => 'Annulée',
        };
    }
}
