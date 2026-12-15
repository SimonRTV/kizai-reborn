<?php

namespace App\Actions\Reservations;

use App\Actions\Checkouts\DescribeEquipmentUnavailability;
use App\Actions\Equipment\EquipmentScanResolver;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mark the reserved lines matching a scanned equipment or kit code as prepared (idempotent).
 *
 * Scanning a van's loadout code prepares the van as it leaves: its fitted items that are not booked (left out of
 * the booking) or that cannot leave now (VehicleLoadoutAvailability) are skipped; its chassis never is.
 */
class PrepareReservationItems
{
    public function __construct(
        private EquipmentScanResolver $scanResolver,
        private RecordLedgerEntry $ledger,
        private VehicleLoadoutAvailability $loadouts,
        private DescribeEquipmentUnavailability $unavailability,
    ) {}

    public function handle(Reservation $reservation, User $actor, string $code): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $code): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if (! in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                throw ValidationException::withMessages(['reservation' => 'Seules les réservations approuvées peuvent être préparées.']);
            }

            $reservation->load('station');
            $scan = $this->scanResolver->resolve($reservation->station, $code);
            $scannedIds = $scan['kit'] === null
                ? $scan['equipment']->pluck('id')
                : $this->kitMembersToPrepare($reservation, $scan['kit']);
            $reservationItems = $reservation->items()
                ->whereIn('equipment_item_id', $scannedIds)
                ->where('status', ReservationItemStatus::Reserved)
                ->lockForUpdate()
                ->get();

            if ($reservationItems->count() !== $scannedIds->unique()->count()) {
                throw ValidationException::withMessages(['code' => "{$scan['label']} ne correspond pas entièrement au matériel restant à préparer."]);
            }

            $equipment = EquipmentItem::query()
                ->whereIn('id', $scannedIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($reservationItems as $reservationItem) {
                $item = $equipment->get($reservationItem->equipment_item_id);

                if ($item === null) {
                    throw ValidationException::withMessages(['code' => "Le matériel {$reservationItem->equipment_item_id} n’est plus disponible pour la préparation."]);
                }

                if ($item->lifecycle_status !== EquipmentLifecycleStatus::Active
                    || $item->custody_status !== EquipmentCustodyStatus::Available) {
                    throw ValidationException::withMessages(['code' => $this->unavailability->reason($item, $reservation->station, $actor)
                        ?? "Le matériel {$item->asset_tag} n’est plus disponible pour la préparation."]);
                }
            }

            $newlyPrepared = $reservationItems->whereNull('prepared_at');

            if ($newlyPrepared->isEmpty()) {
                return $reservation->fresh(['items.equipmentItem.currentLocation', 'items.preparedBy']) ?? $reservation;
            }

            foreach ($newlyPrepared as $reservationItem) {
                $reservationItem->update(['prepared_at' => now(), 'prepared_by_id' => $actor->id]);
            }

            $this->ledger->handle(
                $reservation->station,
                $actor,
                LedgerEventType::ReservationPreparationUpdated,
                "Préparation enregistrée : {$scan['label']}",
                $newlyPrepared->map(fn ($item): array => ['equipment_item_id' => $item->equipment_item_id])->values()->all(),
                ['reservation_id' => $reservation->id, 'payload' => ['code' => $code, 'prepared' => true]],
            );

            return $reservation->fresh(['items.equipmentItem.currentLocation', 'items.preparedBy']) ?? $reservation;
        });
    }

    /**
     * The members of a scanned kit to prepare: all of them, but for a van's loadout the fitted items the reservation
     * does not book or that cannot leave now.
     *
     * @return Collection<int, string>
     */
    private function kitMembersToPrepare(Reservation $reservation, Kit $kit): Collection
    {
        $members = $kit->equipmentItems->toBase();
        $vehicle = $kit->vehicle()->first(['id', 'kit_id', 'equipment_item_id', 'plate']);

        if (! $vehicle instanceof Vehicle) {
            return $members->pluck('id');
        }

        $kit->setRelation('vehicle', $vehicle);
        $bookedIds = $reservation->items()
            ->whereIn('equipment_item_id', $members->pluck('id'))
            ->where('status', ReservationItemStatus::Reserved)
            ->pluck('equipment_item_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
        $stayingIds = array_column($this->loadouts->blockedNowByKit($reservation->station, [$kit])[$kit->id] ?? [], 'equipment_item_id');

        return $members
            ->filter(fn (EquipmentItem $item): bool => $item->id === $vehicle->equipment_item_id
                || (in_array($item->id, $bookedIds, true) && ! in_array($item->id, $stayingIds, true)))
            ->pluck('id')
            ->values();
    }
}
