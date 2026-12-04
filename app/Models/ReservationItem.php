<?php

namespace App\Models;

use App\Enums\ReservationItemStatus;
use Carbon\CarbonInterface;
use Database\Factories\ReservationItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $reservation_id
 * @property string $equipment_item_id
 * @property string|null $source_kit_id
 * @property string|null $source_kit_name
 * @property ReservationItemStatus $status
 * @property CarbonInterface|null $issued_at
 * @property CarbonInterface|null $returned_at
 * @property string|null $not_issued_reason
 * @property int|null $prepared_by_id
 * @property CarbonInterface|null $prepared_at
 * @property-read Reservation $reservation
 * @property-read EquipmentItem $equipmentItem
 * @property-read Kit|null $sourceKit
 * @property-read User|null $preparedBy
 * @property-read Collection<int, ConditionReport> $conditionReports
 */
#[Fillable(['reservation_id', 'equipment_item_id', 'source_kit_id', 'source_kit_name', 'status', 'issued_at', 'returned_at', 'not_issued_reason', 'prepared_by_id', 'prepared_at'])]
class ReservationItem extends Model
{
    /** @use HasFactory<ReservationItemFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'reserved'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ReservationItemStatus::class,
            'issued_at' => 'datetime',
            'returned_at' => 'datetime',
            'prepared_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<EquipmentItem, $this> */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }

    /** @return BelongsTo<Kit, $this> */
    public function sourceKit(): BelongsTo
    {
        return $this->belongsTo(Kit::class, 'source_kit_id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_id');
    }

    /** @return HasMany<ConditionReport, $this> */
    public function conditionReports(): HasMany
    {
        return $this->hasMany(ConditionReport::class);
    }
}
