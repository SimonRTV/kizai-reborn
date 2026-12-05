<?php

namespace App\Actions\Reservations;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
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
 * A van booking stays approvable when only fitted items of its loadout are blocked for the period
 * (VehicleLoadoutAvailability::blockedFittedLines): their lines are kept and flagged rather than dropped, since
 * the item may still come back in time; the approval ledger entry lists them (`left_out_fitted_items`), the
 * crew is told, and the handover records them as not issued if they still cannot leave. Fitted items the last save
 * left out that could travel again for the period (VehicleLoadoutAvailability::availableAgain) are booked again
 * first, and listed in the approval ledger entry (`added_back_fitted_items`).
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
        private VehicleLoadoutAvailability $loadouts,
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
            $addedBack = $this->loadouts->availableAgain($reservation);

            foreach ($addedBack as $item) {
                $reservation->items()->create([
                    'equipment_item_id' => $item['equipment_item_id'],
                    'source_kit_id' => $item['kit_id'],
                    'source_kit_name' => $item['kit_name'],
                ]);
            }

            if ($addedBack !== []) {
                $reservation->load('items.equipmentItem');
            }

            /** @var array<int, string> $equipmentIds */
            $equipmentIds = $reservation->items->pluck('equipment_item_id')->all();
            $lockedEquipment = EquipmentItem::query()->whereIn('id', $equipmentIds)->lockForUpdate()->get();
            $blockedFittedLines = $this->loadouts->blockedFittedLines($reservation);
            $checkedEquipment = $lockedEquipment->reject(fn (EquipmentItem $item): bool => isset($blockedFittedLines[$item->id]));
            $blockers = $this->availability->operationalBlockers($reservation->station, $checkedEquipment, $reservation->starts_at);
            $unavailable = $checkedEquipment->first(fn (EquipmentItem $item): bool => isset($blockers[$item->id]));

            if ($unavailable !== null) {
                throw ValidationException::withMessages([
                    'reservation' => "Le matériel {$unavailable->asset_tag} n’est pas disponible pour les opérations : {$blockers[$unavailable->id]}.",
                ]);
            }

            $conflicts = $this->conflicts->find(
                $reservation->station,
                array_values(array_diff($equipmentIds, array_keys($blockedFittedLines))),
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
                ['reservation_id' => $reservation->id, ...($blockedFittedLines !== [] || $addedBack !== []
                    ? ['payload' => [
                        ...($blockedFittedLines !== [] ? [VehicleLoadoutAvailability::PAYLOAD_KEY => array_values($blockedFittedLines)] : []),
                        ...($addedBack !== [] ? ['added_back_fitted_items' => array_map(
                            fn (array $item): array => array_intersect_key($item, array_flip(['equipment_item_id', 'asset_tag', 'name', 'vehicle_plate'])),
                            $addedBack,
                        )] : []),
                    ]]
                    : [])],
            );
            $this->notifier->reservationStatusChanged($reservation, $actor, $this->loadouts->note($this->loadouts->forReservation($reservation)));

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
