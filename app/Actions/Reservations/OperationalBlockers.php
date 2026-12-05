<?php

namespace App\Actions\Reservations;

use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Station;
use Carbon\CarbonInterface;

/**
 * The equipment that cannot be booked for a period starting at a given moment, whatever its bookings.
 *
 * Retired and missing equipment is never bookable. Equipment in maintenance is bookable again from the
 * expected return date of its open issue; without such a date nobody knows when it will be back.
 * Custody (checked out, pending inspection) is deliberately ignored: it is a matter of booked periods.
 * The chassis of an archived van is not bookable either until the van is restored.
 *
 * ReservationAvailabilityService::operationalBlockers gives the French reasons; the van loadout rule
 * (VehicleLoadoutAvailability) needs the kind of blocker and the expected return date as well.
 *
 * @phpstan-type OperationalBlocker array{reason: 'archived_vehicle'|'retired'|'missing'|'maintenance', label: string, expected_back_on: CarbonInterface|null}
 */
class OperationalBlockers
{
    public function __construct(private IndivisibleKitMembership $memberships) {}

    /**
     * @param  iterable<EquipmentItem>  $equipment
     * @return array<string, OperationalBlocker> Keyed by equipment id; `label` is lowercase, without final period.
     */
    public function forPeriodStartingAt(Station $station, iterable $equipment, CarbonInterface $startsAt): array
    {
        $blockers = [];
        $inMaintenance = [];
        $equipment = collect($equipment);
        $archivedChassis = $this->memberships->archivedVehicleChassis(
            $station,
            $equipment->map(fn (EquipmentItem $item): string => (string) $item->id)->values()->all(),
        );

        foreach ($equipment as $item) {
            if (isset($archivedChassis[$item->id])) {
                $blockers[$item->id] = ['reason' => 'archived_vehicle', 'label' => "véhicule {$archivedChassis[$item->id]} archivé", 'expected_back_on' => null];
            } elseif ($item->lifecycle_status === EquipmentLifecycleStatus::Retired) {
                $blockers[$item->id] = ['reason' => 'retired', 'label' => 'retiré du service', 'expected_back_on' => null];
            } elseif ($item->lifecycle_status === EquipmentLifecycleStatus::Missing) {
                $blockers[$item->id] = ['reason' => 'missing', 'label' => 'signalé comme manquant', 'expected_back_on' => null];
            } elseif ($item->lifecycle_status === EquipmentLifecycleStatus::Maintenance) {
                $inMaintenance[] = $item->id;
            }
        }

        if ($inMaintenance === []) {
            return $blockers;
        }

        $expectedBackOn = $this->expectedBackOn($station, $inMaintenance);
        $startsOn = $startsAt->toImmutable()->setTimezone($station->timezone)->toDateString();

        foreach ($inMaintenance as $equipmentId) {
            $backOn = $expectedBackOn[$equipmentId] ?? null;

            if ($backOn === null) {
                $blockers[$equipmentId] = ['reason' => 'maintenance', 'label' => 'en maintenance', 'expected_back_on' => null];
            } elseif ($startsOn < $backOn->toDateString()) {
                $blockers[$equipmentId] = ['reason' => 'maintenance', 'label' => 'en maintenance jusqu’au '.$backOn->format('d.m.Y'), 'expected_back_on' => $backOn];
            }
        }

        return $blockers;
    }

    /**
     * The latest expected return date of the open issues of each item (items without one are left out).
     *
     * @param  array<int, string>  $equipmentIds
     * @return array<string, CarbonInterface>
     */
    public function expectedBackOn(Station $station, array $equipmentIds): array
    {
        if ($equipmentIds === []) {
            return [];
        }

        return EquipmentIssue::query()
            ->where('station_id', $station->id)
            ->whereIn('equipment_item_id', $equipmentIds)
            ->where('status', EquipmentIssueStatus::Open)
            ->whereNotNull('expected_back_on')
            ->get(['equipment_item_id', 'expected_back_on'])
            ->groupBy('equipment_item_id')
            ->map(fn ($issues) => $issues->max('expected_back_on'))
            ->filter(fn (mixed $date): bool => $date instanceof CarbonInterface)
            ->mapWithKeys(fn (CarbonInterface $date, mixed $equipmentId): array => [(string) $equipmentId => $date])
            ->all();
    }
}
