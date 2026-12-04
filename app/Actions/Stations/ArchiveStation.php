<?php

namespace App\Actions\Stations;

use App\Actions\Activity\RecordActivity;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\ReservationStatus;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Platform oversight: archive a station (hidden from its members, history kept) once none of its equipment is out
 * and no reservation still expects its equipment. Pending invitations are revoked: nobody can join an archived station.
 */
class ArchiveStation
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Refused while equipment of the station is checked out or returned but not inspected yet, and while reservations
     * are still requested or approved for the future (nobody could cancel them once the station is hidden).
     */
    public function handle(Station $station, User $actor): void
    {
        DB::transaction(function () use ($station, $actor): void {
            $lockedStation = Station::query()->lockForUpdate()->findOrFail($station->id);
            Gate::forUser($actor)->authorize('administer', Station::class);

            if ($lockedStation->archived_at !== null) {
                return;
            }

            $itemsInCustody = self::itemsInCustody($lockedStation);

            if ($itemsInCustody > 0) {
                throw ValidationException::withMessages([
                    'station' => $itemsInCustody === 1
                        ? "La station « {$lockedStation->name} » ne peut pas être archivée : un matériel est encore sorti ou en attente d’inspection."
                        : "La station « {$lockedStation->name} » ne peut pas être archivée : {$itemsInCustody} matériels sont encore sortis ou en attente d’inspection.",
                ]);
            }

            $openReservations = self::openReservations($lockedStation);

            if ($openReservations > 0) {
                throw ValidationException::withMessages([
                    'station' => $openReservations === 1
                        ? "La station « {$lockedStation->name} » ne peut pas être archivée : une réservation est encore demandée ou approuvée. Annulez-la ou refusez-la d’abord."
                        : "La station « {$lockedStation->name} » ne peut pas être archivée : {$openReservations} réservations sont encore demandées ou approuvées. Annulez-les ou refusez-les d’abord.",
                ]);
            }

            $lockedStation->update(['archived_at' => now()]);
            self::revokePendingInvitations($lockedStation);
            $this->recordActivity->handle('stations', (string) $lockedStation->id, 'archived', [
                'archived' => ['before' => false, 'after' => true],
            ], $actor);
        });

        $station->refresh();
    }

    /**
     * Number of equipment items of the station whose custody is not settled (checked out or pending inspection).
     */
    public static function itemsInCustody(Station $station): int
    {
        return $station->equipmentItems()
            ->where('custody_status', '!=', EquipmentCustodyStatus::Available->value)
            ->count();
    }

    /**
     * Number of reservations of the station that still hold equipment: requested or approved and not over yet,
     * or out (checked out, return pending) whatever their end date.
     */
    public static function openReservations(Station $station): int
    {
        return $station->reservations()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->whereIn('status', [ReservationStatus::Requested->value, ReservationStatus::Approved->value])
                    ->where('ends_at', '>', now()))
                ->orWhereIn('status', [ReservationStatus::CheckedOut->value, ReservationStatus::ReturnPending->value]))
            ->count();
    }

    /**
     * Revoke the station's invitations that could still be accepted (the rows are kept for history).
     */
    public static function revokePendingInvitations(Station $station): void
    {
        $station->invitations()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->update(['revoked_at' => now()]);
    }
}
