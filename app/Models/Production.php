<?php

namespace App\Models;

use App\Enums\ProductionStatus;
use Carbon\CarbonInterface;
use Database\Factories\ProductionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shoot or programme of a station that groups reservations and a crew.
 *
 * @property string $id
 * @property int $station_id
 * @property int|null $created_by_id
 * @property int|null $lead_user_id
 * @property string|null $code
 * @property string $name
 * @property string|null $client
 * @property ProductionStatus $status
 * @property CarbonInterface $starts_on
 * @property CarbonInterface $ends_on
 * @property string|null $location_name
 * @property string|null $location_address
 * @property string|null $notes
 * @property CarbonInterface|null $archived_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Station $station
 * @property-read User|null $createdBy
 * @property-read User|null $leadUser
 * @property-read Collection<int, User> $crew
 * @property-read Collection<int, Reservation> $reservations
 */
#[Fillable(['station_id', 'created_by_id', 'lead_user_id', 'code', 'name', 'client', 'status', 'starts_on', 'ends_on', 'location_name', 'location_address', 'notes', 'archived_at'])]
class Production extends Model
{
    /** @use HasFactory<ProductionFactory> */
    use HasFactory, HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'planned'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ProductionStatus::class,
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function leadUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_user_id');
    }

    /**
     * Crew members, each with an optional free-text `role_label` on the pivot.
     *
     * @return BelongsToMany<User, $this>
     */
    public function crew(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role_label')
            ->withTimestamps();
    }

    /** @return HasMany<Reservation, $this> */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Whether the user works on the production (its creator, its lead or a crew member) and so
     * follows all of its reservations, not only the ones they requested or are responsible for.
     */
    public function isFollowedBy(User $user): bool
    {
        return $this->created_by_id === $user->id
            || $this->lead_user_id === $user->id
            || $this->crew()->whereKey($user->id)->exists();
    }
}
