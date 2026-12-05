<?php

namespace App\Actions\Vehicles;

use App\Actions\Reservations\OperationalBlockers;
use App\Actions\Reservations\ReservationConflictService;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The one rule telling which fitted items a van leaves without.
 *
 * Booking a van books its loadout kit, which is indivisible: it is booked, handed over and returned whole.
 * One exception, for vans only (flight cases and other indivisible kits stay all-or-none): a FITTED item
 * (any member but the chassis) that is blocked does not keep the van at the depot, the van leaves without it.
 *
 * - For a period (search, booking, approval), a fitted item is blocked when it has an operational blocker
 *   (OperationalBlockers: in maintenance without being expected back before the start, missing, retired),
 *   even when another booking wants it too, or when it is only held by a return still waiting for its inspection.
 *   A booking conflict on any member that does travel, or any blocker on the chassis, still makes the whole van
 *   unavailable (a conflict through the usual override).
 * - Now (fleet board, kits list, QR cart, handover), a fitted item is blocked when it is physically unable to
 *   leave: not active (maintenance, missing, retired) or waiting for the inspection of its return.
 *
 * What is told about a left-out item is safe for every member who can see the reservation or the van: the asset
 * tag, the name, a generic reason and the expected return date, never the issue itself (description, vendor, cost).
 *
 * @phpstan-type LeftOutFittedItem array{equipment_item_id: string, asset_tag: string, name: string, reason: string, reason_label: string, expected_back_on: string|null, vehicle_plate: string|null}
 */
class VehicleLoadoutAvailability
{
    /** Generic reason labels, safe to show to every member. */
    public const REASON_LABELS = [
        'maintenance' => 'en maintenance',
        'missing' => 'manquant',
        'retired' => 'hors service',
        'pending_inspection' => 'en attente d’inspection',
    ];

    /** Ledger payload key listing the fitted items a booking leaves out. */
    public const PAYLOAD_KEY = 'left_out_fitted_items';

    public function __construct(
        private OperationalBlockers $blockers,
        private ReservationConflictService $conflicts,
    ) {}

    /**
     * The fitted items each van loadout kit leaves out for a period. Kits that are not a van's loadout are ignored.
     *
     * @param  iterable<Kit>  $kits  With `equipmentItems` and `vehicle` loaded.
     * @param  EloquentCollection<int, Reservation>|null  $conflicts  The conflicts of the members for the period, when already known.
     * @return array<string, list<LeftOutFittedItem>> Keyed by kit id; kits leaving nothing out are omitted.
     */
    public function forPeriod(Station $station, iterable $kits, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $exceptReservationId = null, ?EloquentCollection $conflicts = null): array
    {
        $fittedByKit = $this->fittedMembersByKit($kits);
        $leftOut = $this->classify(
            $station,
            collect($fittedByKit)->flatMap(fn (array $entry) => $entry['items'])->unique('id')->values(),
            $startsAt,
            $endsAt,
            $exceptReservationId,
            $conflicts,
        );

        return $this->groupByKit($fittedByKit, $leftOut);
    }

    /**
     * The fitted items each van loadout kit leaves without if it left now. Kits that are not a van's loadout, and vans
     * whose chassis cannot leave now (not active, or not available at the depot), are ignored.
     *
     * @param  iterable<Kit>  $kits  With `equipmentItems` and `vehicle` loaded.
     * @return array<string, list<LeftOutFittedItem>> Keyed by kit id; kits leaving nothing out are omitted.
     */
    public function blockedNowByKit(Station $station, iterable $kits): array
    {
        // A van whose chassis cannot leave now (out, waiting for its inspection, maintenance…) leaves without nothing.
        $fittedByKit = $this->fittedMembersByKit(collect($kits)->filter(function (Kit $kit): bool {
            $chassis = $kit->equipmentItems->firstWhere('id', $kit->vehicle?->equipment_item_id);

            return $chassis instanceof EquipmentItem
                && $chassis->lifecycle_status === EquipmentLifecycleStatus::Active
                && $chassis->custody_status === EquipmentCustodyStatus::Available;
        }));
        $blocked = $this->blockedNow(
            $station,
            collect($fittedByKit)->flatMap(fn (array $entry) => $entry['items'])->unique('id')->values(),
        );

        return $this->groupByKit($fittedByKit, $blocked);
    }

