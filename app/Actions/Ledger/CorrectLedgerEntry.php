<?php

namespace App\Actions\Ledger;

use App\Enums\LedgerEventType;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Append a `ledger.correction` entry pointing at an existing entry; the original is never modified.
 */
class CorrectLedgerEntry
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(LedgerEntry $entry, User $actor, string $reason): LedgerEntry
    {
        if ($entry->event_type === LedgerEventType::Correction) {
            throw ValidationException::withMessages([
                'reason' => 'Une correction du registre ne peut pas être corrigée à son tour.',
            ]);
        }

        return DB::transaction(function () use ($entry, $actor, $reason): LedgerEntry {
            $entry->loadMissing(['station', 'items']);

            return $this->ledger->handle(
                $entry->station,
                $actor,
                LedgerEventType::Correction,
                "Correction de l’écriture de registre nº {$entry->sequence}",
                $entry->items
                    ->map(fn (LedgerEntryItem $item): array => ['equipment_item_id' => $item->equipment_item_id])
                    ->values()
                    ->all(),
                ['corrects_entry_id' => $entry->id, 'payload' => ['reason' => $reason]],
            );
        });
    }
}
