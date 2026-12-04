<?php

namespace App\Actions\Vehicles;

use App\Actions\Equipment\SaveEquipmentItem;
use App\Actions\Kits\SaveKit;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bring the fitted loadout ("dotation fixe") of a vehicle in line with a list of fitted items.
 *
 * The loadout is an indivisible kit holding the chassis and every fitted item, saved through SaveKit
 * (so kit membership changes reach the ledger). Newly fitted items that are in the warehouse move to the
 * cargo-space location of the van through SaveEquipmentItem; items removed from the loadout are released
 * from the kit and can be booked individually again (they stay where they physically are).
 */
class SyncVehicleLoadout
{
    /** Suffix of the loadout kit asset tag, derived from the chassis tag. */
    public const KIT_TAG_SUFFIX = '-DOT';

    public function __construct(
        private SaveKit $saveKit,
        private SaveEquipmentItem $saveEquipment,
    ) {}

    /**
     * The asset tag of the loadout kit of a chassis: kit and equipment tags share one namespace per station.
     */
    public static function kitTagFor(string $chassisTag): string
    {
        return $chassisTag.self::KIT_TAG_SUFFIX;
    }

    /**
     * @param  array<int, string>  $fittedEquipmentIds  Fitted items, without the chassis (it is always part of the loadout).
     */
    public function handle(Station $station, User $actor, Vehicle $vehicle, array $fittedEquipmentIds): Kit
    {
        return DB::transaction(function () use ($station, $actor, $vehicle, $fittedEquipmentIds): Kit {
            $vehicle->loadMissing(['equipmentItem', 'location', 'kit']);
            $chassis = $vehicle->equipmentItem;
            $kit = $vehicle->kit;
            $fittedIds = collect($fittedEquipmentIds)
                ->map(fn (mixed $id): string => strtolower((string) $id))
                ->reject(fn (string $id): bool => $id === $chassis->id)
                ->unique()
                ->values();
            $fitted = $this->fittedItems($station, $fittedIds->all(), $kit);
            $tag = self::kitTagFor($chassis->asset_tag);
            $this->ensureKitTagIsFree($station, $tag, $kit);
            $previousIds = $kit?->equipmentItems()->pluck('equipment_items.id')->map(fn (mixed $id): string => (string) $id) ?? collect();

            $kit = $this->saveKit->handle($station, $actor, [
                'asset_tag' => $tag,
                'name' => "Dotation fixe {$chassis->name} ({$vehicle->plate})",
                'description' => "Équipement installé à demeure dans le véhicule {$vehicle->plate}. Il se réserve et se sort avec le véhicule.",
                'home_location_id' => $vehicle->location_id,
                'is_indivisible' => true,
                'equipment_item_ids' => [$chassis->id, ...$fittedIds->all()],
            ], $kit);

            if ($vehicle->kit_id !== $kit->id) {
                $vehicle->kit()->associate($kit);
                $vehicle->save();
            }

            if ($vehicle->location_id !== null) {
                $fitted
                    ->reject(fn (EquipmentItem $item): bool => $previousIds->contains($item->id))
                    ->filter(fn (EquipmentItem $item): bool => $item->custody_status === EquipmentCustodyStatus::Available
                        && $item->current_location_id !== $vehicle->location_id)
                    ->each(fn (EquipmentItem $item) => $this->saveEquipment->handle(
                        $station,
                        $actor,
                        ['current_location_id' => $vehicle->location_id],
                        $item,
                    ));
            }

            return $kit;
        });
    }

