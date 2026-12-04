<?php

namespace App\Models;

use App\Enums\InventoryAuditResult;
use Carbon\CarbonInterface;
use Database\Factories\InventoryAuditItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $inventory_audit_id
 * @property string|null $equipment_item_id
 * @property int|null $expected_location_id
 * @property int|null $observed_location_id
 * @property int|null $scanned_by_id
 * @property bool $expected
 * @property InventoryAuditResult $result
 * @property string|null $raw_code
 * @property CarbonInterface|null $scanned_at
 * @property-read InventoryAudit $inventoryAudit
 * @property-read EquipmentItem|null $equipmentItem
 * @property-read Location|null $expectedLocation
 * @property-read Location|null $observedLocation
 * @property-read User|null $scannedBy
 */
#[Fillable(['inventory_audit_id', 'equipment_item_id', 'expected_location_id', 'observed_location_id', 'scanned_by_id', 'expected', 'result', 'raw_code', 'scanned_at'])]
class InventoryAuditItem extends Model
{
    /** @use HasFactory<InventoryAuditItemFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['expected' => true, 'result' => 'pending'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expected' => 'boolean',
            'result' => InventoryAuditResult::class,
            'scanned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<InventoryAudit, $this> */
    public function inventoryAudit(): BelongsTo
    {
        return $this->belongsTo(InventoryAudit::class);
    }

    /** @return BelongsTo<EquipmentItem, $this> */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function expectedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'expected_location_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function observedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'observed_location_id');
    }

    /** @return BelongsTo<User, $this> */
    public function scannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by_id');
    }
}
