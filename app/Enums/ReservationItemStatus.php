<?php

namespace App\Enums;

enum ReservationItemStatus: string
{
    case Reserved = 'reserved';
    case Issued = 'issued';
    case NotIssued = 'not_issued';
    case ReturnReported = 'return_reported';
    case Returned = 'returned';
    case Missing = 'missing';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Reserved => 'Réservé',
            self::Issued => 'Remis',
            self::NotIssued => 'Non remis',
            self::ReturnReported => 'Retour signalé',
            self::Returned => 'Retourné',
            self::Missing => 'Manquant',
        };
    }

    public function isResolved(): bool
    {
        return in_array($this, [self::NotIssued, self::Returned, self::Missing], true);
    }
}