    /**
     * The fitted items, checked: they belong to the station, are not retired (unless already fitted) and are in no other kit.
     *
     * @param  array<int, string>  $fittedIds
     * @return Collection<int, EquipmentItem>
     */
    private function fittedItems(Station $station, array $fittedIds, ?Kit $kit): Collection
    {
        if ($fittedIds === []) {
            return collect();
        }

        $items = EquipmentItem::query()
            ->where('station_id', $station->id)
            ->whereIn('id', $fittedIds)
            ->with('kits:id,name')
            ->lockForUpdate()
            ->get();

        if ($items->count() !== count($fittedIds)) {
            throw ValidationException::withMessages([
                'fitted_equipment_item_ids' => 'Un ou plusieurs équipements ne sont pas disponibles dans cette station.',
            ]);
        }

        $messages = $items
            ->sortBy('asset_tag')
            ->map(function (EquipmentItem $item) use ($kit): ?string {
                $alreadyFitted = $kit !== null && $item->kits->contains('id', $kit->id);

                if ($item->lifecycle_status === EquipmentLifecycleStatus::Retired && ! $alreadyFitted) {
                    return "Le matériel {$item->asset_tag} est retiré du service.";
                }

                $otherKit = $item->kits->first(fn (Kit $candidate): bool => $candidate->id !== $kit?->id);

                return $otherKit === null
                    ? null
                    : "Le matériel {$item->asset_tag} fait déjà partie du kit « {$otherKit->name} » : retirez-le de ce kit d’abord.";
            })
            ->filter()
            ->values();

        if ($messages->isNotEmpty()) {
            throw ValidationException::withMessages(['fitted_equipment_item_ids' => $messages->implode(' ')]);
        }

        $this->ensureNewItemsAreNotBookedElsewhere(
            $station,
            $items->reject(fn (EquipmentItem $item): bool => $kit !== null && $item->kits->contains('id', $kit->id)),
            $kit,
        );

        return $items->values();
    }

    /**
     * An item still promised to an open reservation of its own (or of another kit) cannot be fitted: once in the
     * loadout it could no longer be booked alone, and it would be moved into the van while another crew expects it.
     *
     * @param  Collection<int, EquipmentItem>  $newItems
     */
    private function ensureNewItemsAreNotBookedElsewhere(Station $station, Collection $newItems, ?Kit $kit): void
    {
        if ($newItems->isEmpty()) {
            return;
        }

        $lines = ReservationItem::query()
            ->whereIn('equipment_item_id', $newItems->pluck('id')->all())
            ->whereIn('status', [ReservationItemStatus::Reserved, ReservationItemStatus::Issued, ReservationItemStatus::ReturnReported])
            ->when($kit !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereNull('source_kit_id')
                ->orWhere('source_kit_id', '!=', $kit?->id)))
            ->whereHas('reservation', fn (Builder $query) => $query
                ->where('station_id', $station->id)
                ->whereIn('status', [ReservationStatus::Draft, ReservationStatus::Requested, ReservationStatus::Approved, ReservationStatus::CheckedOut, ReservationStatus::ReturnPending])
                ->where(fn (Builder $query) => $query
                    ->where('ends_at', '>', now())
                    ->orWhereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending])))
            ->with('reservation:id,title,starts_at')
            ->get(['id', 'reservation_id', 'equipment_item_id']);

        if ($lines->isEmpty()) {
            return;
        }

        $messages = $newItems
            ->sortBy('asset_tag')
            ->map(function (EquipmentItem $item) use ($lines, $station): ?string {
                $reservations = $lines
                    ->where('equipment_item_id', $item->id)
                    ->map(fn (ReservationItem $line): Reservation => $line->reservation)
                    ->unique('id')
                    ->sortBy('starts_at')
                    ->map(fn (Reservation $reservation): string => "« {$reservation->title} » ({$reservation->starts_at->setTimezone($station->timezone)->format('d.m.Y')})");

                return $reservations->isEmpty()
                    ? null
                    : "Le matériel {$item->asset_tag} est encore attendu par la réservation {$reservations->implode(', ')} : retirez-le de cette réservation ou attendez son retour avant de l’installer dans le véhicule.";
            })
            ->filter()
            ->values();

        throw ValidationException::withMessages(['fitted_equipment_item_ids' => $messages->implode(' ')]);
    }

    /**
     * Kit and equipment tags share one namespace per station and scan regardless of case.
     */
    private function ensureKitTagIsFree(Station $station, string $tag, ?Kit $kit): void
    {
        $taken = $station->kits()->whereRaw('lower(asset_tag) = lower(?)', [$tag])->when($kit !== null, fn ($query) => $query->whereKeyNot($kit->id))->exists()
            || $station->equipmentItems()->whereRaw('lower(asset_tag) = lower(?)', [$tag])->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'asset_tag' => "L’identifiant {$tag} de la dotation fixe est déjà utilisé dans la station : choisissez un autre identifiant pour le véhicule.",
            ]);
        }
    }
}
