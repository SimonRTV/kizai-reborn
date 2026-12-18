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
     * Managers run the station: approvals, catalogue, finances, members and settings.
     */
    public function canManageStation(): bool
    {
        return $this === self::Manager;
    }

    /**
     * Managers and technicians run the equipment desk: handoffs, returns, maintenance and audits.
     */
    public function canOperateStation(): bool
    {
        return $this === self::Manager || $this === self::Technician;
    }

    /**
     * Role values that run the equipment desk, for membership pivot queries.
     *
     * @return list<string>
     */
    public static function operatingValues(): array
    {
        return [self::Manager->value, self::Technician->value];
    }
}
