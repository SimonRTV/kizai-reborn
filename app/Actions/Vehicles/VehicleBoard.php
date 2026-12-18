<?php

namespace App\Actions\Vehicles;

use App\Actions\Maintenance\MaintenancePlanSchedule;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\Kit;
use App\Models\MaintenancePlan;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Where each van of a list stands now: its status, the reservation that holds it now, the next one,
 * and its next preventive maintenance due date.
 *
 * Status, in order of precedence: the chassis lifecycle (maintenance, missing, retired), its custody
 * (checked out, pending inspection), a reservation whose period is running ("reserved"), else available.
 * Reservation titles and people are masked as "Réservé" for members they do not concern.
 * `left_out_fitted_items` lists the fitted items the van would leave without now (VehicleLoadoutAvailability):
 * they do not change its status, an available van is shown « Disponible · dotation incomplète ».
 *
 * @phpstan-import-type LeftOutFittedItem from VehicleLoadoutAvailability
 */
class VehicleBoard
{
    public function __construct(private VehicleLoadoutAvailability $loadouts) {}

    /** @var list<ReservationStatus> */
    private const BLOCKING_STATUSES = [ReservationStatus::Requested, ReservationStatus::Approved, ReservationStatus::CheckedOut, ReservationStatus::ReturnPending];

    /** @var list<ReservationItemStatus> */
    private const HELD_LINE_STATUSES = [ReservationItemStatus::Reserved, ReservationItemStatus::Issued, ReservationItemStatus::ReturnReported];

    /**
     * @param  Collection<int, Vehicle>  $vehicles  With `equipmentItem` loaded.
     * @return array<string, array{status: string, left_out_fitted_items: list<LeftOutFittedItem>, current_reservation: array<string, mixed>|null, next_reservation: array<string, mixed>|null, next_maintenance: array{id: int, name: string, next_due_on: string|null, next_due_km: int|null}|null}>
     */
    public function handle(Station $station, Collection $vehicles, User $viewer): array
    {
        if ($vehicles->isEmpty()) {
            return [];
        }

        $canManage = $viewer->canInStation($station, StationCapability::OperateDesk);
        $vehicles->loadMissing(['kit.equipmentItems', 'kit.vehicle:id,kit_id,equipment_item_id,plate']);
        $leftOutByKit = $this->loadouts->blockedNowByKit($station, $vehicles->pluck('kit')->filter(fn (?Kit $kit): bool => $kit !== null && $kit->archived_at === null));
        $chassisIds = $vehicles->pluck('equipment_item_id')->all();
        $reservations = $this->openReservations($station, $chassisIds);
        $plans = $this->maintenancePlans($station, $vehicles);
        $now = now();
        $today = CarbonImmutable::now($station->timezone)->toDateString();
        $board = [];

        foreach ($vehicles as $vehicle) {
            $chassis = $vehicle->equipmentItem;
            $held = $reservations->filter(fn (Reservation $reservation): bool => $reservation->items->contains('equipment_item_id', $chassis->id))->values();
            $current = $held->first(fn (Reservation $reservation): bool => $reservation->items->contains(
                fn (ReservationItem $line): bool => $line->equipment_item_id === $chassis->id && $line->status !== ReservationItemStatus::Reserved,
            )) ?? $held->first(fn (Reservation $reservation): bool => $reservation->starts_at <= $now && $reservation->ends_at > $now);
            $next = $held->first(fn (Reservation $reservation): bool => $reservation->starts_at > $now && $reservation->id !== $current?->id);
            $plan = $this->mostUrgentPlan($plans->filter(fn (MaintenancePlan $plan): bool => $plan->equipment_item_id === $chassis->id
                || ($plan->equipment_item_id === null && $plan->equipment_category_id === $chassis->equipment_category_id)), $vehicle, $today);

            $board[$vehicle->id] = [
                'status' => match (true) {
                    $chassis->lifecycle_status !== EquipmentLifecycleStatus::Active => $chassis->lifecycle_status->value,
                    $chassis->custody_status !== EquipmentCustodyStatus::Available => $chassis->custody_status->value,
                    $current !== null => 'reserved',
                    default => 'available',
                },
                'left_out_fitted_items' => $vehicle->kit_id === null ? [] : ($leftOutByKit[$vehicle->kit_id] ?? []),
                'current_reservation' => $current === null ? null : $this->summary($current, $viewer, $canManage),
                'next_reservation' => $next === null ? null : $this->summary($next, $viewer, $canManage),
                'next_maintenance' => $plan === null ? null : [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'next_due_on' => $plan->next_due_on?->toDateString(),
                    'next_due_km' => $plan->next_due_km,
                ],
            ];
        }

        return $board;
    }

