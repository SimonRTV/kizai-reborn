<?php

namespace App\Actions\Checkouts;

use App\Actions\Reservations\IndivisibleKitMembership;
use App\Actions\Reservations\ReservationConflictService;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\Station;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;

/**
 * Session-backed QR checkout cart (equipment items and kits of one station).
 *
 * Members of an indivisible kit (a van's fitted loadout, a flight-cased kit) only leave with their kit:
 * added on their own they are unavailable, and one unavailable member makes its whole indivisible kit unavailable.
 * A van is the exception: a fitted item that cannot leave now (VehicleLoadoutAvailability) is marked `left_out`
 * and stays at the depot while the van leaves; its chassis or a fitted item already out still holds the van back.
 */
class CheckoutCart
{
    private const SESSION_KEY = 'qr_checkout.cart';

    public function __construct(
        private ReservationConflictService $conflicts,
        private IndivisibleKitMembership $memberships,
        private VehicleLoadoutAvailability $loadouts,
    ) {}

    /**
     * @return array{station_id: int|null, equipment_item_ids: list<string>, kit_ids: list<string>}
     */
    public function contents(Request $request): array
    {
        $cart = $request->session()->get(self::SESSION_KEY, []);

        if (! is_array($cart)) {
            $cart = [];
        }

        $equipmentIds = is_array($cart['equipment_item_ids'] ?? null) ? $cart['equipment_item_ids'] : [];
        $kitIds = is_array($cart['kit_ids'] ?? null) ? $cart['kit_ids'] : [];

        return [
            'station_id' => isset($cart['station_id']) && is_numeric($cart['station_id']) ? (int) $cart['station_id'] : null,
            'equipment_item_ids' => $this->normalizeIds($equipmentIds),
            'kit_ids' => $this->normalizeIds($kitIds),
        ];
    }

    public function belongsToAnotherStation(Request $request, Station $station): bool
    {
        $stationId = $this->contents($request)['station_id'];

        return $stationId !== null && $stationId !== $station->id;
    }

    public function addEquipment(Request $request, EquipmentItem $equipmentItem): void
    {
        $this->add($request, $equipmentItem->station_id, 'equipment_item_ids', $equipmentItem->id);
    }

    public function addKit(Request $request, Kit $kit): void
    {
        $this->add($request, $kit->station_id, 'kit_ids', $kit->id);
    }

    public function removeEquipment(Request $request, EquipmentItem $equipmentItem): void
    {
        $this->remove($request, 'equipment_item_ids', $equipmentItem->id);
    }

