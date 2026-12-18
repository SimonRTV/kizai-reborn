<?php

namespace App\Actions\Productions;

use App\Enums\ProductionStatus;
use App\Enums\StationCapability;
use App\Models\Production;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The compact "productions running or starting soon" block of the dashboard.
 *
 * Station managers follow every production of the station; members the ones they created, lead or crew on.
 *
 * @phpstan-type ProductionRow array{id: string, code: string|null, name: string, client: string|null, status: string, phase: 'current'|'upcoming', starts_on: string, ends_on: string, location_name: string|null, lead_user: array{id: int, name: string}|null, reservations_count: int}
 */
class DashboardProductions
{
    /** Number of days ahead covered by the block. */
    public const DAYS_AHEAD = 7;

    private const LIMIT = 8;

    /**
     * @return list<ProductionRow>
     */
    public function handle(Station $station, User $user): array
    {
        if (! $user->can('viewAny', Production::class)) {
            return [];
        }

        $today = now($station->timezone)->toDateString();
        $horizon = now($station->timezone)->addDays(self::DAYS_AHEAD)->toDateString();

        return array_map(fn (Production $production): array => $this->productionRow($production, $today), array_values($station->productions()
            ->whereNull('archived_at')
            ->whereNotIn('status', [ProductionStatus::Wrapped, ProductionStatus::Cancelled])
            ->whereDate('ends_on', '>=', $today)
            ->whereDate('starts_on', '<=', $horizon)
            ->when(! $user->canInStation($station, StationCapability::ManageProductions), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('created_by_id', $user->id)
                ->orWhere('lead_user_id', $user->id)
                ->orWhereHas('crew', fn (Builder $query) => $query->whereKey($user->id))))
            ->with('leadUser:id,name')
            ->withCount(['reservations' => fn (Builder $query) => $query->whereNotIn('status', ProductionManifest::EXCLUDED_STATUSES)])
            ->orderBy('starts_on')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get()
            ->all()));
    }

    /**
     * @return ProductionRow
     */
    private function productionRow(Production $production, string $today): array
    {
        return [
            'id' => $production->id,
            'code' => $production->code,
            'name' => $production->name,
            'client' => $production->client,
            'status' => $production->status->value,
            'phase' => $production->starts_on->toDateString() <= $today ? 'current' : 'upcoming',
            'starts_on' => $production->starts_on->toDateString(),
            'ends_on' => $production->ends_on->toDateString(),
            'location_name' => $production->location_name,
            'lead_user' => $production->leadUser?->only(['id', 'name']),
            'reservations_count' => (int) $production->getAttribute('reservations_count'),
        ];
    }
}
