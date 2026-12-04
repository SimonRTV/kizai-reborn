<?php

namespace App\Enums;

enum HandoffMode: string
{
    case Manager = 'manager';
    case SelfService = 'self_service';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manager => 'Responsable',
            self::SelfService => 'Libre-service',
        };
    }
}