    public function removeKit(Request $request, Kit $kit): void
    {
        $this->remove($request, 'kit_ids', $kit->id);
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    /**
     * Resolve the cart into reservable items for the given return date.
     *
     * Kit members win over directly added equipment; archived kits stay listed but their items are unavailable.
     * The fingerprint changes whenever the reviewed manifest (membership, availability, conflicts) changes.
     *
     * @param  array{station_id: int|null, equipment_item_ids: list<string>, kit_ids: list<string>}  $cart
     * @return array{station_id: int, sources: array<int, array<string, mixed>>, items: array<int, array<string, mixed>>, item_ids: array<int, string>, available_item_ids: array<int, string>, available_count: int, fingerprint: string}
     */
    public function snapshot(Station $station, array $cart, CarbonInterface $endsAt): array
    {
        $directEquipment = $station->equipmentItems()
            ->whereIn('id', $cart['equipment_item_ids'])
            ->with(['category:id,name', 'currentLocation:id,name', 'attachments'])
            ->orderBy('asset_tag')
            ->get();
        $kits = $station->kits()
            ->whereIn('id', $cart['kit_ids'])
            ->with([
                'attachments',
                'vehicle:id,kit_id,equipment_item_id,plate',
                'equipmentItems' => fn ($query) => $query
                    ->with(['category:id,name', 'currentLocation:id,name', 'attachments'])
                    ->orderBy('asset_tag'),
            ])
            ->orderBy('asset_tag')
            ->get();

        /** @var array<string, array{equipment: EquipmentItem, source_kit: Kit|null}> $selection */
        $selection = [];

        foreach ($directEquipment as $equipmentItem) {
            $selection[$equipmentItem->id] = ['equipment' => $equipmentItem, 'source_kit' => null];
        }

        foreach ($kits as $kit) {
            foreach ($kit->equipmentItems as $equipmentItem) {
                $selection[$equipmentItem->id] = ['equipment' => $equipmentItem, 'source_kit' => $kit];
            }
        }

        ksort($selection);
        $equipmentIds = array_map(fn (int|string $id): string => (string) $id, array_keys($selection));
        $startsAt = now();
        $conflicts = $equipmentIds === [] || $endsAt->lessThanOrEqualTo($startsAt)
            ? collect()
            : $this->conflicts->find($station, $equipmentIds, $startsAt, $endsAt);

        /** @var array<string, list<Reservation>> $conflictsByEquipment */
        $conflictsByEquipment = [];

        foreach ($conflicts as $conflict) {
            foreach ($conflict->items as $reservationItem) {
                $conflictsByEquipment[$reservationItem->equipment_item_id][] = $conflict;
            }
        }

        $memberships = $this->memberships->forEquipment($station, array_values(array_map(
            fn (array $line): string => $line['equipment']->id,
            array_filter($selection, fn (array $line): bool => $line['source_kit'] === null),
        )));
        $archivedChassis = $this->memberships->archivedVehicleChassis($station, $equipmentIds);
        $leftOutByKit = $this->loadouts->blockedNowByKit($station, $kits->whereNull('archived_at'));
        $items = collect($selection)->map(function (array $line) use ($conflictsByEquipment, $memberships, $archivedChassis, $leftOutByKit): array {
            $equipmentItem = $line['equipment'];
            $sourceKit = $line['source_kit'];
            $leftOut = $sourceKit === null
                ? null
                : collect($leftOutByKit[$sourceKit->id] ?? [])->firstWhere('equipment_item_id', $equipmentItem->id);

            // Like a booking (VehicleLoadoutAvailability::forPeriod): an item only waiting for an inspection while
            // another booking holds it is a conflict that keeps the van back, not an item the van leaves without.
            if ($leftOut !== null && $leftOut['reason'] === 'pending_inspection' && ($conflictsByEquipment[$equipmentItem->id] ?? []) !== []) {
                $leftOut = null;
            }
            $reason = match (true) {
                $sourceKit === null && isset($memberships[$equipmentItem->id]) => $this->memberships->reason($memberships[$equipmentItem->id]),
                isset($archivedChassis[$equipmentItem->id]) => "Le véhicule {$archivedChassis[$equipmentItem->id]} est archivé.",
                $leftOut !== null => 'Reste au dépôt : '.$leftOut['reason_label'].' — le véhicule part sans.',
                default => $this->unavailableReason($equipmentItem, $sourceKit, $conflictsByEquipment[$equipmentItem->id] ?? []),
            };

            return [
                'id' => $equipmentItem->id,
                'asset_tag' => $equipmentItem->asset_tag,
                'name' => $equipmentItem->name,
                'image_url' => $equipmentItem->image_url,
                'thumbnail_url' => $equipmentItem->thumbnail_url,
                'condition' => $equipmentItem->condition->value,
                'lifecycle_status' => $equipmentItem->lifecycle_status->value,
                'custody_status' => $equipmentItem->custody_status->value,
                'category' => $equipmentItem->category?->only(['id', 'name']),
                'current_location' => $equipmentItem->currentLocation?->only(['id', 'name']),
                'source_kit' => $sourceKit?->only(['id', 'asset_tag', 'name']),
                'available' => $reason === null,
                'unavailable_reason' => $reason,
                'left_out' => $leftOut !== null,
            ];
        })->values();
        $items = collect($this->withIncompleteIndivisibleKits($items->all(), $kits));

        $fingerprintData = [
            'station_id' => $station->id,
            'equipment_item_ids' => collect($cart['equipment_item_ids'])->sort()->values()->all(),
            'kit_ids' => collect($cart['kit_ids'])->sort()->values()->all(),
            'kits' => $kits->map(fn (Kit $kit): array => [
                'id' => $kit->id,
                'updated_at' => $kit->updated_at?->toISOString(),
                'archived_at' => $kit->archived_at?->toISOString(),
                'equipment_item_ids' => $kit->equipmentItems->pluck('id')->sort()->values()->all(),
            ])->sortBy('id')->values()->all(),
            'items' => $items->map(fn (array $item): array => [
                'id' => $item['id'],
                'condition' => $item['condition'],
                'lifecycle_status' => $item['lifecycle_status'],
                'custody_status' => $item['custody_status'],
                'available' => $item['available'],
                'unavailable_reason' => $item['unavailable_reason'],
                'left_out' => $item['left_out'],
            ])->all(),
            'conflicts' => $conflicts->map(fn (Reservation $reservation): array => [
                'id' => $reservation->id,
                'status' => $reservation->status->value,
                'equipment_item_ids' => $reservation->items->pluck('equipment_item_id')->sort()->values()->all(),
            ])->sortBy('id')->values()->all(),
        ];

        $availableItems = $items->where('available', true);

        return [
            'station_id' => $station->id,
            'sources' => [
                ...$directEquipment->map(fn (EquipmentItem $equipmentItem): array => [
                    'type' => 'equipment',
                    'id' => $equipmentItem->id,
                    'asset_tag' => $equipmentItem->asset_tag,
                    'name' => $equipmentItem->name,
                    'image_url' => $equipmentItem->image_url,
                    'thumbnail_url' => $equipmentItem->thumbnail_url,
                    'item_count' => 1,
                ])->all(),
                ...$kits->map(fn (Kit $kit): array => [
                    'type' => 'kit',
                    'id' => $kit->id,
                    'asset_tag' => $kit->asset_tag,
                    'name' => $kit->name,
                    'image_url' => $kit->image_url,
                    'thumbnail_url' => $kit->thumbnail_url,
                    'item_count' => $kit->equipmentItems->count(),
                ])->all(),
            ],
            'items' => $items->all(),
            'item_ids' => $equipmentIds,
            'available_item_ids' => $availableItems->pluck('id')->values()->all(),
            'available_count' => $availableItems->count(),
            'fingerprint' => hash('sha256', json_encode($fingerprintData, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Cart state used by catalog lists (P2 `equipment.index`, `kits.index`).
     *
     * Ids are emptied when the cart belongs to another station (the UI then asks before replacing it).
     *
     * @return array{equipment_item_ids: list<string>, kit_ids: list<string>, requires_replacement: bool}
     */
    public function summaryFor(Request $request, Station $station): array
    {
        $cart = $this->contents($request);
        $requiresReplacement = $cart['station_id'] !== null && $cart['station_id'] !== $station->id;

        return [
            'equipment_item_ids' => $requiresReplacement ? [] : $cart['equipment_item_ids'],
            'kit_ids' => $requiresReplacement ? [] : $cart['kit_ids'],
            'requires_replacement' => $requiresReplacement,
        ];
    }

    /**
     * Ids of the indivisible kits of the cart that cannot leave whole (one of their members is unavailable).
     * A van's fitted item left at the depot (`left_out`) does not hold its van back.
     *
     * @param  array{items: array<int, array<string, mixed>>}  $snapshot
     * @return list<string>
     */
    public function incompleteIndivisibleKitIds(array $snapshot, Station $station): array
    {
        $kitIds = collect($snapshot['items'])
            ->reject(fn (array $item): bool => (bool) $item['available'] || (bool) ($item['left_out'] ?? false))
            ->pluck('source_kit.id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $kitIds === []
            ? []
            : array_values($station->kits()->whereIn('id', $kitIds)->where('is_indivisible', true)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * Mark every member of an indivisible kit unavailable as soon as one of its members is.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  EloquentCollection<int, Kit>  $kits
     * @return array<int, array<string, mixed>>
     */
    private function withIncompleteIndivisibleKits(array $items, EloquentCollection $kits): array
    {
        $items = collect($items);
        $incomplete = [];

        foreach ($kits->where('is_indivisible', true) as $kit) {
            $blocking = $items->first(fn (array $item): bool => ($item['source_kit']['id'] ?? null) === $kit->id && ! $item['available'] && ! $item['left_out']);

            if ($blocking !== null) {
                $incomplete[$kit->id] = $blocking['asset_tag'];
            }
        }

        if ($incomplete === []) {
            return $items->all();
        }

        return $items->map(function (array $item) use ($incomplete): array {
            $kitId = $item['source_kit']['id'] ?? null;

            if ($item['available'] && $kitId !== null && isset($incomplete[$kitId])) {
                $item['available'] = false;
                $item['unavailable_reason'] = "Kit indivisible incomplet : {$incomplete[$kitId]} est indisponible.";
            }

            return $item;
        })->all();
    }

    /** @param  list<Reservation>  $conflicts */
    private function unavailableReason(EquipmentItem $equipmentItem, ?Kit $sourceKit, array $conflicts): ?string
    {
        if ($sourceKit?->archived_at !== null) {
            return 'Ce kit est archivé.';
        }

        if ($equipmentItem->lifecycle_status !== EquipmentLifecycleStatus::Active) {
            return match ($equipmentItem->lifecycle_status) {
                EquipmentLifecycleStatus::Maintenance => 'En maintenance.',
                EquipmentLifecycleStatus::Missing => 'Signalé comme manquant.',
                EquipmentLifecycleStatus::Retired => 'Retiré du service.',
            };
        }

        if ($equipmentItem->custody_status !== EquipmentCustodyStatus::Available) {
            return $equipmentItem->custody_status === EquipmentCustodyStatus::PendingInspection
                ? 'Inspection du retour en attente.'
                : 'Déjà sorti.';
        }

        if ($conflicts !== []) {
            return 'Réservé pendant cette période de sortie.';
        }

        return null;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_map(
            fn (mixed $id): string => is_scalar($id) ? (string) $id : '',
            $ids,
        )));
    }

    /**
     * @param  'equipment_item_ids'|'kit_ids'  $key
     */
    private function add(Request $request, int $stationId, string $key, string $id): void
    {
        $cart = $this->contents($request);
        $cart['station_id'] = $stationId;
        $cart[$key] = array_values(array_unique([...$cart[$key], $id]));

        $request->session()->put(self::SESSION_KEY, $cart);
    }

    /**
     * @param  'equipment_item_ids'|'kit_ids'  $key
     */
    private function remove(Request $request, string $key, string $id): void
    {
        $cart = $this->contents($request);
        $cart[$key] = array_values(array_filter($cart[$key], fn (string $candidate): bool => $candidate !== $id));

        if ($cart['equipment_item_ids'] === [] && $cart['kit_ids'] === []) {
            $this->clear($request);

            return;
        }

        $request->session()->put(self::SESSION_KEY, $cart);
    }
}
