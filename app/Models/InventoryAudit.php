<?php

namespace App\Models;

use App\Enums\InventoryAuditStatus;
use Carbon\CarbonInterface;
use Database\Factories\InventoryAuditFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property int $station_id
 * @property int $location_id
 * @property int|null $created_by_id
 * @property int|null $completed_by_id Who closed the inventory (completed or cancelled it).
 * @property string $name
 * @property InventoryAuditStatus $status
 * @property CarbonInterface $started_at
 * @property CarbonInterface|null $completed_at When the inventory was closed (completed or cancelled).
 * @property-read Station $station
 * @property-read Location $location
 * @property-read User|null $createdBy
 * @property-read User|null $completedBy
 * @property-read Collection<int, InventoryAuditItem> $items
 */
#[Fillable(['station_id', 'location_id', 'created_by_id', 'completed_by_id', 'name', 'status', 'started_at', 'completed_at'])]
class InventoryAudit extends Model
{
    /** @use HasFactory<InventoryAuditFactory> */
    use HasFactory, HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'in_progress'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => InventoryAuditStatus::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_id');
    }

    /** @return HasMany<InventoryAuditItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryAuditItem::class);
    }

    /**
     * The message refusing further changes once the inventory is closed.
     */
    public function closedMessage(): string
    {
        return $this->status === InventoryAuditStatus::Cancelled
            ? 'Cet inventaire a été annulé.'
            : 'Cet inventaire est déjà terminé.';
    }
}