    /**
     * Reserved fitted lines of the reservation whose item is blocked for the booked period: kept on the booking
     * (the item may come back in time) but they neither hold back the approval nor the van.
     *
     * @param  Reservation  $reservation  With `items.equipmentItem` loaded.
     * @return array<string, LeftOutFittedItem> Keyed by equipment id.
     */
    public function blockedFittedLines(Reservation $reservation): array
    {
        ['lines' => $fitted, 'plates' => $plates] = $this->fittedLines($reservation);
        $fitted = $fitted->filter(fn (ReservationItem $line): bool => $line->status === ReservationItemStatus::Reserved);

        if ($fitted->isEmpty()) {
            return [];
        }

        return $this->classify(
            $reservation->station,
            $fitted->map(fn (ReservationItem $line): EquipmentItem => $line->equipmentItem)->values(),
            $reservation->starts_at,
            $reservation->ends_at,
            $reservation->id,
            plates: $plates,
        );
    }

    /**
     * Reserved fitted lines that stay at the depot during this handover: their van leaves now (another of its lines
     * is handed over) and their item cannot leave. They are recorded as not issued instead of holding the van back.
     *
     * @param  Reservation  $reservation  With `station` and `items.equipmentItem` loaded.
     * @param  array<int, int>  $submittedLineIds
     * @return array<int, LeftOutFittedItem> Keyed by reservation line id.
     */
    public function linesLeftBehindAtHandover(Reservation $reservation, array $submittedLineIds): array
    {
        ['lines' => $fitted, 'plates' => $plates] = $this->fittedLines($reservation);
        $fitted = $fitted->filter(fn (ReservationItem $line): bool => $line->status === ReservationItemStatus::Reserved);

        if ($fitted->isEmpty()) {
            return [];
        }

        $blocked = $this->blockedNow(
            $reservation->station,
            $fitted->map(fn (ReservationItem $line): EquipmentItem => $line->equipmentItem)->values(),
            $plates,
        );
        $movingKitIds = $reservation->items
            ->filter(fn (ReservationItem $line): bool => $line->status === ReservationItemStatus::Reserved
                && $line->source_kit_id !== null
                && in_array($line->id, $submittedLineIds, true)
                && ! isset($blocked[$line->equipment_item_id]))
            ->pluck('source_kit_id')
            ->unique()
            ->all();

        return $fitted
            ->filter(fn (ReservationItem $line): bool => isset($blocked[$line->equipment_item_id]) && in_array($line->source_kit_id, $movingKitIds, true))
            ->mapWithKeys(fn (ReservationItem $line): array => [$line->id => $blocked[$line->equipment_item_id]])
            ->all();
    }

    /**
     * What the van(s) of a reservation leave (or left) without; nothing once it is rejected or cancelled.
     *
     * Before the departure: the fitted items its last save left out of the booking that are still blocked for the
     * booked period (with their current reason; those available again are given by `availableAgain`), its reserved
     * fitted lines blocked for the booked period, and, when it starts within a day, its reserved fitted lines that
     * could not leave now (what the handover would leave at the depot).
     * Once handed over: what its last save left out and the fitted lines left at the depot at a handover, as recorded
     * in the ledger.
     *
     * @return list<LeftOutFittedItem>
     */
    public function forReservation(Reservation $reservation): array
    {
        if (in_array($reservation->status, [ReservationStatus::Rejected, ReservationStatus::Cancelled], true)) {
            return [];
        }

        $reservation->loadMissing(['station', 'items.equipmentItem']);
        $entries = $reservation->ledgerEntries()
            ->whereIn('event_type', [LedgerEventType::ReservationCreated->value, LedgerEventType::ReservationUpdated->value, LedgerEventType::EquipmentUpdated->value])
            ->orderBy('sequence')
            ->get(['id', 'sequence', 'event_type', 'payload']);
        $lastSave = $entries->last(fn (LedgerEntry $entry): bool => $entry->event_type !== LedgerEventType::EquipmentUpdated);

        if (! $this->isBeforeDeparture($reservation)) {
            return $this->sorted($this->recordedLeftOut($reservation, $entries
                ->filter(fn (LedgerEntry $entry): bool => $entry->event_type === LedgerEventType::EquipmentUpdated || $entry->is($lastSave))));
        }

        $saved = $this->recheckSavedLeftOut($reservation, $this->recordedLeftOut($reservation, $entries->filter(fn (LedgerEntry $entry): bool => $entry->is($lastSave))));
        $leftBehindNow = $reservation->starts_at <= now()->addDay()
            ? collect($this->linesLeftBehindAtHandover($reservation, $reservation->items->where('status', ReservationItemStatus::Reserved)->pluck('id')->all()))
                ->keyBy('equipment_item_id')
                ->all()
            : [];

        return $this->sorted([...$saved['left_out'], ...$this->blockedFittedLines($reservation), ...$leftBehindNow]);
    }

