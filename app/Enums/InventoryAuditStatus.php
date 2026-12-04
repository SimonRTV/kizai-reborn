<?php

namespace App\Enums;

enum InventoryAuditStatus: string
{
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /**
     * French label shown in badges and lists.
     *
     * Same wording as the shared StatusBadge map, whose `completed` and `cancelled` keys also serve reservations.
     */
    public function label(): string
    {
        return match ($this) {
            self::InProgress => 'En cours',
            self::Completed => 'Terminée',
            self::Cancelled => 'Annulée',
        };
    }
}
