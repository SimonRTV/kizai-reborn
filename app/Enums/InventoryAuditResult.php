<?php

namespace App\Enums;

enum InventoryAuditResult: string
{
    case Pending = 'pending';
    case Present = 'present';
    case Moved = 'moved';
    case Missing = 'missing';
    case Unknown = 'unknown';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'À vérifier',
            self::Present => 'Présent',
            self::Moved => 'Hors emplacement',
            self::Missing => 'Manquant',
            self::Unknown => 'Inconnu',
        };
    }
}