    /**
     * Fitted items the last save of a reservation not handed over yet left out, that could now travel with their van
     * for the booked period (neither blocked nor booked elsewhere): saving the reservation again, or approving it,
     * books them again.
     *
     * @return list<array{equipment_item_id: string, asset_tag: string, name: string, vehicle_plate: string|null, kit_id: string, kit_name: string}>
     */
    public function availableAgain(Reservation $reservation): array
    {
        if (! $this->isBeforeDeparture($reservation)) {
            return [];
        }

        $reservation->loadMissing(['station', 'items.equipmentItem']);
        $lastSave = $reservation->ledgerEntries()
            ->whereIn('event_type', [LedgerEventType::ReservationCreated->value, LedgerEventType::ReservationUpdated->value])
            ->latest('sequence')
            ->first(['id', 'sequence', 'event_type', 'payload']);

        if ($lastSave === null) {
            return [];
        }

        return $this->recheckSavedLeftOut($reservation, $this->recordedLeftOut($reservation, collect([$lastSave])))['available_again'];
    }

    /**
     * « CR1-004 Caméra HDC-3500 en maintenance (retour prévu le 12.12.2026) »
     *
     * @param  LeftOutFittedItem  $item
     */
    public function describe(array $item): string
    {
        return "{$item['asset_tag']} {$item['name']} {$item['reason_label']}".$this->expectedBack($item);
    }

    /**
     * « Dotation incomplète : … — le véhicule partira sans. » (null when nothing is left out)
     *
     * @param  list<LeftOutFittedItem>  $items
     */
    public function warning(array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        return 'Dotation incomplète : '.implode(', ', array_map($this->describe(...), $items)).' — le véhicule partira sans.';
    }

    /**
     * « Le véhicule VD 100 part sans : … . » (« est parti sans » once it has left), one sentence per van (null when
     * nothing is left out).
     *
     * @param  list<LeftOutFittedItem>  $items
     */
    public function note(array $items, bool $departed = false): ?string
    {
        if ($items === []) {
            return null;
        }

        return collect($items)
            ->groupBy(fn (array $item): string => $item['vehicle_plate'] ?? '')
            ->map(fn (Collection $vanItems, string $plate): string => ($plate === '' ? 'Le véhicule' : "Le véhicule {$plate}")
                .($departed ? ' est parti sans : ' : ' part sans : ').$vanItems->map(fn (array $item): string => $this->describe($item))->implode(', ').'.')
            ->implode(' ');
    }

    /**
     * « en maintenance (retour prévu le 12.12.2026) »
     *
     * @param  LeftOutFittedItem  $item
     */
    public function reasonLabel(array $item): string
    {
        return $item['reason_label'].$this->expectedBack($item);
    }

    /**
     * Reason recorded on a fitted line left at the depot at the handover.
     *
     * @param  LeftOutFittedItem  $item
     */
    public function notIssuedReason(array $item): string
    {
        return 'Laissé au dépôt, le véhicule part sans : '.$this->reasonLabel($item).'.';
    }

    private function isBeforeDeparture(Reservation $reservation): bool
    {
        return in_array($reservation->status, [ReservationStatus::Draft, ReservationStatus::Requested, ReservationStatus::Approved], true);
    }

