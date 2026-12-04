<?php

namespace App\Enums;

enum ReservationStatus: string
{
    case Draft = 'draft';
    case Requested = 'requested';
    case Approved = 'approved';
    case CheckedOut = 'checked_out';
    case ReturnPending = 'return_pending';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Brouillon',
            self::Requested => 'Demandée',
            self::Approved => 'Approuvée',
            self::CheckedOut => 'Sorti',
            self::ReturnPending => 'Retour en attente',
            self::Completed => 'Terminée',
            self::Rejected => 'Refusée',
            self::Cancelled => 'Annulée',
        };
    }

    public function isBlocking(): bool
    {
        return in_array($this, [self::Requested, self::Approved, self::CheckedOut, self::ReturnPending], true);
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Completed, self::Rejected, self::Cancelled], true);
    }
}
