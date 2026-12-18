<?php

namespace App\Actions\Reservations;

use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 * A van whose only blocked members are fitted items stays available: it leaves without them
 * (VehicleLoadoutAvailability), while a flight case stays unavailable as soon as one member is.
 *
 * `equipment_groups` gathers the free equipment by type (same category, manufacturer and model, or same name
 * when neither is filled in), so a booking can ask for "2 of these" without naming the units. The units of
 * a type that are booked, out or in maintenance for the period stay listed apart (`unavailable_items`), each
 * with the reason, so the form shows why they cannot be picked; a type without any free unit is still listed.
 *
 * A unit that is unavailable because it is booked or out also carries the reservations that block it
 * (`reservations`, see ReservationConflictService::blockingSummary), detailed according to what the viewer may see.
 *
 * @phpstan-import-type LeftOutFittedItem from VehicleLoadoutAvailability
 */
class ReservationAvailabilityService
{
    /** The flat `equipment` list is capped once availability is known; `equipment_groups` counts every free unit. */
    private const EQUIPMENT_LIST_LIMIT = 100;

    public function __construct(
        private ReservationConflictService $conflicts,
        private IndivisibleKitMembership $memberships,
        private OperationalBlockers $blockers,
        private VehicleLoadoutAvailability $loadouts,
    ) {}