    /**
     * A reservation as shown on a van card; unrelated members only see that the van is taken, and the
     * production is only named for people allowed to see the productions of the station.
     *
     * @return array{id: string, title: string, status: string, starts_at: string, ends_at: string, can_view_details: bool, responsible_user: array{id: int, name: string}|null, production: array{id: string, name: string}|null}
     */
    public function summary(Reservation $reservation, User $viewer, bool $canManage): array
    {
        $canViewDetails = $canManage || $reservation->concerns($viewer);
        $production = $reservation->production;

        return [
            'id' => $reservation->id,
            'title' => $canViewDetails ? $reservation->title : 'Réservé',
            'status' => $reservation->status->value,
            'starts_at' => $reservation->starts_at->toIso8601String(),
            'ends_at' => $reservation->ends_at->toIso8601String(),
            'can_view_details' => $canViewDetails,
            'responsible_user' => $canViewDetails && $reservation->responsibleUser !== null
                ? ['id' => $reservation->responsibleUser->id, 'name' => $reservation->responsibleUser->name]
                : null,
            'production' => $production !== null && $viewer->can('viewAny', Production::class)
                ? ['id' => $production->id, 'name' => $production->name]
                : null,
        ];
    }

    /**
     * Open reservations holding one of the chassis now or later, oldest start first.
     *
     * @param  array<int, string>  $chassisIds
     * @return Collection<int, Reservation>
     */
    private function openReservations(Station $station, array $chassisIds): Collection
    {
        return $station->reservations()
            ->whereIn('status', self::BLOCKING_STATUSES)
            ->where(fn (Builder $query) => $query
                ->where('ends_at', '>', now())
                ->orWhereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending]))
            ->whereHas('items', fn (Builder $query) => $query
                ->whereIn('equipment_item_id', $chassisIds)
                ->whereIn('status', self::HELD_LINE_STATUSES))
            ->with([
                'items' => fn ($query) => $query->whereIn('equipment_item_id', $chassisIds)->whereIn('status', self::HELD_LINE_STATUSES),
                'production:id,name',
                'responsibleUser:id,name',
            ])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * The plan to show on a van card: overdue first (by date or by the van's odometer), then due soon, then
     * scheduled; within a group the earliest date, then the fewest kilometres left.
     *
     * @param  Collection<int, MaintenancePlan>  $plans
     * @param  string  $today  Today's date (Y-m-d) in the station's timezone.
     */
    private function mostUrgentPlan(Collection $plans, Vehicle $vehicle, string $today): ?MaintenancePlan
    {
        return $plans
            ->sortBy(function (MaintenancePlan $plan) use ($vehicle, $today): array {
                $date = $plan->next_due_on?->toDateString();
                $kmLeft = $plan->next_due_km === null ? null : $plan->next_due_km - $vehicle->odometer_km;
                $leadLimit = CarbonImmutable::parse($today)->addDays($plan->lead_days)->toDateString();
                $urgency = match (true) {
                    ($date !== null && $date < $today) || ($kmLeft !== null && $kmLeft <= 0) => 0,
                    ($date !== null && $date <= $leadLimit) || ($kmLeft !== null && $kmLeft <= MaintenancePlanSchedule::KM_MARGIN) => 1,
                    $date !== null || $kmLeft !== null => 2,
                    default => 3,
                };

                return [$urgency, $date ?? '9999-12-31', $kmLeft ?? PHP_INT_MAX];
            })
            ->first();
    }

    /**
     * Active maintenance plans of the chassis (or of their category), soonest due first.
     *
     * @param  Collection<int, Vehicle>  $vehicles
     * @return Collection<int, MaintenancePlan>
     */
    private function maintenancePlans(Station $station, Collection $vehicles): Collection
    {
        $chassisIds = $vehicles->pluck('equipment_item_id')->all();
        $categoryIds = $vehicles->pluck('equipmentItem.equipment_category_id')->filter()->unique()->values()->all();

        return $station->maintenancePlans()
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereIn('equipment_item_id', $chassisIds)
                ->orWhereIn('equipment_category_id', $categoryIds))
            ->orderByRaw('next_due_on is null')
            ->orderBy('next_due_on')
            ->get();
    }
}
