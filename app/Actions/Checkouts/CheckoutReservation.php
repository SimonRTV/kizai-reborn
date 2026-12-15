<?php

namespace App\Actions\Checkouts;

use App\Actions\ConditionReports\ConditionReportService;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Reservations\ReservationConflictService;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Actions\Vehicles\VehicleOdometer;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hand over reserved lines (all or some of them); the lines of an indivisible kit (a van's loadout) go together.
 *
 * Physical custody is the hard guard: equipment that is not active and available is never handed over.
 * Other approved or checked-out reservations are checked on the period the equipment will really be out,
 * [min(now, starts_at), max(now, ends_at)], so neither an early pickup nor a handover after the booked period
 * can take gear another approved booking needs in the meantime.
 * A conflict a manager knowingly overrode is accepted whichever reservation of the pair carries the override.
 * Lines declared unusable or missing are not issued and are ledgered apart from the checkout itself.
 * A fitted item of a van that cannot leave now (VehicleLoadoutAvailability::linesLeftBehindAtHandover) does not
 * hold the van back: when the van leaves, its line is recorded as not issued with the reason, without a report.
 */
class CheckoutReservation
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ConditionReportService $reports,
        private ReservationConflictService $conflicts,
        private VehicleOdometer $odometer,
        private EnsureIndivisibleKitsMoveWhole $wholeKits,
        private VehicleLoadoutAvailability $loadouts,
        private DescribeEquipmentUnavailability $unavailability,
    ) {}

    /**
     * @param  array{items: array<int, array{reservation_item_id: int, condition: string, notes: string, damage_acknowledged?: bool, odometer_km?: int|null, photos?: array<int, UploadedFile>}>}  $data  `odometer_km`: optional departure reading of a van's chassis line
     */
    public function handle(Reservation $reservation, User $actor, array $data): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $data): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if (! in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                throw ValidationException::withMessages(['reservation' => 'Seules les réservations approuvées peuvent être remises.']);
            }

            $reservation->load(['station', 'items.equipmentItem']);
            $inputById = collect($data['items'])->keyBy(fn (array $item) => (int) $item['reservation_item_id']);
            $leftBehind = $this->loadouts->linesLeftBehindAtHandover($reservation, $inputById->keys()->all());
            $this->wholeKits->handle($reservation, [...$inputById->keys()->all(), ...array_keys($leftBehind)], EnsureIndivisibleKitsMoveWhole::HANDOVER);
            $now = now();
            $custodyStartsAt = $reservation->starts_at->min($now);
            $custodyEndsAt = $reservation->ends_at->max($now);
            $issuedItems = [];
            $notIssuedItems = [];
            $notIssuedReasons = [];

            foreach ($reservation->items as $reservationItem) {
                $input = $inputById->get($reservationItem->id);

                if ($reservationItem->status !== ReservationItemStatus::Reserved) {
                    continue;
                }

                if (isset($leftBehind[$reservationItem->id])) {
                    $reason = $this->loadouts->notIssuedReason($leftBehind[$reservationItem->id]);
                    $equipment = $reservationItem->equipmentItem;
                    $reservationItem->update(['status' => ReservationItemStatus::NotIssued, 'not_issued_reason' => $reason]);
                    $notIssuedReasons[$equipment->id] = $reason;
                    $notIssuedItems[] = [
                        'equipment_item_id' => $equipment->id,
                        'before' => $this->equipmentState($equipment),
                        'after' => $this->equipmentState($equipment),
                    ];

                    continue;
                }

                if ($input === null) {
                    continue;
                }

                $equipment = EquipmentItem::query()->lockForUpdate()->findOrFail($reservationItem->equipment_item_id);
                $condition = EquipmentCondition::from($input['condition']);
                $recordedCondition = $equipment->condition;
                $photos = $input['photos'] ?? [];

                if ($this->reports->needsPhoto($condition, $recordedCondition) && $photos === []) {
                    throw ValidationException::withMessages(["items.{$reservationItem->id}.photos" => "Une preuve photo est obligatoire pour {$equipment->asset_tag}."]);
                }

                if ($condition === EquipmentCondition::DamagedUsable && ! ($input['damage_acknowledged'] ?? false)) {
                    throw ValidationException::withMessages(["items.{$reservationItem->id}.damage_acknowledged" => "Confirmez les dommages existants avant de remettre {$equipment->asset_tag}."]);
                }

                if ($equipment->lifecycle_status !== EquipmentLifecycleStatus::Active
                    || $equipment->custody_status !== EquipmentCustodyStatus::Available) {
                    throw ValidationException::withMessages(['reservation' => $this->unavailability->reason($equipment, $reservation->station, $actor)
                        ?? "Le matériel {$equipment->asset_tag} n’est plus disponible."]);
                }

                $blockingConflicts = $this->conflicts->find(
                    $reservation->station,
                    [$equipment->id],
                    $custodyStartsAt,
                    $custodyEndsAt,
                    $reservation->id,
                )
                    ->reject(fn (Reservation $conflict): bool => $conflict->status === ReservationStatus::Requested)
                    ->reject(fn (Reservation $conflict): bool => $this->conflicts->overrideCoversPair($reservation, $conflict));

                if ($blockingConflicts->isNotEmpty()) {
                    $outsideBookedPeriod = $blockingConflicts->first(fn (Reservation $conflict): bool => ! $this->conflicts->bookedPeriodOverlaps($conflict, $reservation->starts_at, $reservation->ends_at));

                    throw ValidationException::withMessages(['reservation' => match (true) {
                        $outsideBookedPeriod === null => "Le matériel {$equipment->asset_tag} présente désormais un conflit de réservation bloquant.",
                        $outsideBookedPeriod->ends_at <= $reservation->starts_at => "Le matériel {$equipment->asset_tag} est réservé par une autre réservation approuvée avant le début de celle-ci : il ne peut pas être remis en avance.",
                        default => "La période de cette réservation est terminée et le matériel {$equipment->asset_tag} est attendu par une autre réservation approuvée : il ne peut plus être remis.",
                    }]);
                }

                $odometerKm = $this->odometer->reading($equipment, $input['odometer_km'] ?? null, "items.{$reservationItem->id}.odometer_km");
                $before = $this->equipmentState($equipment);
                $report = $this->reports->createReport($reservationItem, $actor, ConditionReportPhase::Checkout, [
                    ...$input,
                    'location_id' => $equipment->current_location_id,
                    'odometer_km' => $odometerKm,
                ]);
                $this->odometer->record($equipment, $odometerKm);
                $isIssued = ! in_array($condition, [EquipmentCondition::Unusable, EquipmentCondition::Missing], true);

                if ($isIssued) {
                    $reservationItem->update(['status' => ReservationItemStatus::Issued, 'issued_at' => now()]);
                    $equipment->update(['condition' => $condition, 'custody_status' => EquipmentCustodyStatus::CheckedOut]);
                } else {
                    $reservationItem->update([
                        'status' => ReservationItemStatus::NotIssued,
                        'not_issued_reason' => $input['notes'],
                    ]);
                    $equipment->update([
                        'condition' => $condition,
                        'lifecycle_status' => $this->reports->dispositionFor($condition),
                    ]);
                    $notIssuedReasons[$equipment->id] = $input['notes'];
                }

                $issue = $this->reports->ensureIssue($reservationItem, $report, $actor, $equipment->lifecycle_status, $recordedCondition);

                if ($issue?->wasRecentlyCreated) {
                    $this->recordIssue($reservation, $actor, $equipment, $issue->description);
                }

                $ledgerItem = [
                    'equipment_item_id' => $equipment->id,
                    'before' => $before,
                    'after' => $this->equipmentState($equipment->fresh()),
                ];

                if ($isIssued) {
                    $issuedItems[] = $ledgerItem;
                } else {
                    $notIssuedItems[] = $ledgerItem;
                }
            }

            if ($issuedItems === [] && $notIssuedItems === []) {
                throw ValidationException::withMessages(['items' => 'Sélectionnez au moins un élément réservé à remettre.']);
            }

            if ($reservation->items()->where('status', ReservationItemStatus::Issued)->exists()) {
                $reservation->update([
                    'status' => ReservationStatus::CheckedOut,
                    'checked_out_at' => $reservation->checked_out_at ?? now(),
                ]);
            } elseif (! $reservation->items()->where('status', ReservationItemStatus::Reserved)->exists()) {
                $reservation->update(['status' => ReservationStatus::Completed, 'completed_at' => now()]);
            }

            if ($notIssuedItems !== []) {
                $this->ledger->handle(
                    $reservation->station,
                    $actor,
                    LedgerEventType::EquipmentUpdated,
                    "Matériel non remis pour {$reservation->title}",
                    $notIssuedItems,
                    ['reservation_id' => $reservation->id, 'payload' => [
                        'not_issued' => true,
                        'reasons' => $notIssuedReasons,
                        ...($leftBehind !== [] ? [VehicleLoadoutAvailability::PAYLOAD_KEY => array_values($leftBehind)] : []),
                    ]],
                );
            }

            if ($issuedItems !== []) {
                $this->ledger->handle(
                    $reservation->station,
                    $actor,
                    LedgerEventType::EquipmentCheckedOut,
                    "Matériel remis pour {$reservation->title}",
                    $issuedItems,
                    ['reservation_id' => $reservation->id, 'payload' => ['destination' => $reservation->destination]],
                );
            }

            return $reservation->fresh(['items.equipmentItem.currentLocation', 'conditionReports.attachments']);
        });
    }

    private function recordIssue(Reservation $reservation, User $actor, EquipmentItem $equipment, string $description): void
    {
        $this->ledger->handle(
            $reservation->station,
            $actor,
            LedgerEventType::IssueOpened,
            "Incident ouvert pour {$equipment->asset_tag}",
            [['equipment_item_id' => $equipment->id]],
            ['reservation_id' => $reservation->id, 'payload' => ['description' => $description]],
        );
    }

    /** @return array<string, mixed> */
    private function equipmentState(EquipmentItem $equipment): array
    {
        return $equipment->only(['condition', 'lifecycle_status', 'custody_status', 'current_location_id']);
    }
}
