<?php

namespace App\Models;

use App\Enums\MembershipRole;
use Carbon\CarbonInterface;
use Database\Factories\StationInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $station_id
 * @property string $email
 * @property MembershipRole $role
 * @property bool $can_auto_approve
 * @property bool $can_self_service
 * @property int|null $invited_by_id
 * @property int|null $accepted_by_id
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $accepted_at
 * @property CarbonInterface|null $revoked_at
 * @property-read Station $station
 * @property-read User|null $invitedBy
 * @property-read User|null $acceptedBy
 */
#[Fillable(['station_id', 'email', 'role', 'can_auto_approve', 'can_self_service', 'invited_by_id', 'accepted_by_id', 'expires_at', 'accepted_at', 'revoked_at'])]
class StationInvitation extends Model
{
    /** @use HasFactory<StationInvitationFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'role' => MembershipRole::class,
            'can_auto_approve' => 'boolean',
            'can_self_service' => 'boolean',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Station, $this> */
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    /** @return BelongsTo<User, $this> */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_id');
    }

    /**
     * Whether the invitation can still be accepted: not used, not revoked, not expired, and its station is not archived.
     */
    public function isPending(): bool
    {
        return $this->accepted_at === null
            && $this->revoked_at === null
            && $this->expires_at->isFuture()
            && $this->station->archived_at === null;
    }
}
