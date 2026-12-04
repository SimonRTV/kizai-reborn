<?php

namespace App\Actions\Ledger;

use App\Enums\LedgerEventType;
use App\Models\LedgerEntry;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Append an immutable, gapless, per-station ledger entry with optional equipment state snapshots.
 */
class RecordLedgerEntry
{
    /**
     * @param  array<int, array{equipment_item_id: string, before?: array<string, mixed>|null, after?: array<string, mixed>|null}>  $items
     * @param  array{reservation_id?: string|null, kit_id?: string|null, condition_report_id?: int|null, corrects_entry_id?: int|null, payload?: array<string, mixed>, occurred_at?: CarbonInterface|string|null}  $context
     */
    public function handle(
        Station $station,
        ?User $actor,
        LedgerEventType $type,
        string $summary,
        array $items = [],
        array $context = [],
    ): LedgerEntry {
        return DB::transaction(function () use ($station, $actor, $type, $summary, $items, $context): LedgerEntry {
            $lockedStation = Station::query()->lockForUpdate()->findOrFail($station->id);
            $sequence = $lockedStation->ledger_sequence + 1;
            $lockedStation->update(['ledger_sequence' => $sequence]);
            $station->setAttribute('ledger_sequence', $sequence);
            $station->syncOriginalAttribute('ledger_sequence');

            $entry = LedgerEntry::query()->create([
                'station_id' => $lockedStation->id,
                'sequence' => $sequence,
                'event_type' => $type,
                'actor_user_id' => $actor?->id,
                'actor_name' => $actor === null ? 'Système' : $actor->name,
                'actor_email' => $actor?->email,
                'reservation_id' => $context['reservation_id'] ?? null,
                'kit_id' => $context['kit_id'] ?? null,
                'condition_report_id' => $context['condition_report_id'] ?? null,
                'corrects_entry_id' => $context['corrects_entry_id'] ?? null,
                'summary' => $summary,
                'payload' => $context['payload'] ?? [],
                'occurred_at' => $context['occurred_at'] ?? now(),
            ]);

            foreach ($items as $item) {
                $entry->items()->create([
                    'equipment_item_id' => $item['equipment_item_id'],
                    'before_state' => $item['before'] ?? null,
                    'after_state' => $item['after'] ?? null,
                ]);
            }

            return $entry;
        });
    }
}
