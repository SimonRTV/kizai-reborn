<?php

namespace App\Models;

use App\Enums\LocationType;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $station_id
 * @property string $name
 * @property LocationType $type
 * @property string|null $address
 * @property string|null $notes
 * @property bool $is_active
 * @property-read Station $station
 * @property-read Collection<int, EquipmentItem> $equipmentItems
 * @property-read Vehicle|null $vehicle
 */
#[Fillable(['station_id', 'name', 'type', 'address', 'notes', 'is_active'])]
class Location extends Model
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['type' => LocationType::class, 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return HasMany<EquipmentItem, $this> */
    public function equipmentItems(): HasMany
    {
        return $this->hasMany(EquipmentItem::class, 'current_location_id');
    }

    /**
     * The vehicle whose cargo space this location stands for, if any.
     *
     * @return HasOne<Vehicle, $this>
     */
    public function vehicle(): HasOne
    {
        return $this->hasOne(Vehicle::class);
    }
}
