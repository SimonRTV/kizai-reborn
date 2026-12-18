<?php

namespace App\Actions\Productions;

use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The equipment manifest of a production: every item booked by its reservations, once per item.
 *
 * Cancelled and rejected reservations are left out. Station managers, the creator, the lead and the crew
 * see the whole production; other members only the reservations that concern them, as everywhere else.
 * Drafts are listed with the production's reservations but their equipment stays out of the production
 * manifest until they are submitted. Equipment left behind at checkout (« Non remis ») stays in the rows,
 * flagged, but does not count in the total value.
 * Monetary values are only part of the rows when asked for (who may see the catalog's financial fields).
 *
 * @phpstan-type ManifestRow array{id: string, asset_tag: string, name: string, manufacturer: string|null, model: string|null, serial_number: string|null, category: string|null, kits: list<string>, condition: string, lifecycle_status: string, custody_status: string, line_status: string, reservation_ids: list<string>, replacement_value_cents?: int|null}
 */
class ProductionManifest
{
    /** @var list<ReservationStatus> */
    public const EXCLUDED_STATUSES = [ReservationStatus::Cancelled, ReservationStatus::Rejected];

    /**
     * Whether the user follows the whole production (and not only their own reservations for it).
     */
    public function seesWholeProduction(Production $production, User $user): bool
    {
        return $user->canInStation($production->station, StationCapability::ManageProductions)
            || $production->isFollowedBy($user);
    }

    /**
     * The reservations that count for the manifest (cancelled and rejected ones do not).
     *
     * @return HasMany<Reservation, Production>
     */
    public function reservations(Production $production): HasMany
    {
        return $production->reservations()->whereNotIn('status', self::EXCLUDED_STATUSES);
    }

    /**
     * The manifest reservations the user may see: none without the permission to consult reservations.
     *
     * @return HasMany<Reservation, Production>
     */
    public function visibleReservations(Production $production, User $user): HasMany
    {
        $reservations = $this->reservations($production);

        if (! $user->can('viewAny', Reservation::class)) {
            return $reservations->whereKey([]);
        }

        return $this->seesWholeProduction($production, $user)
            ? $reservations
            : $reservations->concerning($user);
    }

    /**
     * The reservations whose equipment makes the production manifest: drafts are not submitted yet.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return Collection<int, Reservation>
     */
    public function submitted(Collection $reservations): Collection
    {
        return $reservations->reject(fn (Reservation $reservation): bool => $reservation->status === ReservationStatus::Draft)->values();
    }

    /**
     * One row per equipment item, ordered by asset tag. The reservations must come with `items.equipmentItem.category`.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return list<ManifestRow>
     */
    public function rows(Collection $reservations, bool $withValues): array
    {
        /** @var array<string, ManifestRow> $rows */
        $rows = [];

        foreach ($reservations->sortBy('starts_at') as $reservation) {
            foreach ($reservation->items as $line) {
                /** @var ReservationItem $line */
                $equipment = $line->equipmentItem;
                $row = $rows[$equipment->id] ?? $this->row($equipment, $withValues);

                if (filled($line->source_kit_name) && ! in_array($line->source_kit_name, $row['kits'], true)) {
                    $row['kits'][] = (string) $line->source_kit_name;
                }

                // Equipment that went out with one reservation stays « remis » even if another one left it behind.
                if ($line->status !== ReservationItemStatus::NotIssued || $row['reservation_ids'] === []) {
                    $row['line_status'] = $line->status->value;
                }

                $row['reservation_ids'][] = $reservation->id;
                $rows[$equipment->id] = $row;
            }
        }

        usort($rows, fn (array $first, array $second): int => strnatcasecmp($first['asset_tag'], $second['asset_tag']));

        return $rows;
    }

    /**
     * Sum of the known replacement values of the given rows, and how many rows have no value yet.
     * Equipment that was not issued at checkout never left: it is not counted.
     *
     * @param  list<ManifestRow>  $rows
     * @return array{replacement_value_cents: int, without_value: int}
     */
    public function totals(array $rows): array
    {
        $issuedRows = array_filter($rows, fn (array $row): bool => $row['line_status'] !== ReservationItemStatus::NotIssued->value);
        $values = array_column($issuedRows, 'replacement_value_cents');

        return [
            'replacement_value_cents' => (int) array_sum(array_filter($values, is_int(...))),
            'without_value' => count($issuedRows) - count(array_filter($values, is_int(...))),
        ];
    }

    /**
     * Where the item is right now, as shown in exports: out of service states win over custody.
     */
    public function currentStatusLabel(string $lifecycle, string $custody): string
    {
        $lifecycleStatus = EquipmentLifecycleStatus::from($lifecycle);

        return $lifecycleStatus === EquipmentLifecycleStatus::Active
            ? EquipmentCustodyStatus::from($custody)->label()
            : $lifecycleStatus->label();
    }

    /**
     * @return ManifestRow
     */
    private function row(EquipmentItem $equipment, bool $withValues): array
    {
        return [
            'id' => $equipment->id,
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'manufacturer' => $equipment->manufacturer,
            'model' => $equipment->model,
            'serial_number' => $equipment->serial_number,
            'category' => $equipment->category?->name,
            'kits' => [],
            'condition' => $equipment->condition->value,
            'lifecycle_status' => $equipment->lifecycle_status->value,
            'custody_status' => $equipment->custody_status->value,
            'line_status' => 'reserved',
            'reservation_ids' => [],
            ...($withValues ? ['replacement_value_cents' => $equipment->replacement_value_cents] : []),
        ];
    }
}
