<?php

namespace App\Actions\Kits;

use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\Kit;
use App\Models\ReservationItem;
use App\Models\Station;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Refuse to lock equipment into an indivisible kit while an editable reservation books it on its own.
 *
 * Once an item belongs to an indivisible kit, SaveReservation refuses it unless it comes with that kit, so a
 * reservation holding it on its own (or through another kit) could no longer be edited. The crew must first
 * drop the item from that reservation.
 */
class EnsureIndivisibleMembersAreNotBookedAlone
{
    /** Reservations still edited through SaveReservation. */
    private const EDITABLE_STATUSES = [ReservationStatus::Draft, ReservationStatus::Requested, ReservationStatus::Approved];

    /**
     * @param  Kit|null  $kit  The kit before the change (null for a new kit).
     * @param  array<int, string>  $memberIds  Every member of the indivisible kit after the change.
     */
    public function handle(Station $station, ?Kit $kit, array $memberIds, string $errorKey = 'equipment_item_ids'): void
    {
        $lockedIds = $kit !== null && $kit->is_indivisible
            ? $kit->equipmentItems()->pluck('equipment_items.id')->map(fn (mixed $id): string => (string) $id)->all()
            : [];
        $newlyLockedIds = array_values(array_diff($memberIds, $lockedIds));

        if ($newlyLockedIds === []) {
            return;
        }

        $lines = ReservationItem::query()
            ->whereIn('equipment_item_id', $newlyLockedIds)
            ->where('status', ReservationItemStatus::Reserved)
            ->when($kit !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereNull('source_kit_id')
                ->orWhere('source_kit_id', '!=', $kit?->id)))
            ->whereHas('reservation', fn (Builder $query) => $query
                ->where('station_id', $station->id)
                ->whereIn('status', self::EDITABLE_STATUSES)
                ->where('ends_at', '>', now()))
            ->with(['equipmentItem:id,asset_tag', 'reservation:id,title,starts_at'])
            ->get();

        if ($lines->isEmpty()) {
            return;
        }

        $timezone = $station->timezone ?? config('stations.default_timezone');
        $messages = $lines
            ->groupBy('equipment_item_id')
            ->map(function ($itemLines) use ($timezone): string {
                /** @var ReservationItem $first */
                $first = $itemLines->first();
                $reservations = $itemLines
                    ->sortBy(fn (ReservationItem $line): string => $line->reservation->starts_at->toIso8601String())
                    ->map(fn (ReservationItem $line): string => sprintf('« %s » (%s)', $line->reservation->title, $line->reservation->starts_at->timezone($timezone)->format('d.m.Y')))
                    ->implode(', ');

                return "Le matériel {$first->equipmentItem->asset_tag} est réservé hors de ce kit dans {$reservations} : retirez-le de cette réservation avant de l’intégrer à un kit indivisible.";
            })
            ->sort()
            ->implode(' ');

        throw ValidationException::withMessages([$errorKey => $messages]);
    }
}
