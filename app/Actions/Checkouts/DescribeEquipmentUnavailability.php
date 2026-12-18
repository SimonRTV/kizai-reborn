<?php

namespace App\Actions\Checkouts;

use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;

/**
 * Explain, in French, why equipment cannot leave right now: which reservation still holds it and when it is due back,
 * or which lifecycle state keeps it at the depot. Used where the hard custody guard refuses a handover or a preparation.
 *
 * As in conflict summaries, the title of the holding reservation is only named to station managers and to the people
 * it concerns; anyone else reads « une autre réservation », with the due-back time kept.
 */
class DescribeEquipmentUnavailability
{
    /**
     * A full sentence naming the equipment, or null when it is active and available.
     */
    public function reason(EquipmentItem $equipment, Station $station, User $viewer): ?string
    {
        $label = "Le matériel {$equipment->asset_tag}";

        return match (true) {
            $equipment->lifecycle_status === EquipmentLifecycleStatus::Maintenance => "{$label} est en maintenance : il doit être remis en service avant de sortir.",
            $equipment->lifecycle_status === EquipmentLifecycleStatus::Missing => "{$label} est signalé perdu.",
            $equipment->lifecycle_status === EquipmentLifecycleStatus::Retired => "{$label} est hors service.",
            $equipment->custody_status === EquipmentCustodyStatus::CheckedOut => $this->heldBy($equipment, $station, $viewer, $label),
            $equipment->custody_status === EquipmentCustodyStatus::PendingInspection => $this->awaitingInspection($equipment, $station, $viewer, $label),
            default => null,
        };
    }

    private function heldBy(EquipmentItem $equipment, Station $station, User $viewer, string $label): string
    {
        $holder = $this->latestReservation($equipment, [ReservationItemStatus::Issued]);

        if ($holder === null) {
            return "{$label} est déjà sorti : enregistrez d’abord son retour.";
        }

        $dueBack = $holder->ends_at->copy()->setTimezone($station->timezone)->format('d.m.Y à H:i');

        return "{$label} est encore sorti avec {$this->name($holder, $station, $viewer)} (retour prévu le {$dueBack}) : enregistrez d’abord son retour.";
    }

    private function awaitingInspection(EquipmentItem $equipment, Station $station, User $viewer, string $label): string
    {
        $holder = $this->latestReservation($equipment, [ReservationItemStatus::ReturnReported]);

        return $holder === null
            ? "{$label} attend l’inspection de son retour."
            : "{$label} attend l’inspection de son retour ({$this->name($holder, $station, $viewer)}).";
    }

    private function name(Reservation $holder, Station $station, User $viewer): string
    {
        return $viewer->canInStation($station, StationCapability::OperateDesk) || $holder->concerns($viewer)
            ? "la réservation « {$holder->title} »"
            : 'une autre réservation';
    }

    /**
     * @param  list<ReservationItemStatus>  $statuses
     */
    private function latestReservation(EquipmentItem $equipment, array $statuses): ?Reservation
    {
        return ReservationItem::query()
            ->where('equipment_item_id', $equipment->id)
            ->whereIn('status', $statuses)
            ->with('reservation:id,title,ends_at,requested_by_id,responsible_user_id,production_id')
            ->latest('id')
            ->first()
            ?->reservation;
    }
}