    /**
     * Search wildcards are escaped with "!" so the LIKE filter behaves the same on SQLite and MySQL.
     *
     * @param  array{starts_at: string, ends_at: string, search: string|null, equipment_category_id: int|null, location_id: int|null, reservation_id: string|null, equipment_item_ids: array<int, string>, kit_ids: array<int, string>, production_id?: string|null, include_vehicles?: bool}  $data
     * @param  User|null  $viewer  Who searches: decides how much of the blocking reservations is told.
     * @return array{equipment: list<array<string, mixed>>, equipment_groups: list<array<string, mixed>>, kits: list<array<string, mixed>>, unavailable_equipment: list<array<string, mixed>>, unavailable_kits: list<array<string, mixed>>, unavailable_equipment_item_ids: list<string>, unavailable_kit_ids: list<string>, vehicles: list<array<string, mixed>>}
     */
    public function search(Station $station, array $data, ?User $viewer = null): array
    {
        $startsAt = Carbon::parse($data['starts_at'], $station->timezone)->utc();
        $endsAt = Carbon::parse($data['ends_at'], $station->timezone)->utc();
        $search = $data['search'] === null ? null : '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $data['search']).'%';
        $equipmentRelations = ['category:id,name', 'currentLocation:id,name', 'attachments'];
        $kitRelations = ['homeLocation:id,name', 'equipmentItems.category:id,name', 'attachments', 'vehicle:id,kit_id,equipment_item_id,plate'];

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
            ->get();

        $selectedEquipment = $station->equipmentItems()
            ->with($equipmentRelations)
            ->whereIn('id', $data['equipment_item_ids'])
            ->get();
        $candidateEquipment = $matchingEquipment->merge($selectedEquipment)->unique('id')->values();
        $indivisible = $this->memberships->forEquipment($station, $candidateEquipment->pluck('id')->all());
        $blockerDetails = $this->blockers->forPeriodStartingAt($station, $candidateEquipment, $startsAt);
        $operationalBlockers = array_map(fn (array $blocker): string => $blocker['label'], $blockerDetails);
        $conflicts = $candidateEquipment->isEmpty()
            ? collect()
            : $this->conflicts->find($station, $candidateEquipment->pluck('id')->all(), $startsAt, $endsAt, $data['reservation_id']);
        $blockedIds = $conflicts
            ->flatMap(fn (Reservation $conflict) => $conflict->items->pluck('equipment_item_id'))
            ->unique()
            ->values();
        $availableEquipment = $candidateEquipment
            ->reject(fn (EquipmentItem $equipment): bool => isset($operationalBlockers[$equipment->id])
                || isset($indivisible[$equipment->id])
                || $blockedIds->contains($equipment->id));
        $availableIds = $availableEquipment->pluck('id')->flip();
        $freeMatchingEquipment = $matchingEquipment
            ->filter(fn (EquipmentItem $equipment): bool => $availableIds->has($equipment->id))
            ->values();
        $reasonFor = fn (EquipmentItem $equipment): string => $this->unavailabilityReason($station, $equipment, $indivisible, $operationalBlockers, $conflicts, $startsAt, $endsAt);
        $viewerCanManage = $viewer !== null && $viewer->canInStation($station, StationCapability::OperateDesk);
        $blockingSummaries = $conflicts
            ->mapWithKeys(fn (Reservation $conflict): array => [$conflict->id => $this->conflicts->blockingSummary($conflict, $viewer, $viewerCanManage)])
            ->all();
        $reservationsFor = fn (EquipmentItem $equipment): array => isset($indivisible[$equipment->id]) || isset($operationalBlockers[$equipment->id])
            ? []
            : array_values(array_intersect_key($blockingSummaries, $conflicts
                ->filter(fn (Reservation $conflict): bool => $conflict->items->contains('equipment_item_id', $equipment->id))
                ->keyBy('id')
                ->all()));
        $unavailableReasons = $matchingEquipment
            ->reject(fn (EquipmentItem $equipment): bool => $availableIds->has($equipment->id)
                || isset($indivisible[$equipment->id])
                || ($blockerDetails[$equipment->id]['reason'] ?? 'maintenance') !== 'maintenance')
            ->mapWithKeys(fn (EquipmentItem $equipment): array => [$equipment->id => ['reason' => $reasonFor($equipment), 'reservations' => $reservationsFor($equipment)]])
            ->all();
        $resultEquipment = $freeMatchingEquipment
            ->take(self::EQUIPMENT_LIST_LIMIT)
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

        // A selected van's loadout leaves its blocked fitted items behind instead of becoming unavailable.
        $loadoutLeftOut = $this->loadouts->forPeriod($station, $selectedKits, $startsAt, $endsAt, $data['reservation_id']);
        $kitIsAvailable = fn (Kit $kit): bool => $kit->archived_at === null && $kit->equipmentItems->isNotEmpty()
            && $kit->equipmentItems->every(fn (EquipmentItem $equipment): bool => in_array($equipment->id, array_column($loadoutLeftOut[$kit->id] ?? [], 'equipment_item_id'), true)
                || (! isset($kitOperationalBlockers[$equipment->id]) && ! $blockedKitEquipmentIds->contains($equipment->id)));
        $resultKits = $kits->filter($kitIsAvailable)->map(fn (Kit $kit): array => $this->kitPayload($kit))->values();

        $selectedIds = $selectedEquipment->pluck('id')->flip();
        $unavailableEquipment = $selectedEquipment
            ->reject(fn (EquipmentItem $equipment): bool => $availableEquipment->contains('id', $equipment->id))
            ->map(function (EquipmentItem $equipment) use ($selectedIds, $availableEquipment, $reasonFor, $reservationsFor): array {
                $alternatives = $availableEquipment
                    ->where('equipment_category_id', $equipment->equipment_category_id)
                    ->reject(fn (EquipmentItem $alternative): bool => $selectedIds->has($alternative->id))
                    ->sortBy(fn (EquipmentItem $alternative): int => $this->groupKey($alternative) === $this->groupKey($equipment) ? 0 : 1)
                    ->take(3)
                    ->map(fn (EquipmentItem $alternative): array => $this->equipmentPayload($alternative))
                    ->values()
                    ->all();

                return [...$this->equipmentPayload($equipment), 'reason' => $reasonFor($equipment), 'reservations' => $reservationsFor($equipment), 'alternatives' => $alternatives];
            })
            ->values();
        $unavailableKits = $selectedKits->reject($kitIsAvailable)->map(fn (Kit $kit): array => [
            ...$this->kitPayload($kit),
            'reason' => $kit->archived_at !== null ? 'Ce kit est archivé.' : 'Un ou plusieurs éléments du kit sont indisponibles pour cette période.',
        ])->values();

        return [
            'equipment' => array_values($resultEquipment->all()),
            'equipment_groups' => $this->equipmentGroups($matchingEquipment->filter(fn (EquipmentItem $equipment): bool => $availableIds->has($equipment->id) || isset($unavailableReasons[$equipment->id]))->values(), $unavailableReasons),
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
     * its loadout kit, so a van is free when its chassis is and no fitted item is booked elsewhere. Fitted items
     * that are blocked (VehicleLoadoutAvailability) do not hold the van back: they are listed in
     * `left_out_fitted_items`, with a `warning`, and the van leaves without them.
     * `booked_by_production` tells that another reservation of the given production already holds the van.
     *
     * @return list<array{id: string, plate: string, name: string, asset_tag: string, image_url: string|null, seats: int|null, kit_id: string, kit_asset_tag: string, equipment_count: int, available: bool, reason: string|null, warning: string|null, left_out_fitted_items: list<LeftOutFittedItem>, booked_by_production: bool}>
     */
    private function vehicles(Station $station, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $reservationId, ?string $productionId): array
    {
        $vehicles = $station->vehicles()
            ->whereNull('archived_at')
            ->whereHas('kit', fn (Builder $query) => $query->whereNull('archived_at'))
            ->with(['equipmentItem.attachments', 'kit.equipmentItems', 'kit.vehicle:id,kit_id,equipment_item_id,plate'])
            ->get();

        if ($vehicles->isEmpty()) {
            return [];
        }

        $members = $vehicles->flatMap(fn (Vehicle $vehicle) => $vehicle->kit->equipmentItems ?? [])->unique('id')->values();
        $blockers = $this->operationalBlockers($station, $members, $startsAt);
        $conflicts = $this->conflicts->find($station, $members->pluck('id')->all(), $startsAt, $endsAt, $reservationId);
        $blockedIds = $conflicts->flatMap(fn (Reservation $conflict) => $conflict->items->pluck('equipment_item_id'))->unique()->values();
        $leftOutByKit = $this->loadouts->forPeriod($station, $vehicles->pluck('kit')->filter(), $startsAt, $endsAt, $reservationId, $conflicts);

        return array_values($vehicles
            ->sortBy(fn (Vehicle $vehicle): string => mb_strtolower($vehicle->equipmentItem->name.' '.$vehicle->plate))
            ->map(function (Vehicle $vehicle) use ($blockers, $conflicts, $blockedIds, $leftOutByKit, $productionId): array {
                $chassis = $vehicle->equipmentItem;
                /** @var Kit $kit */
                $kit = $vehicle->kit;
                $leftOut = $leftOutByKit[$kit->id] ?? [];
                $leftOutIds = array_column($leftOut, 'equipment_item_id');
                $chassisConflicts = $conflicts->filter(fn (Reservation $conflict): bool => $conflict->items->contains('equipment_item_id', $chassis->id));
                $bookedMember = $kit->equipmentItems->first(fn (EquipmentItem $item): bool => $item->id !== $chassis->id
                    && ! in_array($item->id, $leftOutIds, true)
                    && (isset($blockers[$item->id]) || $blockedIds->contains($item->id)));
                $reason = match (true) {
                    isset($blockers[$chassis->id]) => Str::ucfirst($blockers[$chassis->id]).'.',
                    $chassisConflicts->isNotEmpty() => 'Déjà réservé pour cette période.',
                    $bookedMember !== null => "Dotation incomplète : {$bookedMember->asset_tag} est réservé ailleurs.",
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
                    'warning' => $reason === null ? $this->loadouts->warning($leftOut) : null,
                    'left_out_fitted_items' => $reason === null ? $leftOut : [],
                    'booked_by_production' => $productionId !== null
                        && $chassisConflicts->contains(fn (Reservation $conflict): bool => $conflict->production_id === $productionId),
                ];
            })
            ->all());
    }

    /**
     * The equipment that cannot be booked for a period starting at the given moment, whatever its bookings
     * (see OperationalBlockers).
     *
     * @param  iterable<EquipmentItem>  $equipment
     * @return array<string, string> French reason (lowercase, without final period) keyed by equipment id
     */
    public function operationalBlockers(Station $station, iterable $equipment, CarbonInterface $startsAt): array
    {
        return array_map(
            fn (array $blocker): string => $blocker['label'],
            $this->blockers->forPeriodStartingAt($station, $equipment, $startsAt),
        );
    }

    /**
     * Why a unit cannot be booked for the period (French, with a final period): its indivisible kit, its
     * operational state, a loan that is still out, or the booked period it overlaps (period only: the
     * reservations themselves are told apart, see `search`).
     *
     * @param  array<string, array{kit_id: string, kit_asset_tag: string, kit_name: string, vehicle_id: string|null, vehicle_plate: string|null}>  $indivisible
     * @param  array<string, string>  $operationalBlockers
     * @param  iterable<Reservation>  $conflicts  As returned by ReservationConflictService::find (blocking lines only).
     */
    private function unavailabilityReason(Station $station, EquipmentItem $equipment, array $indivisible, array $operationalBlockers, iterable $conflicts, CarbonInterface $startsAt, CarbonInterface $endsAt): string
    {
        if (isset($indivisible[$equipment->id])) {
            return $this->memberships->reason($indivisible[$equipment->id]);
        }

        if (isset($operationalBlockers[$equipment->id])) {
            return Str::ucfirst($operationalBlockers[$equipment->id]).'.';
        }

        $blocking = collect($conflicts)->filter(fn (Reservation $conflict): bool => $conflict->items->contains('equipment_item_id', $equipment->id));
        $booked = $blocking->first(fn (Reservation $conflict): bool => $this->conflicts->bookedPeriodOverlaps($conflict, $startsAt, $endsAt));

        if ($booked instanceof Reservation) {
            $format = fn (CarbonInterface $moment): string => $moment->toImmutable()->setTimezone($station->timezone)->format('d.m.Y H:i');

            return "Déjà réservé du {$format($booked->starts_at)} au {$format($booked->ends_at)}.";
        }

        if ($blocking->isEmpty()) {
            return 'Indisponible pour cette période.';
        }

        $awaitingInspection = $blocking->contains(fn (Reservation $conflict): bool => $conflict->items->contains(
            fn (ReservationItem $line): bool => $line->equipment_item_id === $equipment->id && $line->status === ReservationItemStatus::ReturnReported,
        ));

        return $awaitingInspection ? 'Inspection du retour en attente.' : 'Actuellement sorti et pas encore retourné.';
    }

    /**
     * The equipment gathered by type, each with its free units in asset tag order: the booking form turns
     * a quantity into the first units of the list. `name` is what the unit names have in common
     * ("Caméra cinéma" for "Caméra cinéma 01" and "Caméra cinéma 05"), when they share a prefix.
     * `unavailable_items` holds the units of the type that cannot be booked for the period, with the reason and
     * the reservations that block them.
     *
     * @param  Collection<int, EquipmentItem>  $equipment  Free and unavailable units alike.
     * @param  array<string, array{reason: string, reservations: list<array<string, mixed>>}>  $unavailableReasons  Reason and blocking reservations keyed by the id of each unavailable unit.
     * @return list<array{key: string, category: string|null, name: string|null, manufacturer: string|null, model: string|null, image_url: string|null, available_count: int, items: list<array{id: string, asset_tag: string, name: string, image_url: string|null, category: string|null, location: string|null}>, unavailable_items: list<array{id: string, asset_tag: string, name: string, image_url: string|null, category: string|null, location: string|null, reason: string, reservations: list<array<string, mixed>>}>}>
     */
    private function equipmentGroups(Collection $equipment, array $unavailableReasons): array
    {
        return array_values($equipment
            ->groupBy(fn (EquipmentItem $item): string => $this->groupKey($item))
            ->map(function (Collection $units, string $key) use ($unavailableReasons): array {
                /** @var EquipmentItem $first */
                $first = $units->first();
                $payloads = $units
                    ->sortBy(fn (EquipmentItem $item): string => mb_strtolower($item->asset_tag), SORT_NATURAL)
                    ->map(fn (EquipmentItem $item): array => $this->equipmentPayload($item))
                    ->values();
                $items = array_values($payloads->reject(fn (array $item): bool => isset($unavailableReasons[$item['id']]))->all());
                $unavailableItems = array_values($payloads
                    ->filter(fn (array $item): bool => isset($unavailableReasons[$item['id']]))
                    ->map(fn (array $item): array => [...$item, ...$unavailableReasons[$item['id']]])
                    ->all());

                return [
                    'key' => $key,
                    'category' => $first->category?->name,
                    'name' => $this->commonName($units->pluck('name')->all()),
                    'manufacturer' => $this->filledText($first->manufacturer),
                    'model' => $this->filledText($first->model),
                    'image_url' => $payloads->pluck('image_url')->filter()->first(),
                    'available_count' => count($items),
                    'items' => $items,
                    'unavailable_items' => $unavailableItems,
                ];
            })
            ->sortBy(fn (array $group): string => mb_strtolower(implode(' ', [
                $group['category'] ?? '~',
                $group['name'] ?? '',
                $group['manufacturer'] ?? '',
                $group['model'] ?? '',
            ])), SORT_NATURAL)
            ->all());
    }

    /**
     * Units are the same type when they share their category, manufacturer and model; without either,
     * only units with the same name are.
     */
    private function groupKey(EquipmentItem $equipment): string
    {
        $manufacturer = $this->filledText($equipment->manufacturer);
        $model = $this->filledText($equipment->model);
        $identity = $manufacturer === null && $model === null
            ? ['name', $equipment->name]
            : ['model', $manufacturer ?? '', $model ?? ''];

        return md5(mb_strtolower(implode('|', [(string) $equipment->equipment_category_id, ...$identity])));
    }

    /**
     * What the names of the units of a type have in common, without the numbering that tells them apart.
     *
     * @param  array<int, string>  $names
     */
    private function commonName(array $names): ?string
    {
        $prefix = (string) array_shift($names);

        foreach ($names as $name) {
            $length = 0;
            $max = min(mb_strlen($prefix), mb_strlen($name));

            while ($length < $max && mb_strtolower(mb_substr($prefix, $length, 1)) === mb_strtolower(mb_substr($name, $length, 1))) {
                $length++;
            }

            $prefix = mb_substr($prefix, 0, $length);
        }

        $common = $names === [] ? trim($prefix) : (string) preg_replace('/[\s\d#°.\-–·]+$/u', '', $prefix);

        return mb_strlen($common) >= 3 ? $common : null;
    }

    private function filledText(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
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
