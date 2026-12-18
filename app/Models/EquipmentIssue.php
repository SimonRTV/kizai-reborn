<?php

namespace App\Models;

use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use Carbon\CarbonInterface;
use Database\Factories\EquipmentIssueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $station_id
 * @property string $equipment_item_id
 * @property string|null $reservation_id
 * @property int|null $condition_report_id
 * @property int|null $opened_by_id
 * @property int|null $resolved_by_id
 * @property int|null $maintenance_plan_id
 * @property EquipmentIssueType $type
 * @property EquipmentIssueStatus $status
 * @property string $description
 * @property string|null $resolution_notes
 * @property CarbonInterface $opened_at
 * @property CarbonInterface|null $resolved_at
 * @property CarbonInterface|null $scheduled_for
 * @property CarbonInterface|null $expected_back_on
 * @property CarbonInterface|null $maintenance_started_at
 * @property string|null $vendor
 * @property int|null $cost_cents
 * @property bool $is_replaced
 * @property string|null $replacement_equipment_item_id
 * @property-read Station $station
 * @property-read EquipmentItem $equipmentItem
 * @property-read Reservation|null $reservation
 * @property-read ConditionReport|null $conditionReport
 * @property-read User|null $openedBy
 * @property-read User|null $resolvedBy
 * @property-read MaintenancePlan|null $maintenancePlan
 * @property-read EquipmentItem|null $replacementEquipmentItem
 * @property-read Collection<int, User> $assignees
 */
#[Fillable(['station_id', 'equipment_item_id', 'reservation_id', 'condition_report_id', 'opened_by_id', 'resolved_by_id', 'maintenance_plan_id', 'type', 'status', 'description', 'resolution_notes', 'opened_at', 'resolved_at', 'scheduled_for', 'expected_back_on', 'vendor', 'cost_cents', 'maintenance_started_at', 'is_replaced', 'replacement_equipment_item_id'])]
class EquipmentIssue extends Model
{
    /** @use HasFactory<EquipmentIssueFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'open'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => EquipmentIssueType::class,
            'status' => EquipmentIssueStatus::class,
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
            'scheduled_for' => 'date:Y-m-d',
            'expected_back_on' => 'date:Y-m-d',
            'maintenance_started_at' => 'datetime',
            'cost_cents' => 'integer',
            'is_replaced' => 'boolean',
        ];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /**
     * Members responsible for the repair or its follow-up, by name (the order of the assignable members).
     *
     * @return BelongsToMany<User, $this>
     */
    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'equipment_issue_assignees')
            ->withPivot('assigned_by_id')
            ->withTimestamps()
            ->orderBy('users.name')
            ->orderBy('users.id');
    }

    /**
     * The catalogue item that replaced a lost one, when it was recorded at resolution.
     *
     * @return BelongsTo<EquipmentItem, $this>
     */
    public function replacementEquipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class, 'replacement_equipment_item_id');
    }

    /** @return BelongsTo<EquipmentItem, $this> */
    public function equipmentItem(): BelongsTo
    {
        return $this->belongsTo(EquipmentItem::class);
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<ConditionReport, $this> */
    public function conditionReport(): BelongsTo
    {
        return $this->belongsTo(ConditionReport::class);
    }

    /** @return BelongsTo<User, $this> */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id');
    }

    /**
     * The preventive plan this work order was generated from, if any.
     *
     * @return BelongsTo<MaintenancePlan, $this>
     */
    public function maintenancePlan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class);
    }

    /**
     * Open issues that keep their equipment out of service: every incident, and the preventive work orders
     * whose maintenance was started (a preventive order merely opened ahead of its due date does not).
     *
     * @param  Builder<EquipmentIssue>  $query
     */
    #[Scope]
    protected function holdingEquipmentOutOfService(Builder $query): void
    {
        $query->where('status', EquipmentIssueStatus::Open)
            ->where(fn (Builder $query) => $query
                ->where('type', '!=', EquipmentIssueType::Preventive)
                ->orWhereNotNull('maintenance_started_at'));
    }
}
