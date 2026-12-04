<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A production van: a bookable chassis, its cargo-space location and its permanent fitted loadout.
 *
 * @property string $id
 * @property int $station_id
 * @property string $equipment_item_id
 * @property string|null $kit_id
 * @property int|null $location_id
 * @property string $plate
 * @property string $plate_normalized
 * @property string|null $vin
 * @property int|null $seats
 * @property int|null $payload_kg
 * @property string|null $license_category
 * @property string|null $fuel_type
 * @property int $odometer_km
 * @property string|null $notes
 * @property CarbonInterface|null $archived_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Station $station
 * @property-read EquipmentItem $equipmentItem
 * @property-read Kit|null $kit
 * @property-read Location|null $location
 * @property-read Collection<int, Reservation> $reservations
 */
#[Fillable(['station_id', 'equipment_item_id', 'kit_id', 'location_id', 'plate', 'vin', 'seats', 'payload_kg', 'license_category', 'fuel_type', 'odometer_km', 'notes', 'archived_at'])]
#[Hidden(['plate_normalized'])]
class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory, HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['odometer_km' => 0];

    /**
     * Swiss plates move from an old van to its replacement and are typed in many forms, so they are
     * compared through their normalised form: "VD 123 456", "vd-123.456" and "VD123456" are one plate.
     */
    public static function normalizePlate(string $plate): string
    {
        return (string) preg_replace('/[\s.\-]+/u', '', mb_strtoupper(trim($plate)));
    }

    /**
     * Query the vans of a station still in the fleet (not archived) that carry the given plate.
     *
     * @return Builder<Vehicle>
     */
    public static function activeWithPlate(int $stationId, string $plate): Builder
    {
        return self::query()
            ->where('station_id', $stationId)
            ->whereNull('archived_at')
            ->where('plate_normalized', self::normalizePlate($plate));
    }

    /**
     * Setting the plate also fills its normalised form (a mutator rather than a model event, so seeders running
     * without model events keep it filled too).
     *
     * @return Attribute<string, string>
     */
    protected function plate(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): array => ['plate' => $value, 'plate_normalized' => self::normalizePlate($value)],
        );
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'seats' => 'integer',
            'payload_kg' => 'integer',
            'odometer_km' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /**
     * The chassis: the van itself as a bookable equipment item.
     *
     * @return BelongsTo<EquipmentItem, $this>
     */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }

    /**
     * The permanent fitted loadout: an indivisible kit holding the chassis and every fitted item.
     *
     * @return BelongsTo<Kit, $this>
     */
    public function kit(): BelongsTo
    {
        return $this->belongsTo(Kit::class);
    }

    /**
     * The location of type vehicle that stands for the cargo space.
     *
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return HasMany<Reservation, $this> */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }
}
