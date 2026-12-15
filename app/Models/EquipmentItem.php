<?php

namespace App\Models;

use App\Concerns\HasMediaAttachments;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use Carbon\CarbonInterface;
use Database\Factories\EquipmentItemFactory;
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
 * @property int|null $equipment_category_id
 * @property int|null $current_location_id
 * @property string $asset_tag
 * @property string $name
 * @property string|null $manufacturer
 * @property string|null $model
 * @property string|null $serial_number
 * @property CarbonInterface|null $acquired_on
 * @property int|null $purchase_price_cents
 * @property int|null $replacement_value_cents
 * @property CarbonInterface|null $warranty_until
 * @property string|null $supplier
 * @property bool $is_external_rental
 * @property CarbonInterface|null $rental_due_back_on
 * @property string|null $invoice_reference
 * @property string|null $description
 * @property-read string|null $image_url
 * @property-read string|null $thumbnail_url
 * @property EquipmentCondition $condition
 * @property EquipmentLifecycleStatus $lifecycle_status
 * @property EquipmentCustodyStatus $custody_status
 * @property CarbonInterface|null $retired_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Station $station
 * @property-read EquipmentCategory|null $category
 * @property-read Location|null $currentLocation
 * @property-read Collection<int, Kit> $kits
 * @property-read Collection<int, ReservationItem> $reservationItems
 * @property-read Collection<int, EquipmentIssue> $issues
 * @property-read Collection<int, LedgerEntryItem> $ledgerItems
 * @property-read Collection<int, InventoryAuditItem> $inventoryAuditItems
 * @property-read Vehicle|null $vehicle
 * @property-read Collection<int, MaintenancePlan> $maintenancePlans
 * @property-read Collection<int, Media> $attachments
 */
#[Hidden(['attachments', 'purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference'])]
#[Appends(['image_url', 'thumbnail_url'])]
#[Fillable(['station_id', 'equipment_category_id', 'current_location_id', 'asset_tag', 'name', 'manufacturer', 'model', 'serial_number', 'acquired_on', 'purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference', 'description', 'condition', 'lifecycle_status', 'custody_status', 'retired_at', 'is_external_rental', 'rental_due_back_on'])]
class EquipmentItem extends Model
{
    /** @use HasFactory<EquipmentItemFactory> */
    use HasFactory, HasUlids;

    use HasMediaAttachments;

    /**
     * Purchase value, warranty and supplier details. They are hidden from every serialisation and
     * only made visible (makeVisible) for the managers of the station.
     *
     * @var list<string>
     */
    public const MANAGER_ONLY_FIELDS = ['purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'condition' => 'good',
        'lifecycle_status' => 'active',
        'custody_status' => 'available',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'condition' => EquipmentCondition::class,
            'lifecycle_status' => EquipmentLifecycleStatus::class,
            'custody_status' => EquipmentCustodyStatus::class,
            'acquired_on' => 'date:Y-m-d',
            'is_external_rental' => 'boolean',
            'rental_due_back_on' => 'date:Y-m-d',
            'purchase_price_cents' => 'integer',
            'replacement_value_cents' => 'integer',
            'warranty_until' => 'date:Y-m-d',
            'retired_at' => 'datetime',
        ];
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

    /** @return BelongsTo<EquipmentCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(EquipmentCategory::class, 'equipment_category_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function currentLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'current_location_id');
    }

    /** @return BelongsToMany<Kit, $this> */
    public function kits(): BelongsToMany
    {
        return $this->belongsToMany(Kit::class, 'kit_items')->withTimestamps();
    }

    /** @return HasMany<ReservationItem, $this> */
    public function reservationItems(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    /** @return HasMany<EquipmentIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(EquipmentIssue::class);
    }

    /** @return HasMany<LedgerEntryItem, $this> */
    public function ledgerItems(): HasMany
    {
        return $this->hasMany(LedgerEntryItem::class);
    }

    /** @return HasMany<InventoryAuditItem, $this> */
    public function inventoryAuditItems(): HasMany
    {
        return $this->hasMany(InventoryAuditItem::class);
    }

    /**
     * The vehicle this item is the chassis of, if any.
     *
     * @return HasOne<Vehicle, $this>
     */
    public function vehicle(): HasOne
    {
        return $this->hasOne(Vehicle::class);
    }

    /**
     * Preventive maintenance plans that target this item directly (not through its category).
     *
     * @return HasMany<MaintenancePlan, $this>
     */
    public function maintenancePlans(): HasMany
    {
        return $this->hasMany(MaintenancePlan::class);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function catalogImageUrl(array $query = []): ?string
    {
        $media = $this->attachments->first();

        if (! $media instanceof Media || ! Route::has('equipment.image')) {
            return null;
        }

        return route('equipment.image', [
            'equipment_item' => $this->id,
            'v' => ($media->updated_at ?? $media->created_at)?->timestamp,
            ...$query,
        ], absolute: false);
    }
}
