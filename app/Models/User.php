<?php

namespace App\Models;

use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property array<string, bool>|null $notification_preferences
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $disabled_at
 * @property Carbon|null $invitation_sent_at
 * @property Carbon|null $last_login_at
 * @property string $appearance
 * @property string $admin_theme
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $current_station_id
 * @property-read Station|null $currentStation
 * @property-read Collection<int, Station> $stations
 * @property-read Collection<int, Reservation> $responsibleReservations
 * @property-read Collection<int, Production> $productions
 */
#[Fillable(['name', 'email', 'password', 'email_verified_at', 'appearance', 'admin_theme', 'current_station_id'])]
#[Hidden(['notification_preferences', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'appearance' => 'system',
        'admin_theme' => 'neutral',
    ];

    /** @return BelongsTo<Station, $this> */
    public function currentStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'current_station_id');
    }

    /** @return BelongsToMany<Station, $this> */
    public function stations(): BelongsToMany
    {
        return $this->belongsToMany(Station::class)
            ->withPivot(['role', 'can_auto_approve', 'can_self_service'])
            ->withTimestamps();
    }

    /** @return HasMany<Reservation, $this> */
    public function responsibleReservations(): HasMany
    {
        return $this->hasMany(Reservation::class, 'responsible_user_id');
    }

    /**
     * Productions the user crews on, each with an optional `role_label` on the pivot.
     *
     * @return BelongsToMany<Production, $this>
     */
    public function productions(): BelongsToMany
    {
        return $this->belongsToMany(Production::class)
            ->withPivot('role_label')
            ->withTimestamps();
    }

    /**
     * Membership pivots looked up while {@see self::rememberingStationMemberships()} runs, keyed by station id.
     *
     * Null outside that scope: memberships are then read from the database on every call, so a change made
     * earlier in the request (or between test requests on the same instance) is never hidden.
     *
     * @var array<int, Pivot|null>|null
     */
    private ?array $rememberedStationMemberships = null;

    /**
     * Run a read-only callback (shared props, navigation abilities) that checks many policies for the same
     * station, looking each membership up once instead of once per policy.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function rememberingStationMemberships(callable $callback): mixed
    {
        if ($this->rememberedStationMemberships !== null) {
            return $callback();
        }

        $this->rememberedStationMemberships = [];

        try {
            return $callback();
        } finally {
            $this->rememberedStationMemberships = null;
        }
    }

    /**
     * The station membership pivot (role, can_auto_approve, can_self_service), or null for non-members.
     */
    public function membershipFor(Station $station): ?Pivot
    {
        if ($this->rememberedStationMemberships !== null && array_key_exists($station->id, $this->rememberedStationMemberships)) {
            return $this->rememberedStationMemberships[$station->id];
        }

        /** @var Station|null $membership */
        $membership = $this->stations()->whereKey($station->id)->first();

        /** @var Pivot|null $pivot */
        $pivot = $membership?->getRelation('pivot');

        if ($this->rememberedStationMemberships !== null) {
            $this->rememberedStationMemberships[$station->id] = $pivot;
        }

        return $pivot;
    }

    public function belongsToStation(Station $station): bool
    {
        if ($this->rememberedStationMemberships !== null) {
            return $this->membershipFor($station) !== null;
        }

        return $this->stations()->whereKey($station->id)->exists();
    }

    /**
     * Return the active station, falling back to (and persisting) the first non-archived membership by name.
     */
    public function resolveCurrentStation(): ?Station
    {
        $currentStation = $this->currentStation;

        if ($currentStation !== null && $currentStation->archived_at === null && $this->belongsToStation($currentStation)) {
            return $currentStation;
        }

        $currentStation = $this->stations()->whereNull('stations.archived_at')->orderBy('name')->first();

        if ($currentStation === null) {
            return null;
        }

        $this->update(['current_station_id' => $currentStation->id]);
        $this->setRelation('currentStation', $currentStation);

        return $currentStation;
    }

    /**
     * Managers run the station: members, settings and what the other roles may do.
     */
    public function managesStation(Station $station): bool
    {
        return $this->membershipRoleFor($station)?->canManageStation() ?? false;
    }

    /**
     * Whether the user's role in the station holds the capability (see Station::allows).
     */
    public function canInStation(Station $station, StationCapability $capability): bool
    {
        $role = $this->membershipRoleFor($station);

        return $role !== null && $station->allows($role, $capability);
    }

    /**
     * Roles that manage reservations always approve their own requests; the others need the per-member flag.
     */
    public function canAutoApproveFor(Station $station): bool
    {
        return $this->canInStation($station, StationCapability::ManageReservations)
            || (bool) $this->membershipFor($station)?->getAttribute('can_auto_approve');
    }

    /**
     * Roles that run the equipment desk always collect and return equipment themselves; the others need the per-member flag.
     */
    public function canSelfServiceFor(Station $station): bool
    {
        return $this->canInStation($station, StationCapability::OperateDesk)
            || (bool) $this->membershipFor($station)?->getAttribute('can_self_service');
    }

    /**
     * Whether the account can receive notifications and act (not suspended).
     */
    public function isActive(): bool
    {
        return $this->disabled_at === null;
    }

    private function membershipRoleFor(Station $station): ?MembershipRole
    {
        $role = $this->membershipFor($station)?->getAttribute('role');

        return is_string($role) ? MembershipRole::tryFrom($role) : null;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'notification_preferences' => 'array',
            'disabled_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'invitation_sent_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Normalize email addresses before persistence.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: static fn (string $email): string => self::normalizeEmail($email),
        );
    }
}
