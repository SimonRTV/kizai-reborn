<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\MaintenancePlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A recurring preventive maintenance rule for one equipment item or one whole category.
 *
 * @property int $id
 * @property int $station_id
 * @property string|null $equipment_item_id
 * @property int|null $equipment_category_id
 * @property string $name
 * @property int|null $interval_months
 * @property int|null $interval_km
 * @property int $lead_days
 * @property CarbonInterface|null $next_due_on
 * @property int|null $next_due_km
 * @property CarbonInterface|null $last_done_on
 * @property bool $is_active
 * @property string|null $notes
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Station $station
 * @property-read EquipmentItem|null $equipmentItem
 * @property-read EquipmentCategory|null $category
 * @property-read Collection<int, EquipmentIssue> $issues
 * @property-read Collection<int, User> $assignees
 */
#[Fillable(['station_id', 'equipment_item_id', 'equipment_category_id', 'name', 'interval_months', 'interval_km', 'lead_days', 'next_due_on', 'next_due_km', 'last_done_on', 'is_active', 'notes'])]
class MaintenancePlan extends Model
{
    /** @use HasFactory<MaintenancePlanFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['lead_days' => 14, 'is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'interval_months' => 'integer',
            'interval_km' => 'integer',
            'lead_days' => 'integer',
            'next_due_on' => 'date:Y-m-d',
            'next_due_km' => 'integer',
            'last_done_on' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (MaintenancePlan $plan): void {
            if (($plan->equipment_item_id === null) === ($plan->equipment_category_id === null)) {
                throw new LogicException('A maintenance plan targets exactly one equipment item or one equipment category.');
            }
        });
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<EquipmentItem, $this> */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }

    /** @return BelongsTo<EquipmentCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(EquipmentCategory::class, 'equipment_category_id');
    }

    /** @return HasMany<EquipmentIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(EquipmentIssue::class);
    }

    /**
     * Members responsible for the plan, by name: the work orders it opens are assigned to them.
     *
     * @return BelongsToMany<User, $this>
     */
    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'maintenance_plan_assignees')
            ->withPivot('assigned_by_id')
            ->withTimestamps()
            ->orderBy('users.name')
            ->orderBy('users.id');
    }
}
