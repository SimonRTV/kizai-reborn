<?php

namespace App\Actions\Stations;

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;

/**
 * Reservations a user is still responsible for: they block removing the member or deleting the account.
 */
class OpenReservationResponsibilities
{
    /**
     * Every status from draft to pending return; closed reservations are history.
     *
     * @var list<ReservationStatus>
     */
    public const STATUSES = [
        ReservationStatus::Draft,
        ReservationStatus::Requested,
        ReservationStatus::Approved,
        ReservationStatus::CheckedOut,
        ReservationStatus::ReturnPending,
    ];

    /**
     * Whether the user is responsible for an open reservation, in the given station or in any non-archived station.
     *
     * Reservations left in an archived station are out of everyone's reach, so they never block deleting an account.
     */
    public function exists(User $user, ?Station $station = null): bool
    {
        return Reservation::query()
            ->where('responsible_user_id', $user->getKey())
            ->when(
                $station !== null,
                fn ($query) => $query->where('station_id', $station?->id),
                fn ($query) => $query->whereIn('station_id', Station::query()->whereNull('archived_at')->select('id')),
            )
            ->whereIn('status', array_map(fn (ReservationStatus $status): string => $status->value, self::STATUSES))
            ->exists();
    }
}
