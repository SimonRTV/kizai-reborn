<?php

namespace App\Enums;

enum LocationType: string
{
    case Storage = 'storage';
    case Studio = 'studio';
    case Vehicle = 'vehicle';
    case Offsite = 'offsite';
    case Other = 'other';

    /**
     * French label shown in badges and lists.
     */
    public function label(): string
    {
        return match ($this) {
            self::Storage => 'Stockage',
            self::Studio => 'Studio',
            self::Vehicle => 'Véhicule',
            self::Offsite => 'Hors site',
            self::Other => 'Autre',
        };
    }
}
