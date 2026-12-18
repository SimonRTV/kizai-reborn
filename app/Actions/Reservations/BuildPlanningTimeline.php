<?php

namespace App\Actions\Reservations;

use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ProductionStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\MaintenancePlan;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Station-wide planning: one row per resource (equipment by category, kit, van or production), one column per
 * day, and the bars that occupy each row during the window.
 *
 * Reservation bars come from the lines of blocking reservations and follow real custody like
 * ReservationConflictService: a line still out keeps its bar running until now when it is overdue, and starts
 * when it was picked up when that happened early. Only issued lines make a bar « en retard »: a reported return
 * waiting for inspection still blocks the equipment until now but is back at the station (same rule as the
 * dashboard). Maintenance bars show equipment in maintenance (until the expected return of its open issues,
 * open-ended without one or once that return has passed) and scheduled preventive work: the open work orders
 * and, before a plan opens them, the next due date of every active plan.
 *
 * Members who are neither the requester nor the responsible person of a reservation, who do not work on its
 * production and who do not manage the station, only see « Réservé » (same rule as ReservationPolicy::view).
 *
 * The window is a whole number of station days; it is converted to UTC for the queries and bars are positioned
 * with day offsets measured on the station's wall clock, so a day stays one column across DST changes.
 * The number of queries does not depend on the number of rows or bars.
 *
 * The `maintenance` filter keeps the maintenance bars only, on the resources that have such a bar in the window;
 * productions hold no equipment and list nothing then.
 *
 * @phpstan-type PlanningRow array{id: string, type: 'equipment'|'kit'|'vehicle'|'production', label: string, code: string|null, sublabel: string|null, group: string|null, href: string|null, band: array{offset_start: float, offset_end: float}|null}
 * @phpstan-type PlanningBar array{id: string, row_id: string, reservation_id: string|null, title: string, status: string, starts_at: string, ends_at: string, booked_ends_at: string|null, kind: 'reservation'|'maintenance'|'overdue', can_view_details: bool, responsible: string|null, production: array{id: string, code: string|null, name: string}|null, vehicle: array{id: string, plate: string}|null, items_count: int, open_ended: bool, offset_start: float, offset_end: float, clipped_start: bool, clipped_end: bool}
 */
class BuildPlanningTimeline
{
    public const GROUP_CATEGORY = 'category';

    public const GROUP_KIT = 'kit';

    public const GROUP_VEHICLE = 'vehicle';

    public const GROUP_PRODUCTION = 'production';

    /**
     * The longest window sent at once: the timeline shows up to a year, and loads some days around it.
     * Keep in step with maxWindowDays (planningLayout.ts).
     */
    public const MAX_WINDOW_DAYS = 500;

    public const ROWS_PER_PAGE = 40;

    /**
     * The groupings the viewer may use, in display order (each one lists resources the viewer may see).
     *
     * @return list<string>
     */
    public function groupsFor(User $viewer): array
    {
        return array_values(array_filter([
            $viewer->can('viewAny', EquipmentItem::class) ? self::GROUP_CATEGORY : null,
            $viewer->can('viewAny', Kit::class) ? self::GROUP_KIT : null,
            $viewer->can('viewAny', Vehicle::class) ? self::GROUP_VEHICLE : null,
            $viewer->can('viewAny', Production::class) ? self::GROUP_PRODUCTION : null,
        ]));
    }

    /**
     * @param  array{from: string, days: int, group: string, category: int|null, location: int|null, search: string|null, page: int, maintenance?: bool}  $filters
     * @return array{window: array{from: string, to: string, days: int, starts_at: string, ends_at: string, current_from: string, today: string}, columns: list<array{date: string, is_today: bool, is_weekend: bool}>, rows: LengthAwarePaginator<int, PlanningRow>, bars: list<PlanningBar>}
     */
    public function handle(Station $station, User $viewer, array $filters): array
    {
        $timezone = $station->timezone;
        $days = max(1, min(self::MAX_WINDOW_DAYS, $filters['days']));
        $windowStartLocal = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone)
            ?: CarbonImmutable::now($timezone)->startOfWeek(CarbonInterface::MONDAY);
        $windowEndLocal = $windowStartLocal->addDays($days);
        $window = new PlanningWindow(
            $timezone,
            $windowStartLocal,
            $days,
            $windowStartLocal->utc(),
            $windowEndLocal->utc(),
            CarbonImmutable::now(),
        );
        $today = CarbonImmutable::now($timezone)->toDateString();

