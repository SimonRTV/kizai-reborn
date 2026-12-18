<?php

namespace App\Actions\Reservations;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Push back the end of an approved or checked-out reservation (a shoot that overruns).
 *
 * Only the extra period (old end, new end) is checked, from now on when the return is already late, for the lines
 * that still block their equipment. Approved,
 * checked-out and pending-return bookings of the same equipment block the extension: a manager may override
 * them with a reason, recorded as `reservation.conflict_overridden` immediately before `reservation.extended`
 * so the handover of either reservation honours it (ReservationConflictService::overriddenReservationIds).
 * Pending requests never block: they are checked when a manager approves them.
 */
class ExtendReservation
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ReservationConflictService $conflicts,
        private ImportantEventNotifier $notifier,
    ) {}

    public function handle(Reservation $reservation, User $actor, CarbonInterface $newEndsAt, string $reason, ?string $overrideReason = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $newEndsAt, $reason, $overrideReason): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if (! in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                throw ValidationException::withMessages([
                    'reservation' => 'Seules les réservations approuvées ou sorties peuvent être prolongées.',
                ]);
            }

            $reservation->load(['station', 'items']);
            $station = $reservation->station;
            $previousEndsAt = CarbonImmutable::instance($reservation->ends_at);
            $newEndsAt = CarbonImmutable::instance($newEndsAt)->utc();

            if ($newEndsAt <= $previousEndsAt) {
                throw ValidationException::withMessages([
                    'ends_at' => 'La nouvelle fin doit être postérieure à la fin actuelle ('.$this->localTime($previousEndsAt, $station->timezone).').',
                ]);
            }

            if ($newEndsAt <= now()) {
                throw ValidationException::withMessages(['ends_at' => 'La nouvelle fin doit être dans le futur.']);
            }

            $lines = $reservation->items->filter(fn (ReservationItem $line): bool => in_array($line->status, [
                ReservationItemStatus::Reserved,
                ReservationItemStatus::Issued,
                ReservationItemStatus::ReturnReported,
            ], true));

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'reservation' => 'Aucun matériel de cette réservation n’est encore réservé ou sorti : il n’y a rien à prolonger.',
                ]);
            }

            /** @var array<int, string> $equipmentIds */
            $equipmentIds = $lines->pluck('equipment_item_id')->unique()->values()->all();
            EquipmentItem::query()->whereIn('id', $equipmentIds)->lockForUpdate()->get(['id']);

            // An overdue reservation is only checked from now on: bookings that lay entirely in the past are stale.
            $conflicts = $this->conflicts
                ->find($station, $equipmentIds, $previousEndsAt->max(now()), $newEndsAt, $reservation->id)
                ->reject(fn (Reservation $conflict): bool => $conflict->status === ReservationStatus::Requested)
                ->values();

            if ($conflicts->isNotEmpty() && ! $actor->canInStation($station, StationCapability::ManageReservations)) {
                /** @var Reservation $first */
                $first = $conflicts->first();

                throw ValidationException::withMessages([
                    'ends_at' => 'Ce matériel est déjà réservé du '.$this->localTime($first->starts_at, $station->timezone)
                        .' au '.$this->localTime($first->ends_at, $station->timezone)
                        .' : choisissez une fin plus proche ou demandez à un responsable de prolonger la réservation.',
                ]);
            }

            if ($conflicts->isNotEmpty() && blank($overrideReason)) {
                throw ValidationException::withMessages([
                    'conflict_override_reason' => 'Un motif du responsable est obligatoire pour prolonger cette réservation en conflit.',
                ]);
            }

            $reservation->update(['ends_at' => $newEndsAt]);

            $items = array_map(fn (string $id): array => ['equipment_item_id' => $id], $equipmentIds);
            $conflictingIds = $conflicts->pluck('id')->all();

            if ($conflicts->isNotEmpty()) {
                $this->ledger->handle(
                    $station,
                    $actor,
                    LedgerEventType::ConflictOverridden,
                    "Dérogation au conflit pour la prolongation de la réservation {$reservation->title}",
                    $items,
                    ['reservation_id' => $reservation->id, 'payload' => [
                        'reason' => $overrideReason,
                        'conflicting_reservation_ids' => $conflictingIds,
                        'extension' => true,
                    ]],
                );
            }

            $this->ledger->handle(
                $station,
                $actor,
                LedgerEventType::ReservationExtended,
                "Réservation prolongée : {$reservation->title}",
                $items,
                ['reservation_id' => $reservation->id, 'payload' => array_filter([
                    'before' => ['ends_at' => $previousEndsAt],
                    'after' => ['ends_at' => $newEndsAt],
                    'reason' => $reason,
                    'conflict_override_reason' => $conflicts->isNotEmpty() ? $overrideReason : null,
                    'conflicting_reservation_ids' => $conflictingIds === [] ? null : $conflictingIds,
                ], fn (mixed $value): bool => $value !== null)],
            );

            $this->notifier->reservationExtended($reservation, $actor, $previousEndsAt);

            foreach ($conflicts as $conflict) {
                $this->notifier->reservationConflictOverridden($conflict, $actor);
            }

            return $reservation->fresh(['items.equipmentItem', 'responsibleUser']) ?? $reservation;
        });
    }

    private function localTime(CarbonInterface $instant, string $timezone): string
    {
        return CarbonImmutable::instance($instant)->setTimezone($timezone)->format('d.m.Y H:i');
    }
}
