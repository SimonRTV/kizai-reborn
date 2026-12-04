<?php

namespace App\Actions\Equipment;

use App\Actions\Issues\UpcomingReservationsForEquipment;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Take an available equipment item out of service; the item is reloaded and locked first.
 *
 * Retirement is refused while a requested or approved reservation still expects the item, or while the
 * item is the chassis of a vehicle in service (the vehicle is archived instead). It detaches the item
 * from its kit so the kit stays bookable.
 */
class RetireEquipmentItem
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private UpcomingReservationsForEquipment $upcomingReservations,
    ) {}

    public function handle(EquipmentItem $equipmentItem, User $actor): EquipmentItem
    {
        return DB::transaction(function () use ($equipmentItem, $actor): EquipmentItem {
            $equipmentItem = EquipmentItem::query()->lockForUpdate()->findOrFail($equipmentItem->id);

            if ($equipmentItem->custody_status !== EquipmentCustodyStatus::Available) {
                throw ValidationException::withMessages([
                    'equipment' => 'Un matériel sorti ou en attente de retour ne peut pas être retiré du service.',
                ]);
            }

            if ($equipmentItem->lifecycle_status === EquipmentLifecycleStatus::Retired) {
                throw ValidationException::withMessages([
                    'equipment' => 'Ce matériel est déjà retiré du service.',
                ]);
            }

            $this->ensureRetirable($equipmentItem);

            $before = $equipmentItem->only(['lifecycle_status', 'retired_at']);
            $equipmentItem->update([
                'lifecycle_status' => EquipmentLifecycleStatus::Retired,
                'retired_at' => now(),
            ]);
            $this->ledger->handle(
                $equipmentItem->station,
                $actor,
                LedgerEventType::EquipmentRetired,
                "Matériel retiré du service : {$equipmentItem->asset_tag}",
                [[
                    'equipment_item_id' => $equipmentItem->id,
                    'before' => $before,
                    'after' => $equipmentItem->fresh()?->only(['lifecycle_status', 'retired_at']),
                ]],
            );
            $this->detachFromKits($equipmentItem, $actor);

            return $equipmentItem->fresh(['category', 'currentLocation']) ?? $equipmentItem;
        }, attempts: 3);
    }

    /**
     * Refuse the retirement of a vehicle chassis in service or of an item that upcoming reservations still expect.
     *
     * Shared with the resolution of an issue as « retiré du service », which reports under its own error key.
     *
     * @throws ValidationException
     */
    public function ensureRetirable(EquipmentItem $equipmentItem, string $errorKey = 'equipment'): void
    {
        $vehicle = $equipmentItem->vehicle()->whereNull('archived_at')->first();

        if ($vehicle !== null) {
            throw ValidationException::withMessages([
                $errorKey => "Ce matériel est le châssis du véhicule {$vehicle->plate} : archivez le véhicule plutôt que de retirer son châssis.",
            ]);
        }

        $blockingReservations = $this->blockingReservations($equipmentItem);

        if ($blockingReservations->isNotEmpty()) {
            throw ValidationException::withMessages([
                $errorKey => 'Ce matériel est encore prévu dans '.$this->reservationList($blockingReservations)
                    .'. Retirez-le de ces réservations ou annulez-les avant de le retirer du service.',
            ]);
        }
    }

    /**
     * Requested or approved reservations that still expect to pick up the item.
     *
     * @return Collection<int, Reservation>
     */
    public function blockingReservations(EquipmentItem $equipmentItem): Collection
    {
        return $this->upcomingReservations->handle($equipmentItem);
    }

    /**
     * A retired member would make its kit unbookable: the membership ends with the retirement.
     */
    public function detachFromKits(EquipmentItem $equipmentItem, User $actor): void
    {
        $kits = $equipmentItem->kits()->lockForUpdate()->get();

        foreach ($kits as $kit) {
            /** @var Kit $kit */
            $kit->equipmentItems()->detach($equipmentItem->id);
            $this->ledger->handle(
                $equipmentItem->station,
                $actor,
                LedgerEventType::KitMembershipChanged,
                "Matériel retiré du service, sorti du kit : {$kit->name}",
                [[
                    'equipment_item_id' => $equipmentItem->id,
                    'before' => ['kit_id' => $kit->id],
                    'after' => ['kit_id' => null],
                ]],
                ['kit_id' => $kit->id],
            );
        }
    }

    /**
     * @param  Collection<int, Reservation>  $reservations
     */
    private function reservationList(Collection $reservations): string
    {
        $timezone = $reservations->first()?->station->timezone ?? config('stations.default_timezone');
        $titles = $reservations->take(3)->map(fn (Reservation $reservation): string => sprintf(
            '« %s » (du %s)',
            $reservation->title,
            $reservation->starts_at->timezone($timezone)->format('d.m.Y'),
        ));
        $remaining = $reservations->count() - $titles->count();
        $count = $reservations->count();

        return ($count === 1 ? '1 réservation à venir : ' : "{$count} réservations à venir : ")
            .$titles->implode(', ')
            .($remaining > 0 ? " et {$remaining} autre(s)" : '');
    }
}
