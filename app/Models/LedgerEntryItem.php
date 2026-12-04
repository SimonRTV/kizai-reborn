<?php

namespace App\Models;

use Database\Factories\LedgerEntryItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $ledger_entry_id
 * @property string $equipment_item_id
 * @property array<string, mixed>|null $before_state
 * @property array<string, mixed>|null $after_state
 * @property-read LedgerEntry $ledgerEntry
 * @property-read EquipmentItem $equipmentItem
 */
#[Fillable(['ledger_entry_id', 'equipment_item_id', 'before_state', 'after_state'])]
class LedgerEntryItem extends Model
{
    /** @use HasFactory<LedgerEntryItemFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['before_state' => 'array', 'after_state' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entry items are immutable.'));
        static::deleting(fn () => throw new LogicException('Ledger entry items are immutable.'));
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class);
    }

    /** @return BelongsTo<EquipmentItem, $this> */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }
}
