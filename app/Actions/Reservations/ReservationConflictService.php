<?php

namespace App\Actions\Reservations;

use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Find the reservations that block equipment for a period (half-open: touching periods do not conflict).
 *
 * A reserved line blocks its booked period. A line that is physically out (issued or return reported)
 * reflects real custody instead: it blocks from now when it was picked up early, and it keeps blocking
 * as if it ended now while it is overdue (effective end = max(ends_at, now)).
 */
class ReservationConflictService
{
    /**
     * The returned reservations only carry the lines (of the given equipment) that block the period.
     *
     * @param  array<int, string>  $equipmentIds
     * @return EloquentCollection<int, Reservation>
     */
    public function find(Station $station, array $equipmentIds, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $exceptReservationId = null): EloquentCollection
    {
        $now = now();
        $nowIsBeforeEnd = $now < $endsAt;
        $nowHasReachedStart = $now >= $startsAt;

        return $station->reservations()
            ->when($exceptReservationId !== null, fn ($query) => $query->where('reservations.id', '!=', $exceptReservationId))
            ->whereIn('status', $this->blockingReservationStatuses())
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->where('starts_at', '<', $endsAt)
                    ->where('ends_at', '>', $startsAt))
                ->orWhere(fn ($query) => $query
                    ->whereHas('items', fn ($query) => $query
                        ->whereIn('equipment_item_id', $equipmentIds)
                        ->whereIn('status', $this->custodyItemStatuses()))
                    ->when(! $nowIsBeforeEnd, fn ($query) => $query->where('starts_at', '<', $endsAt))
                    ->when(! $nowHasReachedStart, fn ($query) => $query->where('ends_at', '>', $startsAt))))
            ->whereHas('items', fn ($query) => $query
                ->whereIn('equipment_item_id', $equipmentIds)
                ->whereIn('status', $this->blockingItemStatuses()))
            ->with([
                'items' => fn ($query) => $query
                    ->whereIn('equipment_item_id', $equipmentIds)
                    ->whereIn('status', $this->blockingItemStatuses()),
                'responsibleUser:id,name,email',
            ])
            ->oldest('starts_at')
            ->get()
            ->each(fn (Reservation $reservation) => $reservation->setRelation(
                'items',
                $this->linesBlocking($reservation, $startsAt, $endsAt, $now),
            ))
            ->filter(fn (Reservation $reservation): bool => $reservation->items->isNotEmpty())
            ->values();
    }

    /**
     * Whether the booked period of the reservation overlaps the period (half-open). A reservation returned by
     * `find` that does not overlap blocks only because its equipment is physically out (early pickup or overdue).
     */
    public function bookedPeriodOverlaps(Reservation $reservation, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
    {
        return $reservation->starts_at < $endsAt && $reservation->ends_at > $startsAt;
    }

    /**
     * Ids of the reservations whose conflict a manager knowingly overrode when approving or extending this reservation.
     *
     * Only the override recorded immediately before the current approval counts (see ApproveReservation), plus
     * the overrides recorded immediately before each extension made since that approval (see ExtendReservation).
     *
     * @return Collection<int, string>
     */
    public function overriddenReservationIds(Reservation $reservation): Collection
    {
        $approval = $reservation->ledgerEntries()
            ->where('event_type', LedgerEventType::ReservationApproved->value)
            ->latest('sequence')
            ->first();

        return $this->approvalOverrideIds($reservation, $approval)
            ->merge($this->extensionOverrideIds($reservation, $approval->sequence ?? 0))
            ->unique()
            ->values();
    }

    /**
     * Conflicting reservation ids of the overrides written right before an extension recorded after the given sequence.
     *
     * @return Collection<int, string>
     */
    private function extensionOverrideIds(Reservation $reservation, int $afterSequence): Collection
    {
        $entries = $reservation->ledgerEntries()
            ->whereIn('event_type', [LedgerEventType::ConflictOverridden->value, LedgerEventType::ReservationExtended->value])
            ->where('sequence', '>', $afterSequence)
            ->orderBy('sequence')
            ->get(['id', 'sequence', 'event_type', 'payload']);
        $extensionSequences = $entries
            ->filter(fn (LedgerEntry $entry): bool => $entry->event_type === LedgerEventType::ReservationExtended)
            ->pluck('sequence')
            ->all();

        return $entries
            ->filter(fn (LedgerEntry $entry): bool => $entry->event_type === LedgerEventType::ConflictOverridden
                && in_array($entry->sequence + 1, $extensionSequences, true)
                && filled($entry->payload['reason'] ?? null)
                && is_array($entry->payload['conflicting_reservation_ids'] ?? null))
            ->flatMap(fn (LedgerEntry $entry): array => $entry->payload['conflicting_reservation_ids'])
            ->map(fn (mixed $id): string => (string) $id)
            ->values();
    }

    /**
     * @return Collection<int, string>
     */
    private function approvalOverrideIds(Reservation $reservation, ?LedgerEntry $approval): Collection
    {
        if ($approval === null) {
            return collect();
        }

        $override = $reservation->ledgerEntries()
            ->where('event_type', LedgerEventType::ConflictOverridden->value)
            ->where('sequence', '<', $approval->sequence)
            ->latest('sequence')
            ->first();

        if ($override === null || $override->sequence + 1 !== $approval->sequence || blank($override->payload['reason'] ?? null)) {
            return collect();
        }

        $conflictingReservationIds = $override->payload['conflicting_reservation_ids'] ?? [];

        if (! is_array($conflictingReservationIds)) {
            return collect();
        }

        return collect($conflictingReservationIds)
            ->map(fn (mixed $id): string => (string) $id)
            ->values();
    }

    /**
     * A conflict override covers the pair: it is honoured whether the manager recorded it when approving
     * this reservation or when approving the conflicting one.
     */
    public function overrideCoversPair(Reservation $reservation, Reservation $conflict): bool
    {
        return $this->overriddenReservationIds($reservation)->contains($conflict->id)
            || $this->overriddenReservationIds($conflict)->contains($reservation->id);
    }

    /**
     * @param  array<int, string>  $equipmentIds
     * @return Collection<int, string>
     */
    public function blockingEquipmentIdsForPeriod(Station $station, array $equipmentIds, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $exceptReservationId = null): Collection
    {
        if ($equipmentIds === []) {
            return collect();
        }

        return $this->find($station, $equipmentIds, $startsAt, $endsAt, $exceptReservationId)
            ->flatMap(fn (Reservation $reservation) => $reservation->items->pluck('equipment_item_id'))
            ->unique()
            ->values();
    }

    /**
     * @return Collection<int, covariant array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int|null, name: string, email: string|null}, can_view_details: bool, equipment: array<int, array{id: string, asset_tag: string, name: string}>}>
     */
    public function summariesFor(Reservation $reservation, ?User $viewer = null): Collection
    {
        if ($reservation->status->isClosed()) {
            return collect();
        }

        $reservation->loadMissing(['station', 'items.equipmentItem']);
        $equipment = $this->activeEquipment($reservation);

        if ($equipment->isEmpty()) {
            return collect();
        }

        $viewerCanManage = $viewer === null || $viewer->canInStation($reservation->station, StationCapability::OperateDesk);

        return $this->find(
            $reservation->station,
            $equipment->keys()->all(),
            $reservation->starts_at,
            $reservation->ends_at,
            $reservation->id,
        )->map(fn (Reservation $conflict): array => $this->conflictSummary(
            $conflict,
            $conflict->items,
            $equipment,
            $viewer,
            $viewerCanManage,
        ));
    }

    /**
     * Conflict summaries for several reservations of one station, computed with a single conflict query.
     *
     * @param  EloquentCollection<int, Reservation>  $reservations
     * @return array<string, list<array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int|null, name: string, email: string|null}, can_view_details: bool, equipment: array<int, array{id: string, asset_tag: string, name: string}>}>>
     */
    public function summariesForMany(Station $station, EloquentCollection $reservations, ?User $viewer = null): array
    {
        $reservations->loadMissing('items.equipmentItem');

        /** @var array<string, Collection<string, EquipmentItem>> $equipmentByReservation */
        $equipmentByReservation = [];

        foreach ($reservations as $reservation) {
            $equipmentByReservation[$reservation->id] = $reservation->status->isClosed() ? collect() : $this->activeEquipment($reservation);
        }

        $openReservations = $reservations->filter(fn (Reservation $reservation): bool => $equipmentByReservation[$reservation->id]->isNotEmpty());
        $summaries = array_fill_keys($reservations->modelKeys(), []);

        if ($openReservations->isEmpty()) {
            return $summaries;
        }

        $candidates = $this->find(
            $station,
            collect($equipmentByReservation)->flatMap(fn (Collection $equipment): array => $equipment->keys()->all())->unique()->values()->all(),
            $openReservations->min('starts_at'),
            $openReservations->max('ends_at'),
        );
        $viewerCanManage = $viewer === null || $viewer->canInStation($station, StationCapability::OperateDesk);
        $now = now();

        foreach ($openReservations as $reservation) {
            $equipment = $equipmentByReservation[$reservation->id];

            foreach ($candidates as $conflict) {
                if ($conflict->id === $reservation->id) {
                    continue;
                }

                $lines = $this->linesBlocking($conflict, $reservation->starts_at, $reservation->ends_at, $now)
                    ->filter(fn (ReservationItem $line): bool => $equipment->has($line->equipment_item_id));

                if ($lines->isNotEmpty()) {
                    $summaries[$reservation->id][] = $this->conflictSummary($conflict, $lines, $equipment, $viewer, $viewerCanManage);
                }
            }
        }

        return $summaries;
    }

    /**
     * Every pair of open reservations of the station that block each other, with the equipment they compete for.
     *
     * Like `find`, a pair follows real custody: a reservation whose equipment is still out keeps competing
     * after its booked period (overdue) and already competes before it (early pickup).
     *
     * @return Collection<int, array{key: string, reservation: array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int, name: string}}, conflicting_reservation: array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int, name: string}}, equipment: array<int, array{id: string, asset_tag: string, name: string}>}>
     */
    public function pairsForStation(Station $station): Collection
    {
        $now = now();
        $reservations = $station->reservations()
            ->whereIn('status', $this->blockingReservationStatuses())
            ->where(fn ($query) => $query
                ->where('ends_at', '>', $now)
                ->orWhereHas('items', fn ($query) => $query->whereIn('status', $this->custodyItemStatuses())))
            ->whereHas('items', fn ($query) => $query->whereIn('status', $this->blockingItemStatuses()))
            ->with([
                'responsibleUser:id,name,email',
                'items' => fn ($query) => $query
                    ->whereIn('status', $this->blockingItemStatuses())
                    ->with('equipmentItem:id,asset_tag,name'),
            ])
            ->oldest('starts_at')
            ->get()
            ->values();
        $pairs = collect();

        foreach ($reservations as $reservation) {
            // Once the booked period is over, only what is still physically out keeps competing.
            if ($reservation->ends_at <= $now) {
                $reservation->setRelation('items', $reservation->items
                    ->filter(fn (ReservationItem $line): bool => in_array($line->status->value, $this->custodyItemStatuses(), true))
                    ->values());
            }
        }

        foreach ($reservations as $index => $reservation) {
            $equipment = $this->activeEquipment($reservation);

            foreach ($reservations->slice($index + 1) as $candidate) {
                $candidateEquipment = $this->activeEquipment($candidate);
                $competingIds = $this->linesBlocking($candidate, $reservation->starts_at, $reservation->ends_at, $now)
                    ->pluck('equipment_item_id')
                    ->filter(fn (string $id): bool => $equipment->has($id))
                    ->merge($this->linesBlocking($reservation, $candidate->starts_at, $candidate->ends_at, $now)
                        ->pluck('equipment_item_id')
                        ->filter(fn (string $id): bool => $candidateEquipment->has($id)))
                    ->unique();
                $sharedEquipment = $equipment->only($competingIds->all());

                if ($sharedEquipment->isEmpty()) {
                    continue;
                }

                $pairs->push([
                    'key' => "{$reservation->id}:{$candidate->id}",
                    'reservation' => $this->reservationSummary($reservation),
                    'conflicting_reservation' => $this->reservationSummary($candidate),
                    'equipment' => $sharedEquipment
                        ->map(fn (EquipmentItem $item): array => $item->only(['id', 'asset_tag', 'name']))
                        ->values()
                        ->all(),
                ]);

            }
        }

        return $pairs;
    }

    /**
     * What the booking form shows about a reservation that blocks equipment for the searched period. Whoever
     * manages the station or is concerned by the reservation gets its title and the contact of its responsible
     * person; anyone else gets what the read-only station calendar shows (« Réservé », period, status and the
     * name of the responsible person).
     *
     * @return array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int|null, name: string, email: string|null}, can_view_details: bool}
     */
    public function blockingSummary(Reservation $conflict, ?User $viewer, bool $viewerCanManage): array
    {
        $canViewDetails = $viewerCanManage || ($viewer !== null && $conflict->concerns($viewer));
        $summary = $this->reservationSummary($conflict);

        return [
            ...$summary,
            'title' => $canViewDetails ? $summary['title'] : 'Réservé',
            'responsible_user' => [
                ...$summary['responsible_user'],
                'email' => $canViewDetails ? $summary['responsible_user']['email'] : null,
            ],
            'can_view_details' => $canViewDetails,
        ];
    }

    /** @return array<int, string> */
    private function blockingReservationStatuses(): array
    {
        return [
            ReservationStatus::Requested->value,
            ReservationStatus::Approved->value,
            ReservationStatus::CheckedOut->value,
            ReservationStatus::ReturnPending->value,
        ];
    }

    /** @return array<int, string> */
    private function blockingItemStatuses(): array
    {
        return [
            ReservationItemStatus::Reserved->value,
            ReservationItemStatus::Issued->value,
            ReservationItemStatus::ReturnReported->value,
        ];
    }

    /**
     * Line statuses of equipment that is physically out of the store.
     *
     * @return array<int, string>
     */
    private function custodyItemStatuses(): array
    {
        return [
            ReservationItemStatus::Issued->value,
            ReservationItemStatus::ReturnReported->value,
        ];
    }

    /**
     * The loaded lines of the reservation that block the period (see the class description).
     *
     * @return EloquentCollection<int, ReservationItem>
     */
    private function linesBlocking(Reservation $reservation, CarbonInterface $startsAt, CarbonInterface $endsAt, CarbonInterface $now): EloquentCollection
    {
        if ($this->bookedPeriodOverlaps($reservation, $startsAt, $endsAt)) {
            return $reservation->items;
        }

        $overdue = $now >= $reservation->ends_at;
        $outBeforePeriodEnds = $reservation->starts_at < $endsAt || $now < $endsAt;
        $outAfterPeriodStarts = $overdue ? $now >= $startsAt : $reservation->ends_at > $startsAt;

        if (! $outBeforePeriodEnds || ! $outAfterPeriodStarts) {
            return $reservation->items->take(0);
        }

        return $reservation->items
            ->filter(fn (ReservationItem $line): bool => in_array($line->status->value, $this->custodyItemStatuses(), true))
            ->values();
    }

    /** @return Collection<string, EquipmentItem> */
    private function activeEquipment(Reservation $reservation): Collection
    {
        return $reservation->items
            ->filter(fn ($item): bool => in_array($item->status->value, $this->blockingItemStatuses(), true))
            ->mapWithKeys(fn ($item): array => [$item->equipment_item_id => $item->equipmentItem]);
    }

    /**
     * @return array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int|null, name: string, email: string|null}}
     */
    private function reservationSummary(Reservation $reservation): array
    {
        return [
            'id' => $reservation->id,
            'title' => $reservation->title,
            'status' => $reservation->status->value,
            'starts_at' => $reservation->starts_at,
            'ends_at' => $reservation->ends_at,
            'responsible_user' => $reservation->responsibleUser?->only(['id', 'name', 'email']) ?? [
                'id' => null,
                'name' => 'Compte supprimé',
                'email' => null,
            ],
        ];
    }

    /**
     * @param  Collection<int, ReservationItem>  $lines  the lines of the conflict that block the period
     * @param  Collection<string, EquipmentItem>  $equipment
     * @return array{id: string, title: string, status: string, starts_at: CarbonInterface, ends_at: CarbonInterface, responsible_user: array{id: int|null, name: string, email: string|null}, can_view_details: bool, equipment: array<int, array{id: string, asset_tag: string, name: string}>}
     */
    private function conflictSummary(Reservation $conflict, Collection $lines, Collection $equipment, ?User $viewer, bool $viewerCanManage): array
    {
        $canViewDetails = $viewerCanManage || ($viewer !== null && $conflict->concerns($viewer));
        $summary = $this->reservationSummary($conflict);

        return [
            ...$summary,
            'title' => $canViewDetails ? $summary['title'] : 'Réservé',
            'can_view_details' => $canViewDetails,
            'equipment' => $lines
                ->map(fn (ReservationItem $item): ?array => $equipment->get($item->equipment_item_id)?->only(['id', 'asset_tag', 'name']))
                ->filter()
                ->values()
                ->all(),
        ];
    }
}
