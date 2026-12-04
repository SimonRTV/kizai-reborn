<?php

namespace App\Models;

use App\Concerns\HasMediaAttachments;
use Carbon\CarbonInterface;
use Database\Factories\KitFactory;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Route;

/**
 * @property string $id
 * @property int $station_id
 * @property int|null $home_location_id
 * @property string $asset_tag
 * @property string $name
 * @property string|null $description
 * @property bool $is_indivisible
 * @property-read string|null $image_url
 * @property-read string|null $thumbnail_url
 * @property CarbonInterface|null $archived_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Station $station
 * @property-read Location|null $homeLocation
 * @property-read Collection<int, EquipmentItem> $equipmentItems
 * @property-read Collection<int, ReservationItem> $reservationItems
 * @property-read Vehicle|null $vehicle
 * @property-read Collection<int, Media> $attachments
 */
#[Hidden(['attachments'])]
#[Appends(['image_url', 'thumbnail_url'])]
#[Fillable(['station_id', 'home_location_id', 'asset_tag', 'name', 'description', 'is_indivisible', 'archived_at'])]
class Kit extends Model
{
    /** @use HasFactory<KitFactory> */
    use HasFactory, HasUlids;

    use HasMediaAttachments;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['is_indivisible' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_indivisible' => 'boolean', 'archived_at' => 'datetime'];
    }

    /**
     * Relative, cache-busted URL of the catalog image, or null without an image.
     *
     * @return Attribute<string|null, never>
     */
    protected function imageUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->catalogImageUrl());
    }

    /**
     * Relative URL of the catalog image thumbnail, or null without an image.
     *
     * @return Attribute<string|null, never>
     */
    protected function thumbnailUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->catalogImageUrl(['size' => 'thumb']));
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function homeLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'home_location_id');
    }

    /** @return BelongsToMany<EquipmentItem, $this> */
    public function equipmentItems(): BelongsToMany
    {
        return $this->belongsToMany(EquipmentItem::class, 'kit_items')->withTimestamps();
    }

    /** @return HasMany<ReservationItem, $this> */
    public function reservationItems(): HasMany
    {
        return $this->hasMany(ReservationItem::class, 'source_kit_id');
    }

    /**
     * The vehicle whose permanent fitted loadout this kit is, if any.
     *
     * @return HasOne<Vehicle, $this>
     */
    public function vehicle(): HasOne
    {
        return $this->hasOne(Vehicle::class);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function catalogImageUrl(array $query = []): ?string
    {
        $media = $this->attachments->first();

        if (! $media instanceof Media || ! Route::has('kits.image')) {
            return null;
        }

        return route('kits.image', [
            'kit' => $this->id,
            'v' => ($media->updated_at ?? $media->created_at)?->timestamp,
            ...$query,
        ], absolute: false);
    }
}