    /**
     * The left-out fitted items recorded in the payload of the given ledger entries, but those the reservation books.
     *
     * @param  Collection<int, LedgerEntry>|EloquentCollection<int, LedgerEntry>  $entries
     * @return array<string, LeftOutFittedItem> Keyed by equipment id.
     */
    private function recordedLeftOut(Reservation $reservation, Collection|EloquentCollection $entries): array
    {
        $bookedEquipmentIds = $reservation->items
            ->reject(fn (ReservationItem $line): bool => $line->status === ReservationItemStatus::NotIssued)
            ->pluck('equipment_item_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return $entries
            ->flatMap(fn (LedgerEntry $entry): array => is_array($entry->payload[self::PAYLOAD_KEY] ?? null) ? $entry->payload[self::PAYLOAD_KEY] : [])
            ->filter(fn (mixed $item): bool => is_array($item) && isset($item['equipment_item_id']) && ! in_array((string) $item['equipment_item_id'], $bookedEquipmentIds, true))
            ->map(fn (array $item): array => $this->fromPayload($item))
            ->keyBy('equipment_item_id')
            ->all();
    }

    /**
     * Check again, for the booked period, the fitted items a save left out that are still fitted in a van the
     * reservation books: those still blocked (with their current reason), and those that could travel again.
     *
     * @param  array<string, LeftOutFittedItem>  $recorded
     * @return array{left_out: array<string, LeftOutFittedItem>, available_again: list<array{equipment_item_id: string, asset_tag: string, name: string, vehicle_plate: string|null, kit_id: string, kit_name: string}>}
     */
    private function recheckSavedLeftOut(Reservation $reservation, array $recorded): array
    {
        $kitIds = $reservation->items->pluck('source_kit_id')->filter()->unique()->values()->all();

        if ($recorded === [] || $kitIds === []) {
            return ['left_out' => [], 'available_again' => []];
        }

        $kits = Kit::query()
            ->where('station_id', $reservation->station_id)
            ->whereIn('id', $kitIds)
            ->whereHas('vehicle')
            ->with(['vehicle:id,kit_id,equipment_item_id,plate', 'equipmentItems' => fn ($query) => $query->whereIn('equipment_items.id', array_map(strval(...), array_keys($recorded)))])
            ->get();
        /** @var array<string, array{item: EquipmentItem, kit: Kit}> $fitted */
        $fitted = [];

        foreach ($kits as $kit) {
            foreach ($kit->equipmentItems as $item) {
                if ($item->id !== $kit->vehicle?->equipment_item_id) {
                    $fitted[(string) $item->id] = ['item' => $item, 'kit' => $kit];
                }
            }
        }

        if ($fitted === []) {
            return ['left_out' => [], 'available_again' => []];
        }

        $items = collect($fitted)->map(fn (array $entry): EquipmentItem => $entry['item'])->values();
        $leftOut = $this->classify(
            $reservation->station,
            $items,
            $reservation->starts_at,
            $reservation->ends_at,
            $reservation->id,
            plates: collect($fitted)->map(fn (array $entry): ?string => $entry['kit']->vehicle?->plate)->all(),
        );
        $conflictedIds = $this->conflicts
            ->find($reservation->station, array_keys(array_diff_key($fitted, $leftOut)), $reservation->starts_at, $reservation->ends_at, $reservation->id)
            ->flatMap(fn (Reservation $conflict) => $conflict->items->pluck('equipment_item_id'))
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return [
            'left_out' => $leftOut,
            'available_again' => array_values(collect($fitted)
                ->reject(fn (array $entry, string $id): bool => isset($leftOut[$id]) || in_array($id, $conflictedIds, true))
                ->map(fn (array $entry, string $id): array => [
                    'equipment_item_id' => $id,
                    'asset_tag' => $entry['item']->asset_tag,
                    'name' => $entry['item']->name,
                    'vehicle_plate' => $entry['kit']->vehicle?->plate,
                    'kit_id' => (string) $entry['kit']->id,
                    'kit_name' => $entry['kit']->name,
                ])
                ->sortBy(fn (array $item): string => ($item['vehicle_plate'] ?? '').' '.$item['asset_tag'])
                ->values()
                ->all()),
        ];
    }

    /**
     * The fitted items (members but the chassis) of each van loadout kit, with the van's plate.
     *
     * @param  iterable<Kit>  $kits
     * @return array<string, array{plate: string, items: Collection<int, EquipmentItem>}>
     */
    private function fittedMembersByKit(iterable $kits): array
    {
        $fitted = [];

        foreach ($kits as $kit) {
            $vehicle = $kit->vehicle;

            if (! $vehicle instanceof Vehicle) {
                continue;
            }

            $fitted[(string) $kit->id] = [
                'plate' => $vehicle->plate,
                'items' => $kit->equipmentItems
                    ->reject(fn (EquipmentItem $item): bool => $item->id === $vehicle->equipment_item_id)
                    ->values()
                    ->toBase(),
            ];
        }

        return $fitted;
    }

    /**
     * @param  array<string, array{plate: string, items: Collection<int, EquipmentItem>}>  $fittedByKit
     * @param  array<string, LeftOutFittedItem>  $leftOut
     * @return array<string, list<LeftOutFittedItem>>
     */
    private function groupByKit(array $fittedByKit, array $leftOut): array
    {
        $byKit = [];

        foreach ($fittedByKit as $kitId => $entry) {
            $items = $entry['items']
                ->filter(fn (EquipmentItem $item): bool => isset($leftOut[$item->id]))
                ->map(fn (EquipmentItem $item): array => [...$leftOut[$item->id], 'vehicle_plate' => $entry['plate']])
                ->values()
                ->all();

            if ($items !== []) {
                $byKit[(string) $kitId] = $this->sorted($items);
            }
        }

        return $byKit;
    }

    /**
     * The lines of the reservation booked through a van's loadout kit that are not its chassis, with the plate
     * of the van of each of their items.
     *
     * @return array{lines: Collection<int, ReservationItem>, plates: array<string, string>}
     */
    private function fittedLines(Reservation $reservation): array
    {
        $kitIds = $reservation->items->pluck('source_kit_id')->filter()->unique()->values()->all();

        if ($kitIds === []) {
            return ['lines' => collect(), 'plates' => []];
        }

        $vehicles = Vehicle::query()
            ->where('station_id', $reservation->station_id)
            ->whereIn('kit_id', $kitIds)
            ->get(['id', 'kit_id', 'equipment_item_id', 'plate'])
            ->keyBy('kit_id');

        $lines = $reservation->items
            ->filter(function (ReservationItem $line) use ($vehicles): bool {
                $vehicle = $vehicles->get((string) $line->source_kit_id);

                return $vehicle instanceof Vehicle && $line->equipment_item_id !== $vehicle->equipment_item_id;
            })
            ->values()
            ->toBase();

        return [
            'lines' => $lines,
            'plates' => $lines->mapWithKeys(fn (ReservationItem $line): array => [
                (string) $line->equipment_item_id => (string) $vehicles->get((string) $line->source_kit_id)?->plate,
            ])->all(),
        ];
    }

    /**
     * Fitted items blocked for the period: an operational blocker (whatever their bookings), or only a return
     * waiting for its inspection and no other booking conflict (a conflict keeps the whole van at the depot instead).
     *
     * @param  Collection<int, EquipmentItem>  $fitted
     * @param  EloquentCollection<int, Reservation>|null  $conflicts
     * @param  array<string, string|null>  $plates  Plate of the van of each item, when not set on the item.
     * @return array<string, LeftOutFittedItem> Keyed by equipment id.
     */
    private function classify(Station $station, Collection $fitted, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $exceptReservationId, ?EloquentCollection $conflicts = null, array $plates = []): array
    {
        if ($fitted->isEmpty()) {
            return [];
        }

        $ids = $fitted->map(fn (EquipmentItem $item): string => (string) $item->id)->all();
        $blockers = $this->blockers->forPeriodStartingAt($station, $fitted, $startsAt);
        $conflicts ??= $this->conflicts->find($station, $ids, $startsAt, $endsAt, $exceptReservationId);
        $conflicted = [];
        $awaitingInspection = [];

        foreach ($conflicts as $conflict) {
            $overlaps = $this->conflicts->bookedPeriodOverlaps($conflict, $startsAt, $endsAt);

            foreach ($conflict->items as $line) {
                if (! $overlaps && $line->status === ReservationItemStatus::ReturnReported) {
                    $awaitingInspection[$line->equipment_item_id] = true;
                } else {
                    $conflicted[$line->equipment_item_id] = true;
                }
            }
        }

        $leftOut = [];

        foreach ($fitted as $item) {
            $blocker = $blockers[$item->id] ?? null;

            // An item that cannot be booked for the period stays at the depot even when another booking also wants
            // it: the conflicts of the chassis and of the members that do travel go through the usual override.
            if ($blocker !== null) {
                $reason = match ($blocker['reason']) {
                    'maintenance' => 'maintenance',
                    'missing' => 'missing',
                    default => 'retired',
                };
                $leftOut[$item->id] = $this->leftOutItem($item, $reason, $blocker['expected_back_on'], $plates[$item->id] ?? null);
            } elseif (isset($awaitingInspection[$item->id]) && ! isset($conflicted[$item->id])) {
                $leftOut[$item->id] = $this->leftOutItem($item, 'pending_inspection', null, $plates[$item->id] ?? null);
            }
        }

        return $leftOut;
    }

    /**
     * Fitted items physically unable to leave now: not active, or waiting for the inspection of their return.
     *
     * @param  Collection<int, EquipmentItem>  $fitted
     * @param  array<string, string|null>  $plates  Plate of the van of each item, when not set on the item.
     * @return array<string, LeftOutFittedItem> Keyed by equipment id.
     */
    private function blockedNow(Station $station, Collection $fitted, array $plates = []): array
    {
        $expectedBackOn = $this->blockers->expectedBackOn(
            $station,
            $fitted->filter(fn (EquipmentItem $item): bool => $item->lifecycle_status === EquipmentLifecycleStatus::Maintenance)
                ->map(fn (EquipmentItem $item): string => (string) $item->id)
                ->values()
                ->all(),
        );
        $blocked = [];

        foreach ($fitted as $item) {
            $reason = match (true) {
                $item->lifecycle_status === EquipmentLifecycleStatus::Maintenance => 'maintenance',
                $item->lifecycle_status === EquipmentLifecycleStatus::Missing => 'missing',
                $item->lifecycle_status === EquipmentLifecycleStatus::Retired => 'retired',
                $item->custody_status === EquipmentCustodyStatus::PendingInspection => 'pending_inspection',
                default => null,
            };

            if ($reason !== null) {
                $blocked[$item->id] = $this->leftOutItem(
                    $item,
                    $reason,
                    $reason === 'maintenance' ? ($expectedBackOn[$item->id] ?? null) : null,
                    $plates[$item->id] ?? null,
                );
            }
        }

        return $blocked;
    }

    /**
     * @return LeftOutFittedItem
     */
    private function leftOutItem(EquipmentItem $item, string $reason, ?CarbonInterface $expectedBackOn, ?string $plate): array
    {
        return [
            'equipment_item_id' => (string) $item->id,
            'asset_tag' => $item->asset_tag,
            'name' => $item->name,
            'reason' => $reason,
            'reason_label' => self::REASON_LABELS[$reason],
            'expected_back_on' => $expectedBackOn?->toDateString(),
            'vehicle_plate' => $plate,
        ];
    }

    /**
     * A left-out item read back from a ledger payload (only its safe keys).
     *
     * @param  array<mixed>  $item
     * @return LeftOutFittedItem
     */
    private function fromPayload(array $item): array
    {
        $reason = is_string($item['reason'] ?? null) && isset(self::REASON_LABELS[$item['reason']]) ? $item['reason'] : 'maintenance';

        return [
            'equipment_item_id' => (string) $item['equipment_item_id'],
            'asset_tag' => is_string($item['asset_tag'] ?? null) ? $item['asset_tag'] : '',
            'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
            'reason' => $reason,
            'reason_label' => self::REASON_LABELS[$reason],
            'expected_back_on' => is_string($item['expected_back_on'] ?? null) ? $item['expected_back_on'] : null,
            'vehicle_plate' => is_string($item['vehicle_plate'] ?? null) ? $item['vehicle_plate'] : null,
        ];
    }

    /**
     * @param  LeftOutFittedItem  $item
     */
    private function expectedBack(array $item): string
    {
        return $item['expected_back_on'] === null
            ? ''
            : ' (retour prévu le '.Carbon::parse($item['expected_back_on'])->format('d.m.Y').')';
    }

    /**
     * @param  array<array-key, LeftOutFittedItem>  $items
     * @return list<LeftOutFittedItem>
     */
    private function sorted(array $items): array
    {
        return array_values(collect($items)
            ->sortBy(fn (array $item): string => ($item['vehicle_plate'] ?? '').' '.$item['asset_tag'])
            ->values()
            ->all());
    }
}
