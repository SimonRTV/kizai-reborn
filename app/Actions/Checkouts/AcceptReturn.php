<?php

namespace App\Actions\Checkouts;

use App\Actions\ConditionReports\ConditionReportService;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Vehicles\VehicleOdometer;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inspect reported returns: the manager records the final condition, location and disposition of each line.
 * The reported lines of an indivisible kit (a van's loadout) are inspected together.
 *
 * Equipment sent to maintenance (or confirmed missing) always ends up with an open issue.
 */
class AcceptReturn
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ConditionReportService $reports,
        private RefreshReservationCustodyStatus $refreshStatus,
        private VehicleOdometer $odometer,
        private EnsureIndivisibleKitsMoveWhole $wholeKits,
    ) {}

    /**
     * @param  array{items: array<int, array{reservation_item_id: int, condition: string, notes: string, location_id?: int|null, disposition?: string|null, odometer_km?: int|null, photos?: array<int, UploadedFile>}>}  $data  Without an `odometer_km`, a van's chassis line keeps the reading of the reported return
     */
    public function handle(Reservation $reservation, User $actor, array $data): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $data): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            $reservation->load(['station', 'items.equipmentItem']);
            $inputById = collect($data['items'])->keyBy(fn (array $item) => (int) $item['reservation_item_id']);
            $this->wholeKits->handle($reservation, $inputById->keys()->all(), EnsureIndivisibleKitsMoveWhole::ACCEPTANCE);
            $ledgerItems = [];

            foreach ($reservation->items as $reservationItem) {
                $input = $inputById->get($reservationItem->id);

                if ($input === null || $reservationItem->status !== ReservationItemStatus::ReturnReported) {
                    continue;
                }

                $equipment = EquipmentItem::query()->lockForUpdate()->findOrFail($reservationItem->equipment_item_id);
                $condition = EquipmentCondition::from($input['condition']);
                $photos = $input['photos'] ?? [];

                if ($this->reports->needsPhoto($condition, $equipment->condition) && $photos === []) {
                    throw ValidationException::withMessages(["items.{$reservationItem->id}.photos" => "Une preuve photo est obligatoire pour {$equipment->asset_tag}."]);
                }

                if ($condition !== EquipmentCondition::Missing && empty($input['location_id'])) {
                    throw ValidationException::withMessages(["items.{$reservationItem->id}.location_id" => 'Sélectionnez l’emplacement du retour accepté.']);
                }

                $odometerKm = $this->odometer->reading($equipment, $input['odometer_km'] ?? null, "items.{$reservationItem->id}.odometer_km")
                    ?? $this->reportedOdometer($reservationItem->id);
                $before = $this->equipmentState($equipment);
                $handoverCondition = $this->reports->handoverCondition($reservationItem);
                $report = $this->reports->createReport($reservationItem, $actor, ConditionReportPhase::ReturnAccepted, [
                    ...$input,
                    'disposition' => $this->dispositionFor($condition, $input['disposition'] ?? null, $handoverCondition)->value,
                    'odometer_km' => $odometerKm,
                ]);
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
                    $this->ledger->handle(
                        $reservation->station,
                        $actor,
                        LedgerEventType::IssueOpened,
                        "Incident ouvert pour {$equipment->asset_tag}",
                        [['equipment_item_id' => $equipment->id]],
                        ['reservation_id' => $reservation->id, 'payload' => ['description' => $issue->description]],
                    );
                }

                $ledgerItems[] = [
                    'equipment_item_id' => $equipment->id,
                    'before' => $before,
                    'after' => $this->equipmentState($equipment->fresh()),
                ];
            }

            if ($ledgerItems === []) {
                throw ValidationException::withMessages(['items' => 'Sélectionnez au moins un retour en attente à accepter.']);
            }

            $releasedEquipmentIds = $this->refreshStatus->handle($reservation);

            $this->ledger->handle(
                $reservation->station,
                $actor,
                LedgerEventType::ReturnAccepted,
                "Retour accepté pour {$reservation->title}",
                $ledgerItems,
                [
                    'reservation_id' => $reservation->id,
                    ...($releasedEquipmentIds === [] ? [] : ['payload' => ['released_equipment_item_ids' => $releasedEquipmentIds]]),
                ],
            );

            return $reservation->fresh(['items.equipmentItem.currentLocation', 'conditionReports.attachments']);
        });
    }

    /**
     * The inspecting manager may keep usable equipment out of service (maintenance) or return it to service;
     * unusable equipment always goes to maintenance and missing equipment always stays missing.
     * Without a choice the condition decides, as for immediate returns.
     */
    private function dispositionFor(EquipmentCondition $condition, ?string $requestedDisposition, ?EquipmentCondition $handoverCondition): EquipmentLifecycleStatus
    {
        $requested = $requestedDisposition === null ? null : EquipmentLifecycleStatus::tryFrom($requestedDisposition);

        if (in_array($condition, [EquipmentCondition::Unusable, EquipmentCondition::Missing], true)
            || ! in_array($requested, [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance], true)) {
            return $this->reports->dispositionFor($condition, $handoverCondition);
        }

        return $requested;
    }

    /**
     * The odometer reading given when the return of the line was reported, if any.
     */
    private function reportedOdometer(int $reservationItemId): ?int
    {
        $odometerKm = ConditionReport::query()
            ->where('reservation_item_id', $reservationItemId)
            ->where('phase', ConditionReportPhase::ReturnReported)
            ->whereNotNull('odometer_km')
            ->latest('reported_at')
            ->latest('id')
            ->value('odometer_km');

        return $odometerKm === null ? null : (int) $odometerKm;
    }

    /** @return array<string, mixed> */
    private function equipmentState(EquipmentItem $equipment): array
    {
        return $equipment->only(['condition', 'lifecycle_status', 'custody_status', 'current_location_id']);
    }
}
