<?php

namespace App\Enums;

enum MembershipRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Member = 'member';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Propriétaire',
            self::Manager => 'Responsable',
            self::Member => 'Membre',
        };
    }

    public function canManageOperations(): bool
    {
        return $this === self::Owner || $this === self::Manager;
    }
}
