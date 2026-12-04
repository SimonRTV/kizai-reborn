<?php

namespace App\Actions\Productions;

use App\Enums\ProductionStatus;
use App\Models\Production;
use App\Models\Station;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The productions of a station that a reservation may be linked to: neither archived nor cancelled.
 *
 * A reservation keeps the production it is already linked to, even once that production is archived or cancelled.
 */
class SelectableProductions
{
    /** Most recent productions offered in the selects. */
    private const LIMIT = 300;

    /**
     * @return HasMany<Production, Station>
     */
    public function query(Station $station, ?string $keepId = null): HasMany
    {
        return $station->productions()->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereNull('archived_at')
                ->where('status', '!=', ProductionStatus::Cancelled))
            ->when($keepId !== null, fn (Builder $query) => $query->orWhere('id', $keepId)));
    }

    public function find(Station $station, string $id, ?string $keepId = null): ?Production
    {
        return $this->query($station, $keepId)->whereKey($id)->first();
    }

    /**
     * Options for the production selects, the most recent first. The kept production is always offered,
     * even when it falls outside the most recent ones.
     *
     * @return list<array{id: string, code: string|null, name: string, status: string, starts_on: string, ends_on: string, location_name: string|null, location_address: string|null}>
     */
    public function options(Station $station, ?string $keepId = null): array
    {
        $productions = $this->query($station, $keepId)
            ->orderByDesc('starts_on')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();

        if ($keepId !== null && ! $productions->contains('id', $keepId)) {
            $kept = $station->productions()->whereKey($keepId)->first();

            if ($kept !== null) {
                $productions->push($kept);
            }
        }

        return array_values($productions
            ->map(fn (Production $production): array => [
                'id' => $production->id,
                'code' => $production->code,
                'name' => $production->name,
                'status' => $production->status->value,
                'starts_on' => $production->starts_on->toDateString(),
                'ends_on' => $production->ends_on->toDateString(),
                'location_name' => $production->location_name,
                'location_address' => $production->location_address,
            ])
            ->all());
    }
}
