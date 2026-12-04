<?php

namespace App\Actions\Reservations;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\LedgerEventType;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approve a draft or requested reservation, optionally overriding conflicts with a reason.
 *
 * Approval only looks at what will be true for the booked period: retired or missing equipment, and
 * equipment in maintenance that is not expected back before the reservation starts, block it
 * (ReservationAvailabilityService::operationalBlockers). Transient custody (checked out, pending
 * inspection) never does; the handover enforces physical availability.
 *
 * When conflicts are overridden, the `reservation.conflict_overridden` ledger entry is written
 * immediately before `reservation.approved` in the same transaction; checkout relies on it. The
 * responsible person of each overridden booking is told that the equipment is now promised twice.
 */
class ApproveReservation
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ReservationConflictService $conflicts,
        private ReservationAvailabilityService $availability,
        private ImportantEventNotifier $notifier,
    ) {}

    /**
     * @param  (Closure(Reservation): void)|null  $beforeApprovalLedger
     * @param  array<int, string>|null  $overrideCoversOnly  when given, the reason only overrides conflicts with
     *                                                       these reservations (a reason carried over from an earlier approval must not justify new conflicts)
     */
    public function handle(
        Reservation $reservation,
        User $actor,
        ?string $overrideReason = null,
        bool $leaveRequestedOnConflict = false,
        ?Closure $beforeApprovalLedger = null,
        ?array $overrideCoversOnly = null,
    ): Reservation {
        return DB::transaction(function () use ($reservation, $actor, $overrideReason, $leaveRequestedOnConflict, $beforeApprovalLedger, $overrideCoversOnly): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if (! in_array($reservation->status, [ReservationStatus::Draft, ReservationStatus::Requested], true)) {
                throw ValidationException::withMessages(['reservation' => 'Seules les réservations en brouillon ou demandées peuvent être approuvées.']);
            }

            $reservation->load(['station', 'items.equipmentItem']);
            /** @var array<int, string> $equipmentIds */
            $equipmentIds = $reservation->items->pluck('equipment_item_id')->all();
            $lockedEquipment = EquipmentItem::query()->whereIn('id', $equipmentIds)->lockForUpdate()->get();
            $blockers = $this->availability->operationalBlockers($reservation->station, $lockedEquipment, $reservation->starts_at);
            $unavailable = $lockedEquipment->first(fn (EquipmentItem $item): bool => isset($blockers[$item->id]));

            if ($unavailable !== null) {
                throw ValidationException::withMessages([
                    'reservation' => "Le matériel {$unavailable->asset_tag} n’est pas disponible pour les opérations : {$blockers[$unavailable->id]}.",
                ]);
            }

            $conflicts = $this->conflicts->find(
                $reservation->station,
                $equipmentIds,
                $reservation->starts_at,
                $reservation->ends_at,
                $reservation->id,
            );

            if ($beforeApprovalLedger !== null) {
                $beforeApprovalLedger($reservation);
            }

            if ($overrideCoversOnly !== null && $conflicts->pluck('id')->diff($overrideCoversOnly)->isNotEmpty()) {
                $overrideReason = null;
            }

            if ($conflicts->isNotEmpty() && blank($overrideReason)) {
                if ($leaveRequestedOnConflict) {
                    return $reservation->fresh(['items.equipmentItem', 'responsibleUser', 'approvedBy']) ?? $reservation;
                }

                throw ValidationException::withMessages([
                    'conflict_override_reason' => 'Un motif du responsable est obligatoire pour approuver cette réservation en conflit.',
                ]);
            }

            $reservation->update([
                'status' => ReservationStatus::Approved,
                'approved_by_id' => $actor->id,
                'approved_at' => now(),
                'conflict_override_reason' => $conflicts->isNotEmpty() ? $overrideReason : null,
            ]);

            $items = collect($equipmentIds)->map(fn (string $id): array => ['equipment_item_id' => $id])->all();

            if ($conflicts->isNotEmpty()) {
                $this->ledger->handle(
                    $reservation->station,
                    $actor,
                    LedgerEventType::ConflictOverridden,
                    "Dérogation au conflit pour la réservation {$reservation->title}",
                    $items,
                    ['reservation_id' => $reservation->id, 'payload' => [
                        'reason' => $overrideReason,
                        'conflicting_reservation_ids' => $conflicts->pluck('id')->all(),
                    ]],
                );
            }

            $this->ledger->handle(
                $reservation->station,
                $actor,
                LedgerEventType::ReservationApproved,
                "Réservation approuvée : {$reservation->title}",
                $items,
                ['reservation_id' => $reservation->id],
            );
            $this->notifier->reservationStatusChanged($reservation, $actor);

            // A reason carried over from the previous approval only covers bookings whose crews were told then.
            foreach ($conflicts as $conflict) {
                if (! in_array($conflict->id, $overrideCoversOnly ?? [], true)) {
                    $this->notifier->reservationConflictOverridden($conflict, $actor);
                }
            }

            return $reservation->fresh(['items.equipmentItem', 'responsibleUser', 'approvedBy']) ?? $reservation;
        });
    }
}
