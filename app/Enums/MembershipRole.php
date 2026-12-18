<?php

namespace App\Enums;

enum MembershipRole: string
{
    case Manager = 'manager';
    case Technician = 'technician';
    case Member = 'member';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manager => 'Responsable',
            self::Technician => 'Technicien',
            self::Member => 'Membre',
        };
    }

    /**
     * Managers run the station (members, settings, what the other roles may do) and hold every StationCapability.
     */
    public function canManageStation(): bool
    {
        return $this === self::Manager;
    }
}
