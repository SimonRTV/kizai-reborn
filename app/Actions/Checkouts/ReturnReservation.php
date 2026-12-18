<?php

namespace App\Actions\Checkouts;

use App\Actions\ConditionReports\ConditionReportService;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Actions\Vehicles\VehicleOdometer;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Report the return of issued lines (all or some of them); the issued lines of an indivisible kit (a van's
 * loadout) come back together, a fitted item that did not come back being reported missing in that return.
 *
 * Managers, and borrowers of a station without mandatory inspection, have their return accepted at once;
 * otherwise the equipment waits for inspection and the station managers are notified.
 */
class ReturnReservation
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ConditionReportService $reports,
        private RefreshReservationCustodyStatus $refreshStatus,
        private ImportantEventNotifier $notifier,
        private VehicleOdometer $odometer,
        private EnsureIndivisibleKitsMoveWhole $wholeKits,
    ) {}

    /**
     * @param  array{items: array<int, array{reservation_item_id: int, condition: string, notes: string, location_id?: int|null, odometer_km?: int|null, photos?: array<int, UploadedFile>}>}  $data  `odometer_km`: optional return reading of a van's chassis line, applied to the van once the return is accepted
     */
    public function handle(Reservation $reservation, User $actor, array $data): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $data): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if (! in_array($reservation->status, [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending], true)) {
                throw ValidationException::withMessages(['reservation' => 'Aucun matériel de cette réservation n’est en attente de retour.']);
            }

            $reservation->load(['station', 'items.equipmentItem']);
            $inputById = collect($data['items'])->keyBy(fn (array $item) => (int) $item['reservation_item_id']);
            $this->wholeKits->handle($reservation, $inputById->keys()->all(), EnsureIndivisibleKitsMoveWhole::RETURN);
            $isManager = $actor->canInStation($reservation->station, StationCapability::OperateDesk);
            $acceptImmediately = $isManager || ! $reservation->station->self_return_requires_inspection;
            $ledgerItems = [];

            foreach ($reservation->items as $reservationItem) {
                $input = $inputById->get($reservationItem->id);

                if ($input === null || $reservationItem->status !== ReservationItemStatus::Issued) {
                    continue;
                }

                $equipment = EquipmentItem::query()->lockForUpdate()->findOrFail($reservationItem->equipment_item_id);
                $condition = EquipmentCondition::from($input['condition']);
                $photos = $input['photos'] ?? [];

                if ($this->reports->needsPhoto($condition, $equipment->condition) && $photos === []) {
                    throw ValidationException::withMessages(["items.{$reservationItem->id}.photos" => "Une preuve photo est obligatoire pour {$equipment->asset_tag}."]);
                }

                if ($condition !== EquipmentCondition::Missing && empty($input['location_id'])) {
                    throw ValidationException::withMessages(["items.{$reservationItem->id}.location_id" => 'Sélectionnez l’emplacement de retour.']);
                }

                $odometerKm = $this->odometer->reading($equipment, $input['odometer_km'] ?? null, "items.{$reservationItem->id}.odometer_km");
                $before = $this->equipmentState($equipment);
                $handoverCondition = $this->reports->handoverCondition($reservationItem) ?? $equipment->condition;
                $disposition = $acceptImmediately ? $this->reports->dispositionFor($condition, $handoverCondition)->value : null;
                $report = $this->reports->createReport(
                    $reservationItem,
                    $actor,
                    $acceptImmediately ? ConditionReportPhase::ReturnAccepted : ConditionReportPhase::ReturnReported,
                    [...$input, 'disposition' => $disposition, 'odometer_km' => $odometerKm],
                );

                if ($acceptImmediately) {
                    $this->odometer->record($equipment, $odometerKm);
                    $this->reports->applyAcceptedReturn($reservationItem, $report);
                    $reservationItem->update([
                        'status' => $condition === EquipmentCondition::Missing
                            ? ReservationItemStatus::Missing
                            : ReservationItemStatus::Returned,
                        'returned_at' => now(),
                    ]);

                    $issue = $this->reports->ensureIssue(
                        $reservationItem,
                        $report,
                        $actor,
                        $reservationItem->equipmentItem->lifecycle_status,
                        $handoverCondition,
                    );

                    if ($issue?->wasRecentlyCreated) {
                        $this->recordIssue($reservation, $actor, $equipment, $issue->description);
                    }
                } else {
                    $reservationItem->update(['status' => ReservationItemStatus::ReturnReported]);
                    $equipment->update([
                        'condition' => $condition,
                        'custody_status' => EquipmentCustodyStatus::PendingInspection,
                        'current_location_id' => $condition === EquipmentCondition::Missing ? null : $input['location_id'],
                    ]);
                }

                $ledgerItems[] = [
                    'equipment_item_id' => $equipment->id,
                    'before' => $before,
                    'after' => $this->equipmentState($equipment->fresh()),
                ];
            }

            if ($ledgerItems === []) {
                throw ValidationException::withMessages(['items' => 'Sélectionnez au moins un élément sorti à retourner.']);
            }

            $releasedEquipmentIds = $this->refreshStatus->handle($reservation);

            $this->ledger->handle(
                $reservation->station,
                $actor,
                $acceptImmediately ? LedgerEventType::ReturnAccepted : LedgerEventType::ReturnReported,
                ($acceptImmediately ? 'Retour accepté pour ' : 'Retour signalé pour ').$reservation->title,
                $ledgerItems,
                [
                    'reservation_id' => $reservation->id,
                    ...($releasedEquipmentIds === [] ? [] : ['payload' => ['released_equipment_item_ids' => $releasedEquipmentIds]]),
                ],
            );

            if (! $acceptImmediately) {
                $this->notifier->returnAwaitingInspection($reservation, $actor);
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
