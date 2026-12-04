<?php

namespace App\Models;

use App\Concerns\HasMediaAttachments;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentLifecycleStatus;
use Carbon\CarbonInterface;
use Database\Factories\ConditionReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $station_id
 * @property string $reservation_id
 * @property int $reservation_item_id
 * @property string $equipment_item_id
 * @property int|null $actor_user_id
 * @property int|null $location_id
 * @property ConditionReportPhase $phase
 * @property EquipmentCondition $condition
 * @property EquipmentLifecycleStatus|null $disposition
 * @property string $notes
 * @property int|null $odometer_km
 * @property CarbonInterface $reported_at
 * @property-read Reservation $reservation
 * @property-read ReservationItem $reservationItem
 * @property-read EquipmentItem $equipmentItem
 * @property-read User|null $actor
 * @property-read Location|null $location
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Station $station
 * @property-read Collection<int, Media> $attachments
 */
#[Hidden(['attachments'])]
#[Fillable(['station_id', 'reservation_id', 'reservation_item_id', 'equipment_item_id', 'actor_user_id', 'location_id', 'phase', 'condition', 'disposition', 'notes', 'odometer_km', 'reported_at'])]
class ConditionReport extends Model
{
    /** @use HasFactory<ConditionReportFactory> */
    use HasFactory;

    use HasMediaAttachments;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'phase' => ConditionReportPhase::class,
            'condition' => EquipmentCondition::class,
            'disposition' => EquipmentLifecycleStatus::class,
            'odometer_km' => 'integer',
            'reported_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<ReservationItem, $this> */
    public function reservationItem(): BelongsTo
    {
        return $this->belongsTo(ReservationItem::class);
    }

    /** @return BelongsTo<EquipmentItem, $this> */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
