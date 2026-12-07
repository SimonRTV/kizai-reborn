<?php

namespace App\Models;

use App\Enums\HandoffMode;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use Carbon\CarbonInterface;
use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property int $station_id
 * @property int|null $requested_by_id
 * @property int|null $responsible_user_id
 * @property int|null $approved_by_id
 * @property string|null $production_id
 * @property string|null $vehicle_id
 * @property string $title
 * @property string $purpose
 * @property string $destination
 * @property HandoffMode $handoff_mode
 * @property ReservationStatus $status
 * @property CarbonInterface $starts_at
 * @property CarbonInterface $ends_at
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $checked_out_at
 * @property CarbonInterface|null $completed_at
 * @property string|null $rejection_reason
 * @property string|null $cancellation_reason
 * @property string|null $conflict_override_reason
 * @property-read Station $station
 * @property-read User|null $requestedBy
 * @property-read User|null $responsibleUser
 * @property-read User|null $approvedBy
 * @property-read Production|null $production
 * @property-read Vehicle|null $vehicle
 * @property-read Collection<int, ReservationItem> $items
 * @property-read Collection<int, ConditionReport> $conditionReports
 * @property-read Collection<int, LedgerEntry> $ledgerEntries
 */
#[Fillable(['station_id', 'requested_by_id', 'responsible_user_id', 'approved_by_id', 'production_id', 'vehicle_id', 'title', 'purpose', 'destination', 'handoff_mode', 'status', 'starts_at', 'ends_at', 'approved_at', 'checked_out_at', 'completed_at', 'rejection_reason', 'cancellation_reason', 'conflict_override_reason'])]
class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory, HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'draft', 'handoff_mode' => 'manager'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'handoff_mode' => HandoffMode::class,
            'status' => ReservationStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'approved_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    /** @return BelongsTo<Production, $this> */
    public function production(): BelongsTo
    {
        return $this->belongsTo(Production::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return HasMany<ReservationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    /** @return HasMany<ConditionReport, $this> */
    public function conditionReports(): HasMany
    {
        return $this->hasMany(ConditionReport::class);
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function concerns(User $user): bool
    {
        return $this->requested_by_id === $user->id || $this->responsible_user_id === $user->id;
    }

    /**
     * @param  Builder<Reservation>  $query
     * @return Builder<Reservation>
     */
    public function scopeConcerning(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('requested_by_id', $user->id)
            ->orWhere('responsible_user_id', $user->id));
    }

    /**
     * @param  Builder<Reservation>  $query
     * @return Builder<Reservation>
     */
    public function scopeAwaitingHandover(Builder $query): Builder
    {
        return $query->whereIn('status', [ReservationStatus::Approved, ReservationStatus::CheckedOut])
            ->whereHas('items', fn (Builder $items) => $items->where('status', ReservationItemStatus::Reserved));
    }
}
