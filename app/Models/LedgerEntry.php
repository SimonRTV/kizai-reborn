<?php

namespace App\Models;

use App\Enums\LedgerEventType;
use Carbon\CarbonInterface;
use Database\Factories\LedgerEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $id
 * @property int $station_id
 * @property int $sequence
 * @property LedgerEventType $event_type
 * @property int|null $actor_user_id
 * @property string $actor_name
 * @property string|null $actor_email
 * @property string|null $reservation_id
 * @property string|null $kit_id
 * @property int|null $condition_report_id
 * @property int|null $corrects_entry_id
 * @property string $summary
 * @property array<string, mixed> $payload
 * @property CarbonInterface $occurred_at
 * @property-read Station $station
 * @property-read User|null $actor
 * @property-read Reservation|null $reservation
 * @property-read Kit|null $kit
 * @property-read LedgerEntry|null $correctsEntry
 * @property-read Collection<int, LedgerEntryItem> $items
 */
#[Fillable(['station_id', 'sequence', 'event_type', 'actor_user_id', 'actor_name', 'actor_email', 'reservation_id', 'kit_id', 'condition_report_id', 'corrects_entry_id', 'summary', 'payload', 'occurred_at'])]
class LedgerEntry extends Model
{
    /** @use HasFactory<LedgerEntryFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['event_type' => LedgerEventType::class, 'payload' => 'array', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Ledger entries are immutable.'));
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<Kit, $this> */
    public function kit(): BelongsTo
    {
        return $this->belongsTo(Kit::class);
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function correctsEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_entry_id');
    }

    /** @return HasMany<LedgerEntryItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(LedgerEntryItem::class);
    }
}