        $groups = $this->groupsFor($viewer);
        $group = in_array($filters['group'], $groups, true) ? $filters['group'] : null;
        $maintenanceOnly = $filters['maintenance'] ?? false;
        $group = $maintenanceOnly && $group === self::GROUP_PRODUCTION ? null : $group;
        $only = $maintenanceOnly && $group !== null ? $this->maintenanceEquipmentIds($station, $window) : null;
        [$paginator, $resources] = match ($group) {
            self::GROUP_CATEGORY => $this->equipmentRows($station, $viewer, $filters, $only),
            self::GROUP_KIT => $this->kitRows($station, $viewer, $filters, $only),
            self::GROUP_VEHICLE => $this->vehicleRows($station, $viewer, $filters, $only),
            self::GROUP_PRODUCTION => $this->productionRows($station, $viewer, $filters, $window),
            default => [new LengthAwarePaginator([], 0, self::ROWS_PER_PAGE, 1), []],
        };

        $bars = [
            ...($maintenanceOnly ? [] : $this->reservationBars($station, $viewer, $resources, $window)),
            ...$this->maintenanceBars($station, $resources, $window),
        ];
        $rowOrder = array_flip(array_map(fn (PlanningResource $resource): string => $resource->row['id'], $resources));
        usort($bars, fn (array $first, array $second): int => [$rowOrder[$first['row_id']], $first['starts_at'], $first['id']] <=> [$rowOrder[$second['row_id']], $second['starts_at'], $second['id']]);

        $columns = [];

        for ($day = 0; $day < $days; $day++) {
            $date = $windowStartLocal->addDays($day);
            $columns[] = [
                'date' => $date->toDateString(),
                'is_today' => $date->toDateString() === $today,
                'is_weekend' => $date->isWeekend(),
            ];
        }

