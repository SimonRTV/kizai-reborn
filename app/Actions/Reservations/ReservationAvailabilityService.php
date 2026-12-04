<?php

namespace App\Actions\Reservations;

use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Search the equipment and complete kits of a station that are free for a period (half-open).
 *
 * Selected items that became unavailable are reported with a reason and same-category alternatives.
 * The operational rule (`operationalBlockers`) is shared with SaveReservation and ApproveReservation,
 * so the search, the save and the approval always agree on what can be booked.
 *
 * Members of an indivisible kit (a van's fitted loadout, a flight-cased kit) are never offered on their
 * own: a selected one is reported unavailable with a reason pointing to its van or kit. Vans are listed
 * apart (`vehicles`), with their availability for the period, and their loadout kits are left out of `kits`.
 */
class ReservationAvailabilityService
{
    public function __construct(
        private ReservationConflictService $conflicts,
        private IndivisibleKitMembership $memberships,
    ) {}

    /**
     * Search wildcards are escaped with "!" so the LIKE filter behaves the same on SQLite and MySQL.
     *
     * @param  array{starts_at: string, ends_at: string, search: string|null, equipment_category_id: int|null, location_id: int|null, reservation_id: string|null, equipment_item_ids: array<int, string>, kit_ids: array<int, string>, production_id?: string|null, include_vehicles?: bool}  $data
     * @return array{equipment: list<array<string, mixed>>, kits: list<array<string, mixed>>, unavailable_equipment: list<array<string, mixed>>, unavailable_kits: list<array<string, mixed>>, unavailable_equipment_item_ids: list<string>, unavailable_kit_ids: list<string>, vehicles: list<array<string, mixed>>}
     */
    public function search(Station $station, array $data): array
    {
        $startsAt = Carbon::parse($data['starts_at'], $station->timezone)->utc();
        $endsAt = Carbon::parse($data['ends_at'], $station->timezone)->utc();
        $search = $data['search'] === null ? null : '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $data['search']).'%';
        $equipmentRelations = ['category:id,name', 'currentLocation:id,name', 'attachments'];
        $kitRelations = ['homeLocation:id,name', 'equipmentItems.category:id,name', 'attachments'];

        $matchingEquipment = $station->equipmentItems()
            ->with($equipmentRelations)
            ->whereIn('lifecycle_status', [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance])
            ->when($data['equipment_category_id'] !== null, fn (Builder $query) => $query->where('equipment_category_id', $data['equipment_category_id']))
            ->when($data['location_id'] !== null, fn (Builder $query) => $query->where('current_location_id', $data['location_id']))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("equipment_items.asset_tag like ? escape '!'", [$search])
                ->orWhereRaw("equipment_items.name like ? escape '!'", [$search])
                ->orWhereRaw("equipment_items.manufacturer like ? escape '!'", [$search])
                ->orWhereRaw("equipment_items.model like ? escape '!'", [$search])))
            ->orderBy('name')
            ->limit(100)
            ->get();

        $selectedEquipment = $station->equipmentItems()
            ->with($equipmentRelations)
            ->whereIn('id', $data['equipment_item_ids'])
            ->get();
        $candidateEquipment = $matchingEquipment->merge($selectedEquipment)->unique('id')->values();
        $indivisible = $this->memberships->forEquipment($station, $candidateEquipment->pluck('id')->all());
        $operationalBlockers = $this->operationalBlockers($station, $candidateEquipment, $startsAt);
        $conflicts = $candidateEquipment->isEmpty()
            ? collect()
            : $this->conflicts->find($station, $candidateEquipment->pluck('id')->all(), $startsAt, $endsAt, $data['reservation_id']);
        $blockedIds = $conflicts
            ->flatMap(fn (Reservation $conflict) => $conflict->items->pluck('equipment_item_id'))
            ->unique()
            ->values();
        $bookedIds = $conflicts
            ->filter(fn (Reservation $conflict): bool => $this->conflicts->bookedPeriodOverlaps($conflict, $startsAt, $endsAt))
            ->flatMap(fn (Reservation $conflict) => $conflict->items->pluck('equipment_item_id'))
            ->unique()
            ->values();
        $awaitingInspectionIds = $conflicts
            ->flatMap(fn (Reservation $conflict) => $conflict->items
                ->filter(fn (ReservationItem $line): bool => $line->status === ReservationItemStatus::ReturnReported)
                ->pluck('equipment_item_id'))
            ->unique()
            ->values();
        $availableEquipment = $candidateEquipment
            ->reject(fn (EquipmentItem $equipment): bool => isset($operationalBlockers[$equipment->id])
                || isset($indivisible[$equipment->id])
                || $blockedIds->contains($equipment->id));
        $resultEquipment = $matchingEquipment
            ->filter(fn (EquipmentItem $equipment): bool => $availableEquipment->contains('id', $equipment->id))
            ->map(fn (EquipmentItem $equipment): array => $this->equipmentPayload($equipment))
            ->values();

        $kits = $station->kits()
            ->whereNull('archived_at')
            ->whereDoesntHave('vehicle')
            ->with($kitRelations)
            ->when($data['equipment_category_id'] !== null, fn (Builder $query) => $query->whereHas('equipmentItems', fn (Builder $query) => $query->where('equipment_category_id', $data['equipment_category_id'])))
            ->when($data['location_id'] !== null, fn (Builder $query) => $query->where('home_location_id', $data['location_id']))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("kits.asset_tag like ? escape '!'", [$search])
                ->orWhereRaw("kits.name like ? escape '!'", [$search])))
            ->orderBy('name')
            ->limit(60)
            ->get();
        $selectedKits = $station->kits()
            ->whereNull('archived_at')
            ->whereIn('id', $data['kit_ids'])
            ->with($kitRelations)
            ->get();
        $candidateKits = $kits->merge($selectedKits)->unique('id')->values();
        $kitEquipment = $candidateKits->flatMap(fn (Kit $kit) => $kit->equipmentItems)->unique('id')->values();
        $kitOperationalBlockers = $this->operationalBlockers($station, $kitEquipment, $startsAt);
        $blockedKitEquipmentIds = $this->conflicts->blockingEquipmentIdsForPeriod(
            $station,
            $kitEquipment->pluck('id')->all(),
            $startsAt,
            $endsAt,
            $data['reservation_id'],
        );

        $kitIsAvailable = fn (Kit $kit): bool => $kit->equipmentItems->isNotEmpty()
            && $kit->equipmentItems->every(fn (EquipmentItem $equipment): bool => ! isset($kitOperationalBlockers[$equipment->id])
                && ! $blockedKitEquipmentIds->contains($equipment->id));
        $resultKits = $kits->filter($kitIsAvailable)->map(fn (Kit $kit): array => $this->kitPayload($kit))->values();

        $unavailableEquipment = $selectedEquipment
            ->reject(fn (EquipmentItem $equipment): bool => $availableEquipment->contains('id', $equipment->id))
            ->map(function (EquipmentItem $equipment) use ($availableEquipment, $operationalBlockers, $blockedIds, $bookedIds, $awaitingInspectionIds, $indivisible): array {
                $blockedByCustodyOnly = $blockedIds->contains($equipment->id) && ! $bookedIds->contains($equipment->id);
                $reason = match (true) {
                    isset($indivisible[$equipment->id]) => $this->memberships->reason($indivisible[$equipment->id]),
                    isset($operationalBlockers[$equipment->id]) => Str::ucfirst($operationalBlockers[$equipment->id]).'.',
                    $blockedByCustodyOnly && $awaitingInspectionIds->contains($equipment->id) => 'Inspection du retour en attente.',
                    $blockedByCustodyOnly => 'Actuellement sorti et pas encore retourné.',
                    default => 'Indisponible pour cette période.',
                };
                $alternatives = $availableEquipment
                    ->where('equipment_category_id', $equipment->equipment_category_id)
                    ->take(3)
                    ->map(fn (EquipmentItem $alternative): array => $this->equipmentPayload($alternative))
                    ->values()
                    ->all();

                return [...$this->equipmentPayload($equipment), 'reason' => $reason, 'alternatives' => $alternatives];
            })
            ->values();
        $unavailableKits = $selectedKits->reject($kitIsAvailable)->map(fn (Kit $kit): array => [
            ...$this->kitPayload($kit),
            'reason' => 'Un ou plusieurs éléments du kit sont indisponibles pour cette période.',
        ])->values();

        return [
            'equipment' => array_values($resultEquipment->all()),
            'kits' => array_values($resultKits->all()),
            'unavailable_equipment' => array_values($unavailableEquipment->all()),
            'unavailable_kits' => array_values($unavailableKits->all()),
            'unavailable_equipment_item_ids' => array_column($unavailableEquipment->all(), 'id'),
            'unavailable_kit_ids' => array_column($unavailableKits->all(), 'id'),
            'vehicles' => ($data['include_vehicles'] ?? true)
                ? $this->vehicles($station, $startsAt, $endsAt, $data['reservation_id'], $data['production_id'] ?? null)
                : [],
        ];
    }

    /**
     * The vans of the station in service, each with its availability for the period: booking a van books
     * its whole loadout kit, so a van is free only when its chassis and every fitted item are.
     * `booked_by_production` tells that another reservation of the given production already holds the van.
     *
     * @return list<array{id: string, plate: string, name: string, asset_tag: string, image_url: string|null, seats: int|null, kit_id: string, kit_asset_tag: string, equipment_count: int, available: bool, reason: string|null, booked_by_production: bool}>
     */
    private function vehicles(Station $station, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $reservationId, ?string $productionId): array
    {
        $vehicles = $station->vehicles()
            ->whereNull('archived_at')
            ->whereHas('kit', fn (Builder $query) => $query->whereNull('archived_at'))
            ->with(['equipmentItem.attachments', 'kit.equipmentItems'])
            ->get();

        if ($vehicles->isEmpty()) {
            return [];
        }

        $members = $vehicles->flatMap(fn (Vehicle $vehicle) => $vehicle->kit->equipmentItems ?? [])->unique('id')->values();
        $blockers = $this->operationalBlockers($station, $members, $startsAt);
        $conflicts = $this->conflicts->find($station, $members->pluck('id')->all(), $startsAt, $endsAt, $reservationId);
        $blockedIds = $conflicts->flatMap(fn (Reservation $conflict) => $conflict->items->pluck('equipment_item_id'))->unique()->values();

        return array_values($vehicles
            ->sortBy(fn (Vehicle $vehicle): string => mb_strtolower($vehicle->equipmentItem->name.' '.$vehicle->plate))
            ->map(function (Vehicle $vehicle) use ($blockers, $conflicts, $blockedIds, $productionId): array {
                $chassis = $vehicle->equipmentItem;
                /** @var Kit $kit */
                $kit = $vehicle->kit;
                $chassisConflicts = $conflicts->filter(fn (Reservation $conflict): bool => $conflict->items->contains('equipment_item_id', $chassis->id));
                $unavailableMember = $kit->equipmentItems->first(fn (EquipmentItem $item): bool => $item->id !== $chassis->id
                    && (isset($blockers[$item->id]) || $blockedIds->contains($item->id)));
                $reason = match (true) {
                    isset($blockers[$chassis->id]) => Str::ucfirst($blockers[$chassis->id]).'.',
                    $chassisConflicts->isNotEmpty() => 'Déjà réservé pour cette période.',
                    $unavailableMember !== null => "Dotation incomplète : {$unavailableMember->asset_tag} "
                        .($blockers[$unavailableMember->id] ?? 'est réservé ailleurs').'.',
                    default => null,
                };

                return [
                    'id' => $vehicle->id,
                    'plate' => $vehicle->plate,
                    'name' => $chassis->name,
                    'asset_tag' => $chassis->asset_tag,
                    'image_url' => $chassis->image_url,
                    'seats' => $vehicle->seats,
                    'kit_id' => $kit->id,
                    'kit_asset_tag' => $kit->asset_tag,
                    'equipment_count' => $kit->equipmentItems->count(),
                    'available' => $reason === null,
                    'reason' => $reason,
                    'booked_by_production' => $productionId !== null
                        && $chassisConflicts->contains(fn (Reservation $conflict): bool => $conflict->production_id === $productionId),
                ];
            })
            ->all());
    }

    /**
     * The equipment that cannot be booked for a period starting at the given moment, whatever its bookings.
     *
     * Retired and missing equipment is never bookable. Equipment in maintenance is bookable again from the
     * expected return date of its open issue; without such a date nobody knows when it will be back.
     * Custody (checked out, pending inspection) is deliberately ignored: it is a matter of booked periods.
     * The chassis of an archived van is not bookable either until the van is restored.
     *
     * @param  iterable<EquipmentItem>  $equipment
     * @return array<string, string> French reason (lowercase, without final period) keyed by equipment id
     */
    public function operationalBlockers(Station $station, iterable $equipment, CarbonInterface $startsAt): array
    {
        $blockers = [];
        $inMaintenance = [];
        $equipment = collect($equipment);
        $archivedChassis = $this->memberships->archivedVehicleChassis(
            $station,
            $equipment->map(fn (EquipmentItem $item): string => (string) $item->id)->values()->all(),
        );

        foreach ($equipment as $item) {
            if (isset($archivedChassis[$item->id])) {
                $blockers[$item->id] = "véhicule {$archivedChassis[$item->id]} archivé";
            } elseif ($item->lifecycle_status === EquipmentLifecycleStatus::Retired) {
                $blockers[$item->id] = 'retiré du service';
            } elseif ($item->lifecycle_status === EquipmentLifecycleStatus::Missing) {
                $blockers[$item->id] = 'signalé comme manquant';
            } elseif ($item->lifecycle_status === EquipmentLifecycleStatus::Maintenance) {
                $inMaintenance[] = $item->id;
            }
        }

        if ($inMaintenance === []) {
            return $blockers;
        }

        $expectedBackOn = EquipmentIssue::query()
            ->where('station_id', $station->id)
            ->whereIn('equipment_item_id', $inMaintenance)
            ->where('status', EquipmentIssueStatus::Open)
            ->whereNotNull('expected_back_on')
            ->get(['equipment_item_id', 'expected_back_on'])
            ->groupBy('equipment_item_id')
            ->map(fn ($issues) => $issues->max('expected_back_on'));
        $startsOn = $startsAt->toImmutable()->setTimezone($station->timezone)->toDateString();

        foreach ($inMaintenance as $equipmentId) {
            $backOn = $expectedBackOn->get($equipmentId);

            if (! $backOn instanceof CarbonInterface) {
                $blockers[$equipmentId] = 'en maintenance';
            } elseif ($startsOn < $backOn->toDateString()) {
                $blockers[$equipmentId] = 'en maintenance jusqu’au '.$backOn->format('d.m.Y');
            }
        }

        return $blockers;
    }

    /** @return array{id: string, asset_tag: string, name: string, image_url: string|null, category: string|null, location: string|null} */
    private function equipmentPayload(EquipmentItem $equipment): array
    {
        return [
            'id' => $equipment->id,
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'image_url' => $equipment->image_url,
            'category' => $equipment->category?->name,
            'location' => $equipment->currentLocation?->name,
        ];
    }

    /** @return array{id: string, asset_tag: string, name: string, image_url: string|null, location: string|null, equipment_count: int} */
    private function kitPayload(Kit $kit): array
    {
        return [
            'id' => $kit->id,
            'asset_tag' => $kit->asset_tag,
            'name' => $kit->name,
            'image_url' => $kit->image_url,
            'location' => $kit->homeLocation?->name,
            'equipment_count' => $kit->equipmentItems->count(),
        ];
    }
}
