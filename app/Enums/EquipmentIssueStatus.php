<?php

namespace App\Enums;

enum EquipmentIssueStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Ouvert',
            self::Resolved => 'Résolu',
        };
    }
}