        return [
            'window' => [
                'from' => $windowStartLocal->toDateString(),
                'to' => $windowEndLocal->subDay()->toDateString(),
                'days' => $days,
                'starts_at' => $window->startsAt->toIso8601ZuluString(),
                'ends_at' => $window->endsAt->toIso8601ZuluString(),
                'current_from' => CarbonImmutable::now($timezone)->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
                'today' => $today,
            ],
            'columns' => $columns,
            'rows' => $paginator,
            'bars' => $bars,
        ];
    }

    /**
     * Equipment that can be booked (in service or in maintenance), sorted by category then name.
     *
     * @param  array{from: string, days: int, group: string, category: int|null, location: int|null, search: string|null, page: int, maintenance?: bool}  $filters
     * @param  list<string>|null  $only  ids of the only equipment to list (maintenance filter)
     * @return array{LengthAwarePaginator<int, PlanningRow>, list<PlanningResource>}
     */
    private function equipmentRows(Station $station, User $viewer, array $filters, ?array $only = null): array
    {
        $search = $this->likePattern($filters['search']);
        $paginator = $station->equipmentItems()
            ->leftJoin('equipment_categories', 'equipment_categories.id', '=', 'equipment_items.equipment_category_id')
            ->whereIn('equipment_items.lifecycle_status', [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance])
            ->when($filters['category'] !== null, fn (Builder $query) => $query->where('equipment_items.equipment_category_id', $filters['category']))
            ->when($filters['location'] !== null, fn (Builder $query) => $query->where('equipment_items.current_location_id', $filters['location']))
            ->when($only !== null, fn (Builder $query) => $query->whereIn('equipment_items.id', $only))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("equipment_items.asset_tag like ? escape '!'", [$search])
                ->orWhereRaw("equipment_items.name like ? escape '!'", [$search])
                ->orWhereRaw("equipment_items.manufacturer like ? escape '!'", [$search])
                ->orWhereRaw("equipment_items.model like ? escape '!'", [$search])))
            ->orderByRaw('equipment_categories.name is null')
            ->orderBy('equipment_categories.name')
            ->orderBy('equipment_items.name')
            ->orderBy('equipment_items.asset_tag')
            ->select([
                'equipment_items.id',
                'equipment_items.asset_tag',
                'equipment_items.name',
                'equipment_items.lifecycle_status',
                'equipment_categories.name as category_name',
            ])
            ->paginate(self::ROWS_PER_PAGE, ['*'], 'page', $filters['page']);
        $canOpen = $viewer->can('viewAny', EquipmentItem::class);
        $resources = [];

        foreach ($paginator->items() as $equipment) {
            /** @var EquipmentItem $equipment */
            $category = $equipment->getAttribute('category_name');
            $category = is_string($category) ? $category : 'Sans catégorie';
            $resources[] = new PlanningResource(
                [
                    'id' => $equipment->id,
                    'type' => 'equipment',
                    'label' => $equipment->name,
                    'code' => $equipment->asset_tag,
                    'sublabel' => $category,
                    'group' => $category,
                    'href' => $canOpen ? route('equipment.show', $equipment->id, absolute: false) : null,
                    'band' => null,
                ],
                new EloquentCollection([$equipment]),
            );
        }

        return [$this->withRows($paginator, $resources), $resources];
    }

    /**
     * Kits in service, vans' fitted loadouts excepted (they are planned as vans).
     *
     * @param  array{from: string, days: int, group: string, category: int|null, location: int|null, search: string|null, page: int, maintenance?: bool}  $filters
     * @param  list<string>|null  $only  ids of the only equipment that keeps a resource listed (maintenance filter)
     * @return array{LengthAwarePaginator<int, PlanningRow>, list<PlanningResource>}
     */
    private function kitRows(Station $station, User $viewer, array $filters, ?array $only = null): array
    {
        $search = $this->likePattern($filters['search']);
        $paginator = $station->kits()
            ->whereNull('archived_at')
            ->whereDoesntHave('vehicle')
            ->when($filters['category'] !== null, fn (Builder $query) => $query->whereHas('equipmentItems', fn (Builder $query) => $query->where('equipment_category_id', $filters['category'])))
            ->when($filters['location'] !== null, fn (Builder $query) => $query->where('home_location_id', $filters['location']))
            ->when($only !== null, fn (Builder $query) => $query->whereHas('equipmentItems', fn (Builder $query) => $query->whereIn('equipment_items.id', $only)))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("kits.asset_tag like ? escape '!'", [$search])
                ->orWhereRaw("kits.name like ? escape '!'", [$search])))
            ->with([
                'homeLocation:id,name',
                'equipmentItems' => fn ($query) => $query->select(['equipment_items.id', 'equipment_items.asset_tag', 'equipment_items.name', 'equipment_items.lifecycle_status']),
            ])
            ->orderBy('name')
            ->orderBy('asset_tag')
            ->paginate(self::ROWS_PER_PAGE, ['*'], 'page', $filters['page']);
        $canOpen = $viewer->can('viewAny', Kit::class);
        $resources = [];

        foreach ($paginator->items() as $kit) {
            /** @var Kit $kit */
            $count = $kit->equipmentItems->count();
            $resources[] = new PlanningResource(
                [
                    'id' => $kit->id,
                    'type' => 'kit',
                    'label' => $kit->name,
                    'code' => $kit->asset_tag,
                    'sublabel' => collect([
                        $count > 1 ? "{$count} éléments" : "{$count} élément",
                        $kit->homeLocation?->name,
                    ])->filter()->implode(' · '),
                    'group' => null,
                    'href' => $canOpen ? route('kits.show', $kit->id, absolute: false) : null,
                    'band' => null,
                ],
                $kit->equipmentItems,
                prefixMaintenance: true,
            );
        }

        return [$this->withRows($paginator, $resources), $resources];
    }

    /**
     * Vans in service with their chassis and fitted loadout. The location filter follows where the chassis is
     * parked (the van's own cargo-space location only holds what travels in it).
     *
     * @param  array{from: string, days: int, group: string, category: int|null, location: int|null, search: string|null, page: int, maintenance?: bool}  $filters
     * @param  list<string>|null  $only  ids of the only equipment that keeps a resource listed (maintenance filter)
     * @return array{LengthAwarePaginator<int, PlanningRow>, list<PlanningResource>}
     */
    private function vehicleRows(Station $station, User $viewer, array $filters, ?array $only = null): array
    {
        $search = $this->likePattern($filters['search']);
        $equipmentColumns = fn ($query) => $query->select(['equipment_items.id', 'equipment_items.asset_tag', 'equipment_items.name', 'equipment_items.lifecycle_status']);
        $paginator = $station->vehicles()
            ->whereNull('archived_at')
            ->when($filters['location'] !== null, fn (Builder $query) => $query->whereHas('equipmentItem', fn (Builder $query) => $query->where('current_location_id', $filters['location'])))
            ->when($only !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereIn('vehicles.equipment_item_id', $only)
                ->orWhereHas('kit.equipmentItems', fn (Builder $query) => $query->whereIn('equipment_items.id', $only))))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("vehicles.plate like ? escape '!'", [$search])
                ->orWhereHas('equipmentItem', fn (Builder $query) => $query
                    ->whereRaw("equipment_items.name like ? escape '!'", [$search])
                    ->orWhereRaw("equipment_items.asset_tag like ? escape '!'", [$search]))))
            ->with([
                'equipmentItem' => $equipmentColumns,
                'kit:id',
                'kit.equipmentItems' => $equipmentColumns,
            ])
            ->orderBy('plate')
            ->paginate(self::ROWS_PER_PAGE, ['*'], 'page', $filters['page']);
        $canOpen = $viewer->can('viewAny', Vehicle::class);
        $resources = [];

        foreach ($paginator->items() as $vehicle) {
            /** @var Vehicle $vehicle */
            $fitted = $vehicle->kit?->equipmentItems->reject(fn (EquipmentItem $item): bool => $item->id === $vehicle->equipment_item_id)->count() ?? 0;
            $resources[] = new PlanningResource(
                [
                    'id' => $vehicle->id,
                    'type' => 'vehicle',
                    'label' => $vehicle->equipmentItem->name,
                    'code' => $vehicle->plate,
                    'sublabel' => $fitted > 0
                        ? ($fitted > 1 ? "{$fitted} équipements embarqués" : '1 équipement embarqué')
                        : 'Sans dotation fixe',
                    'group' => null,
                    'href' => $canOpen ? route('vehicles.show', $vehicle->id, absolute: false) : null,
                    'band' => null,
                ],
                (new EloquentCollection([$vehicle->equipmentItem, ...($vehicle->kit->equipmentItems ?? [])]))->unique('id')->values(),
                prefixMaintenance: true,
                vehicleId: $vehicle->id,
                chassisId: $vehicle->equipment_item_id,
            );
        }

        return [$this->withRows($paginator, $resources), $resources];
    }

    /**
     * Productions that are not cancelled nor archived and take place during the window or have bookings in it,
     * plus those whose equipment is still out (issued or reported back) with its bar drawn in the window, such
     * as a past production with an overdue reservation.
     *
     * @param  array{from: string, days: int, group: string, category: int|null, location: int|null, search: string|null, page: int, maintenance?: bool}  $filters
     * @return array{LengthAwarePaginator<int, PlanningRow>, list<PlanningResource>}
     */
    private function productionRows(Station $station, User $viewer, array $filters, PlanningWindow $window): array
    {
        $search = $this->likePattern($filters['search']);
        $firstDay = $window->startLocal->toDateString();
        $lastDay = $window->startLocal->addDays($window->days - 1)->toDateString();
        $paginator = $station->productions()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->whereNull('archived_at')
                    ->where('status', '!=', ProductionStatus::Cancelled)
                    ->where(fn (Builder $query) => $query
                        ->where(fn (Builder $query) => $query
                            ->whereDate('starts_on', '<=', $lastDay)
                            ->whereDate('ends_on', '>=', $firstDay))
                        ->orWhereHas('reservations', fn (Builder $query) => $query
                            ->whereIn('status', self::blockingReservationStatuses())
                            ->where('starts_at', '<', $window->endsAt)
                            ->where('ends_at', '>', $window->startsAt))))
                // Gear still out (or reported back, awaiting inspection) keeps its bar running until now: the
                // production stays listed while that bar is drawn, even after its dates (or once cancelled).
                ->when($window->now > $window->startsAt, fn (Builder $query) => $query
                    ->orWhereHas('reservations', fn (Builder $query) => $query
                        ->whereIn('status', self::blockingReservationStatuses())
                        ->whereHas('items', fn (Builder $query) => $query->whereIn('status', self::custodyItemStatuses()))
                        ->where(fn (Builder $query) => $query
                            ->where('starts_at', '<', $window->endsAt)
                            ->orWhereHas('items', fn (Builder $query) => $query
                                ->whereIn('status', self::custodyItemStatuses())
                                ->where('issued_at', '<', $window->endsAt))))))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("productions.name like ? escape '!'", [$search])
                ->orWhereRaw("productions.code like ? escape '!'", [$search])))
            ->orderBy('starts_on')
            ->orderBy('name')
            ->paginate(self::ROWS_PER_PAGE, ['*'], 'page', $filters['page']);
        $canOpen = $viewer->can('viewAny', Production::class);
        $resources = [];

        foreach ($paginator->items() as $production) {
            /** @var Production $production */
            $startsOn = CarbonImmutable::createFromFormat('!Y-m-d', $production->starts_on->toDateString(), $window->timezone);
            $endsOn = CarbonImmutable::createFromFormat('!Y-m-d', $production->ends_on->toDateString(), $window->timezone);
            $resources[] = new PlanningResource(
                [
                    'id' => $production->id,
                    'type' => 'production',
                    'label' => $production->name,
                    'code' => $production->code,
                    'sublabel' => $production->starts_on->format('d.m.Y').' – '.$production->ends_on->format('d.m.Y'),
                    'group' => null,
                    'href' => $canOpen ? route('productions.show', $production->id, absolute: false) : null,
                    'band' => $startsOn instanceof CarbonImmutable && $endsOn instanceof CarbonImmutable
                        && $startsOn < $window->endLocal() && $endsOn->addDay() > $window->startLocal
                        ? [
                            'offset_start' => $window->offset($startsOn),
                            'offset_end' => $window->offset($endsOn->addDay()),
                        ]
                        : null,
                ],
                new EloquentCollection,
                productionId: $production->id,
            );
        }

        return [$this->withRows($paginator, $resources), $resources];
    }

    /**
     * @param  list<PlanningResource>  $resources
     * @return list<PlanningBar>
     */
    private function reservationBars(Station $station, User $viewer, array $resources, PlanningWindow $window): array
    {
        if ($resources === []) {
            return [];
        }

        /** @var array<string, list<string>> $rowsByEquipment */
        $rowsByEquipment = [];
        /** @var array<string, PlanningResource> $resourcesById */
        $resourcesById = [];
        $vehicleRows = [];
        $productionRows = [];

        foreach ($resources as $resource) {
            $resourcesById[$resource->row['id']] = $resource;

            foreach ($resource->equipment as $equipment) {
                $rowsByEquipment[$equipment->id][] = $resource->row['id'];
            }

            if ($resource->vehicleId !== null) {
                $vehicleRows[$resource->vehicleId] = $resource->row['id'];
            }

            if ($resource->productionId !== null) {
                $productionRows[$resource->productionId] = $resource->row['id'];
            }
        }

        $equipmentIds = array_keys($rowsByEquipment);
        $byProduction = $productionRows !== [];
        $viewerManages = $viewer->canInStation($station, StationCapability::OperateDesk);
        $followedProductions = $viewerManages ? [] : $this->followedProductionIds($station, $viewer);
        $showProductions = $viewer->can('viewAny', Production::class);
        $showVehicles = $viewer->can('viewAny', Vehicle::class);

        $reservations = $station->reservations()
            ->whereIn('status', self::blockingReservationStatuses())
            ->where(fn (Builder $query) => $byProduction
                ? $query->whereIn('production_id', array_keys($productionRows))
                : $query
                    ->whereHas('items', fn (Builder $query) => $query
                        ->whereIn('equipment_item_id', $equipmentIds)
                        ->whereIn('status', self::blockingItemStatuses()))
                    ->when($vehicleRows !== [], fn (Builder $query) => $query->orWhereIn('vehicle_id', array_keys($vehicleRows))))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('starts_at', '<', $window->endsAt)
                    ->where('ends_at', '>', $window->startsAt))
                ->orWhereHas('items', fn (Builder $query) => $query
                    ->whereIn('status', self::custodyItemStatuses())
                    ->when(! $byProduction, fn (Builder $query) => $query->whereIn('equipment_item_id', $equipmentIds))))
            ->with(array_filter([
                'items' => fn ($query) => $query
                    ->select(['id', 'reservation_id', 'equipment_item_id', 'status', 'issued_at'])
                    ->whereIn('status', self::blockingItemStatuses())
                    ->when(! $byProduction, fn ($query) => $query->whereIn('equipment_item_id', $equipmentIds)),
                'responsibleUser' => fn ($query) => $query->select(['id', 'name']),
                'production' => $showProductions ? fn ($query) => $query->select(['id', 'code', 'name']) : null,
                'vehicle' => $showVehicles ? fn ($query) => $query->select(['id', 'plate']) : null,
            ]))
            ->oldest('starts_at')
            ->get();

        $bars = [];

        foreach ($reservations as $reservation) {
            /** @var array<string, list<ReservationItem>> $linesByRow */
            $linesByRow = [];

            if ($byProduction) {
                if (isset($productionRows[(string) $reservation->production_id])) {
                    $linesByRow[$productionRows[(string) $reservation->production_id]] = $reservation->items->all();
                }
            } else {
                foreach ($reservation->items as $line) {
                    foreach ($rowsByEquipment[$line->equipment_item_id] ?? [] as $rowId) {
                        $linesByRow[$rowId][] = $line;
                    }
                }

                if ($reservation->vehicle_id !== null && isset($vehicleRows[$reservation->vehicle_id])) {
                    $linesByRow[$vehicleRows[$reservation->vehicle_id]] ??= [];
                }
            }

            $canViewDetails = $viewerManages
                || $reservation->concerns($viewer)
                || isset($followedProductions[(string) $reservation->production_id]);

            foreach ($linesByRow as $rowId => $lines) {
                $bar = $this->reservationBar($reservation, (string) $rowId, collect($lines), $window, $canViewDetails, $showProductions, $showVehicles);

                if ($bar !== null) {
                    $bars[] = $bar;
                }
            }
        }

        return $bars;
    }

    /**
     * @param  Collection<int, ReservationItem>  $lines  the blocking lines of the reservation on this row
     * @return PlanningBar|null
     */
    private function reservationBar(Reservation $reservation, string $rowId, Collection $lines, PlanningWindow $window, bool $canViewDetails, bool $showProductions, bool $showVehicles): ?array
    {
        $custodyLines = $lines->filter(fn (ReservationItem $line): bool => in_array($line->status->value, self::custodyItemStatuses(), true));
        $startsAt = CarbonImmutable::instance($reservation->starts_at);
        $endsAt = CarbonImmutable::instance($reservation->ends_at);
        $overdue = false;

        if ($custodyLines->isNotEmpty()) {
            /** @var CarbonInterface|null $firstIssuedAt */
            $firstIssuedAt = $custodyLines->pluck('issued_at')->filter()->min();

            if ($firstIssuedAt !== null && $firstIssuedAt < $startsAt) {
                $startsAt = CarbonImmutable::instance($firstIssuedAt);
            }

            if ($window->now > $endsAt) {
                $endsAt = $window->now;
                $overdue = $custodyLines->contains(fn (ReservationItem $line): bool => $line->status === ReservationItemStatus::Issued);
            }
        }

        if ($startsAt >= $window->endsAt || $endsAt <= $window->startsAt) {
            return null;
        }

        $production = $reservation->relationLoaded('production') ? $reservation->production : null;
        $vehicle = $reservation->relationLoaded('vehicle') ? $reservation->vehicle : null;

        return [
            'id' => "reservation:{$reservation->id}:{$rowId}",
            'row_id' => $rowId,
            'reservation_id' => $reservation->id,
            'title' => $canViewDetails ? $reservation->title : 'Réservé',
            'status' => $reservation->status->value,
            'starts_at' => $startsAt->toIso8601ZuluString(),
            'ends_at' => $endsAt->toIso8601ZuluString(),
            'booked_ends_at' => CarbonImmutable::instance($reservation->ends_at)->toIso8601ZuluString(),
            'kind' => $overdue ? 'overdue' : 'reservation',
            'can_view_details' => $canViewDetails,
            'responsible' => $reservation->responsibleUser?->name,
            'production' => $canViewDetails && $showProductions && $production !== null
                ? ['id' => $production->id, 'code' => $production->code, 'name' => $production->name]
                : null,
            'vehicle' => $canViewDetails && $showVehicles && $vehicle !== null
                ? ['id' => $vehicle->id, 'plate' => $vehicle->plate]
                : null,
            'items_count' => $lines->count(),
            'open_ended' => false,
            ...$window->position($startsAt, $endsAt),
        ];
    }

    /**
     * Equipment in maintenance (until the latest expected return of its open issues, or until now while it is
     * still out on that day; open-ended without one or once that day has passed, as the equipment is still not
     * back) and preventive work scheduled on a day: an open work order, or the next due date of an active plan
     * (of the item or of its category) that has no open work order for the item yet, however far away it is,
     * followed by the forecast of its later occurrences when it repeats by months.
     * No issue or plan detail is exposed: any member may read the planning.
     *
     * @param  list<PlanningResource>  $resources
     * @return list<PlanningBar>
     */
    private function maintenanceBars(Station $station, array $resources, PlanningWindow $window): array
    {
        /** @var array<string, EquipmentItem> $equipment */
        $equipment = [];
        /** @var array<string, list<PlanningResource>> $resourcesByEquipment */
        $resourcesByEquipment = [];

        foreach ($resources as $resource) {
            foreach ($resource->equipment as $item) {
                $equipment[$item->id] = $item;
                $resourcesByEquipment[$item->id][] = $resource;
            }
        }

        if ($equipment === []) {
            return [];
        }

        $bars = [];

        foreach ($this->maintenancePeriods($station, $equipment, $window) as $itemId => $periods) {
            $item = $equipment[$itemId];

            foreach ($periods as $period) {
                $position = $window->position($period['starts_at'], $period['ends_at']);

                foreach ($resourcesByEquipment[$item->id] as $resource) {
                    $bars[] = [
                        'id' => "{$period['key']}:{$resource->row['id']}",
                        'row_id' => $resource->row['id'],
                        'reservation_id' => null,
                        'title' => ($resource->prefixMaintenance ? "{$item->asset_tag} · {$period['title']}" : $period['title'])
                            .($resource->chassisId !== null && $item->id !== $resource->chassisId && $period['status'] === 'maintenance' ? ' — le véhicule part sans' : ''),
                        'status' => $period['status'],
                        'starts_at' => $period['starts_at']->toIso8601ZuluString(),
                        'ends_at' => $period['ends_at']->toIso8601ZuluString(),
                        'booked_ends_at' => null,
                        'kind' => 'maintenance',
                        'can_view_details' => false,
                        'responsible' => null,
                        'production' => null,
                        'vehicle' => null,
                        'items_count' => 1,
                        'open_ended' => $period['open_ended'],
                        ...$position,
                        'clipped_end' => $period['open_ended'] || $position['clipped_end'],
                    ];
                }
            }
        }

        return $bars;
    }

    /**
     * The maintenance periods of the given equipment that touch the window, by equipment id (equipment without
     * any is left out).
     *
     * @param  array<string, EquipmentItem>  $equipment  keyed by id, with at least id and lifecycle_status
     * @return array<string, list<array{key: string, status: string, title: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, open_ended: bool}>>
     */
    private function maintenancePeriods(Station $station, array $equipment, PlanningWindow $window): array
    {
        if ($equipment === []) {
            return [];
        }

        $issues = EquipmentIssue::query()
            ->where('station_id', $station->id)
            ->whereIn('equipment_item_id', array_keys($equipment))
            ->where('status', EquipmentIssueStatus::Open)
            ->get(['id', 'equipment_item_id', 'maintenance_plan_id', 'type', 'opened_at', 'expected_back_on', 'scheduled_for'])
            ->groupBy('equipment_item_id');
        $plans = MaintenancePlan::query()
            ->where('station_id', $station->id)
            ->where('is_active', true)
            ->whereNotNull('next_due_on')
            ->get(['id', 'equipment_item_id', 'equipment_category_id', 'interval_months', 'next_due_on']);
        $categoryIds = $plans->whereNotNull('equipment_category_id')->isEmpty()
            ? []
            : EquipmentItem::query()->whereKey(array_keys($equipment))->pluck('equipment_category_id', 'id')->all();
        $periodsByEquipment = [];

        foreach ($equipment as $item) {
            /** @var EloquentCollection<int, EquipmentIssue> $openIssues */
            $openIssues = $issues->get($item->id, new EloquentCollection);
            $periods = [];

            if ($item->lifecycle_status === EquipmentLifecycleStatus::Maintenance) {
                /** @var CarbonInterface|null $openedAt */
                $openedAt = $openIssues->pluck('opened_at')->filter()->min();
                /** @var CarbonInterface|null $expectedBackOn */
                $expectedBackOn = $openIssues->pluck('expected_back_on')->filter()->max();
                $backAt = $expectedBackOn === null ? null : $window->localDay($expectedBackOn->toDateString());
                $late = $expectedBackOn !== null
                    && $expectedBackOn->toDateString() < $window->now->setTimezone($window->timezone)->toDateString();
                $openEnded = $backAt === null || $late;
                $periods[] = [
                    'key' => "maintenance:{$item->id}",
                    'status' => 'maintenance',
                    'title' => match (true) {
                        $expectedBackOn === null => 'En maintenance · retour non planifié',
                        $late => 'En maintenance · retour prévu le '.$expectedBackOn->format('d.m.Y').' (en retard)',
                        default => 'En maintenance · retour prévu le '.$expectedBackOn->format('d.m.Y'),
                    },
                    'starts_at' => $openedAt === null ? $window->startsAt : CarbonImmutable::instance($openedAt),
                    'ends_at' => $backAt === null || $late ? $window->endsAt->max($window->now) : $backAt->max($window->now),
                    'open_ended' => $openEnded,
                ];
            } else {
                foreach ($openIssues as $issue) {
                    if ($issue->type !== EquipmentIssueType::Preventive || $issue->scheduled_for === null) {
                        continue;
                    }

                    $day = $window->localDay($issue->scheduled_for->toDateString());
                    $periods[] = [
                        'key' => "preventive:{$issue->id}",
                        'status' => 'preventive',
                        'title' => 'Entretien préventif prévu',
                        'starts_at' => $day,
                        'ends_at' => $window->localDay(CarbonImmutable::parse($issue->scheduled_for->toDateString())->addDay()->toDateString()),
                        'open_ended' => false,
                    ];
                }

                $openPlanIds = $openIssues
                    ->where('type', EquipmentIssueType::Preventive)
                    ->pluck('maintenance_plan_id')
                    ->filter()
                    ->all();

                foreach ($plans as $plan) {
                    $concernsItem = $plan->equipment_item_id === null
                        ? $plan->equipment_category_id === ($categoryIds[$item->id] ?? null)
                        : $plan->equipment_item_id === $item->id;

                    if (! $concernsItem || $plan->next_due_on === null) {
                        continue;
                    }

                    foreach ($this->planOccurrences($plan, $window) as $occurrence => $day) {
                        // The open work order of the plan already stands for its next due date.
                        if ($occurrence === 0 && in_array($plan->id, $openPlanIds, true)) {
                            continue;
                        }

                        $periods[] = [
                            'key' => "plan:{$plan->id}:{$item->id}:{$occurrence}",
                            'status' => 'preventive',
                            'title' => $occurrence === 0 ? 'Entretien préventif prévu' : 'Entretien préventif prévu (prévisionnel)',
                            'starts_at' => $window->localDay($day->toDateString()),
                            'ends_at' => $window->localDay($day->addDay()->toDateString()),
                            'open_ended' => false,
                        ];
                    }
                }
            }

            $periods = array_values(array_filter(
                $periods,
                fn (array $period): bool => $period['starts_at'] < $window->endsAt && $period['ends_at'] > $window->startsAt,
            ));

            if ($periods !== []) {
                $periodsByEquipment[$item->id] = $periods;
            }
        }

        return $periodsByEquipment;
    }

    /**
     * Ids of the equipment of the station with a maintenance bar in the window: the rows of the maintenance
     * filter. Worked out from the same periods as the bars, so a listed row always has something to show.
     *
     * @return list<string>
     */
    private function maintenanceEquipmentIds(Station $station, PlanningWindow $window): array
    {
        $equipment = $station->equipmentItems()
            ->whereIn('lifecycle_status', [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance])
            ->get(['id', 'lifecycle_status'])
            ->keyBy('id')
            ->all();

        return array_map('strval', array_keys($this->maintenancePeriods($station, $equipment, $window)));
    }

    /**
     * The due days of a plan that can fall in the window: its next due date (occurrence 0, whenever it is) and,
     * for a plan repeating by months, the following ones as if each were done on its due day. Those are a
     * forecast: the real date restarts from the day the work is done (RollMaintenancePlanForward).
     *
     * @return array<int, CarbonImmutable> keyed by occurrence number
     */
    private function planOccurrences(MaintenancePlan $plan, PlanningWindow $window): array
    {
        $nextDueOn = CarbonImmutable::parse($plan->next_due_on?->toDateString());
        $lastDay = $window->endsAt->setTimezone($window->timezone)->toDateString();
        $firstDay = $window->startsAt->setTimezone($window->timezone)->toDateString();
        $occurrences = [0 => $nextDueOn];

        if ($plan->interval_months === null) {
            return $occurrences;
        }

        for ($occurrence = 1; $occurrence <= 1200; $occurrence++) {
            $day = $nextDueOn->addMonthsNoOverflow($occurrence * $plan->interval_months);

            if ($day->toDateString() > $lastDay) {
                break;
            }

            if ($day->toDateString() >= $firstDay) {
                $occurrences[$occurrence] = $day;
            }
        }

        return $occurrences;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  LengthAwarePaginator<int, TModel>  $paginator
     * @param  list<PlanningResource>  $resources
     * @return LengthAwarePaginator<int, PlanningRow>
     */
    private function withRows(LengthAwarePaginator $paginator, array $resources): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, PlanningRow> $rows */
        $rows = $paginator->setCollection(collect(array_map(fn (PlanningResource $resource): array => $resource->row, $resources)));

        return $rows;
    }

    /**
     * Productions the viewer works on (creator, lead or crew): ReservationPolicy::view lets them open every
     * reservation of these productions, so their bars keep their details. One query, whatever the number of bars.
     *
     * @return array<string, true>
     */
    private function followedProductionIds(Station $station, User $viewer): array
    {
        $ids = $station->productions()
            ->where(fn (Builder $query) => $query
                ->where('created_by_id', $viewer->id)
                ->orWhere('lead_user_id', $viewer->id)
                ->orWhereHas('crew', fn (Builder $query) => $query->whereKey($viewer->id)))
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return array_fill_keys($ids, true);
    }

    /**
     * Search wildcards are escaped with "!" so the LIKE filter behaves the same on SQLite and MySQL.
     */
    private function likePattern(?string $search): ?string
    {
        return $search === null || $search === ''
            ? null
            : '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
    }

    /** @return list<string> */
    private static function blockingReservationStatuses(): array
    {
        return [
            ReservationStatus::Requested->value,
            ReservationStatus::Approved->value,
            ReservationStatus::CheckedOut->value,
            ReservationStatus::ReturnPending->value,
        ];
    }

    /** @return list<string> */
    private static function blockingItemStatuses(): array
    {
        return [
            ReservationItemStatus::Reserved->value,
            ReservationItemStatus::Issued->value,
            ReservationItemStatus::ReturnReported->value,
        ];
    }

    /** @return list<string> */
    private static function custodyItemStatuses(): array
    {
        return [
            ReservationItemStatus::Issued->value,
            ReservationItemStatus::ReturnReported->value,
        ];
    }
}
