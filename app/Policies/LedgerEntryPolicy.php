<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\LedgerEntry;
use App\Models\User;

class LedgerEntryPolicy
{
    public const VIEW = 'ledger.view';

    public const EXPORT = 'ledger.export';

    public const CORRECT = 'ledger.correct';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::EXPORT, self::CORRECT];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter le registre immuable de la station.',
        self::EXPORT => 'Exporter le registre en CSV.',
        self::CORRECT => 'Ajouter des corrections au registre.',
    ];

    /** @var list<string> */
    public const SENSITIVE_PERMISSIONS = [self::EXPORT, self::CORRECT];

    public function viewAny(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::VIEW) && $station !== null && $user->canInStation($station, StationCapability::ViewLedger);
    }

    public function view(User $user, LedgerEntry $entry): bool
    {
        return $user->can(self::VIEW) && $this->managesEntryStation($user, $entry);
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user) && $user->can(self::EXPORT);
    }

    public function correct(User $user, LedgerEntry $entry): bool
    {
        return $user->can(self::CORRECT) && $this->managesEntryStation($user, $entry);
    }

    private function managesEntryStation(User $user, LedgerEntry $entry): bool
    {
        return $user->current_station_id === $entry->station_id
            && $user->canInStation($entry->station, StationCapability::ViewLedger);
    }
}
