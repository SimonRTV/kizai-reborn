<?php

namespace App\Enums;

enum ConditionReportPhase: string
{
    case Checkout = 'checkout';
    case ReturnReported = 'return_reported';
    case ReturnAccepted = 'return_accepted';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Checkout => 'Sortie',
            self::ReturnReported => 'Retour signalé',
            self::ReturnAccepted => 'Retour accepté',
        };
    }
}
