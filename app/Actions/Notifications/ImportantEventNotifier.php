<?php

namespace App\Actions\Notifications;

use App\Enums\EquipmentIssueType;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Notify station members about important material events through the template inbox.
 *
 * Each recipient gets one workspace notification (email only when they opted in to the category).
 * The context always carries the station id and the old notification kind so inbox views and the
 * notification opener can scope and route them.
 */
class ImportantEventNotifier
{
    public function __construct(private SendNotification $sendNotification) {}

    /**
     * @param  string|null  $loadoutNote  What the van leaves without (« Le véhicule … part sans : … »), appended to the message.
     */
    public function reservationNeedsApproval(Reservation $reservation, User $actor, ?string $loadoutNote = null): void
    {
        $reservation->loadMissing('station');

        $this->send(
            $this->stationMembersAllowedTo($reservation->station, $actor, StationCapability::ManageReservations),
            'reservations',
            $reservation->station,
            'Réservation à approuver',
            $this->withLoadoutNote("{$actor->name} demande « {$reservation->title} ».", $loadoutNote),
            route('reservations.show', $reservation->id, absolute: false),
            ['kind' => 'reservation_approval_requested', 'reservation_id' => $reservation->id],
        );
    }

    /**
     * @param  string|null  $loadoutNote  What the van leaves without (« Le véhicule … part sans : … »), appended to the message.
     */
    public function reservationStatusChanged(Reservation $reservation, User $actor, ?string $loadoutNote = null): void
    {
        $reservation->loadMissing(['station', 'requestedBy', 'responsibleUser']);

        [$title, $message] = match ($reservation->status) {
            ReservationStatus::Approved => ['Réservation approuvée', "{$actor->name} a approuvé « {$reservation->title} »."],
            ReservationStatus::Rejected => ['Réservation refusée', "{$actor->name} a refusé « {$reservation->title} »."],
            ReservationStatus::Cancelled => ['Réservation annulée', "{$actor->name} a annulé « {$reservation->title} »."],
            default => ['Statut de réservation modifié', "Le statut de « {$reservation->title} » a changé."],
        };

        $this->send(
            $this->participants($reservation->station, [$reservation->requestedBy, $reservation->responsibleUser], $actor),
            'reservations',
            $reservation->station,
            $title,
            $this->withLoadoutNote($message, $loadoutNote),
            route('reservations.show', $reservation->id, absolute: false),
            [
                'kind' => 'reservation_status_changed',
                'reservation_id' => $reservation->id,
                'status' => $reservation->status->value,
            ],
        );
    }

    /**
     * Tell the crew of an upcoming reservation that one of its items has just been taken out of service. A fitted
     * item booked with its van does not hold the van back (VehicleLoadoutAvailability): the crew is told the van
     * leaves without it rather than asked to change the booking.
     */
    public function reservationEquipmentUnavailable(Reservation $reservation, EquipmentItem $equipmentItem, User $actor, ?CarbonInterface $expectedBackOn = null): void
    {
        $reservation->loadMissing(['station', 'requestedBy', 'responsibleUser']);

        $expectedBack = $expectedBackOn === null
            ? ''
            : " Retour prévu le {$expectedBackOn->format('d.m.Y')}.";
        $van = Vehicle::query()
            ->where('station_id', $reservation->station_id)
            ->where('equipment_item_id', '!=', $equipmentItem->id)
            ->whereIn('kit_id', $reservation->items()
                ->where('equipment_item_id', $equipmentItem->id)
                ->whereNotNull('source_kit_id')
                ->select('source_kit_id'))
            ->first(['id', 'plate']);
        $advice = $van === null
            ? 'Adaptez la réservation ou contactez un responsable.'
            : "Le véhicule {$van->plate} partira sans.";

        $this->send(
            $this->participants($reservation->station, [$reservation->requestedBy, $reservation->responsibleUser], $actor),
            'reservations',
            $reservation->station,
            'Matériel réservé indisponible',
            "{$equipmentItem->asset_tag} · {$equipmentItem->name}, réservé pour « {$reservation->title} », est parti en maintenance.{$expectedBack} {$advice}",
            route('reservations.show', $reservation->id, absolute: false),
            [
                'kind' => 'reservation_equipment_unavailable',
                'reservation_id' => $reservation->id,
                'equipment_item_id' => $equipmentItem->id,
            ],
        );
    }

    /**
     * Tell the station managers and the people of the reservation (except the actor) that its end was pushed back.
     */
    public function reservationExtended(Reservation $reservation, User $actor, CarbonInterface $previousEndsAt): void
    {
        $reservation->loadMissing(['station', 'requestedBy', 'responsibleUser']);

        $newEnd = $reservation->ends_at->copy()->setTimezone($reservation->station->timezone)->format('d.m.Y H:i');
        $previousEnd = $previousEndsAt->copy()->setTimezone($reservation->station->timezone)->format('d.m.Y H:i');

        $this->send(
            $this->stationMembersAllowedTo($reservation->station, $actor, StationCapability::ManageReservations)
                ->merge($this->participants($reservation->station, [$reservation->requestedBy, $reservation->responsibleUser], $actor))
                ->unique('id')
                ->values(),
            'reservations',
            $reservation->station,
            'Réservation prolongée',
            "{$actor->name} a prolongé « {$reservation->title} » jusqu’au {$newEnd} (fin prévue le {$previousEnd}).",
            route('reservations.show', $reservation->id, absolute: false),
            ['kind' => 'reservation_extended', 'reservation_id' => $reservation->id],
        );
    }

    /**
     * Tell the responsible person of a reservation that a manager knowingly let another booking overlap it on the
     * same equipment (approval or extension with a conflict override). The other booking is not named: it may
     * belong to people the recipient may not see.
     */
    public function reservationConflictOverridden(Reservation $impactedReservation, User $actor): void
    {
        $impactedReservation->loadMissing(['station', 'responsibleUser']);

        $this->send(
            $this->participants($impactedReservation->station, [$impactedReservation->responsibleUser], $actor),
            'reservations',
            $impactedReservation->station,
            'Conflit de réservation accepté',
            "Un responsable a accepté qu’une autre réservation utilise du matériel de « {$impactedReservation->title} » sur une période qui se chevauche. Vérifiez la disponibilité avant la remise.",
            route('reservations.show', $impactedReservation->id, absolute: false),
            ['kind' => 'reservation_conflict_overridden', 'reservation_id' => $impactedReservation->id],
        );
    }

    /**
     * Tell the station managers that a self-reported return waits for their inspection.
     */
    public function returnAwaitingInspection(Reservation $reservation, User $actor): void
    {
        $reservation->loadMissing('station');

        $this->send(
            $this->stationMembersAllowedTo($reservation->station, $actor, StationCapability::OperateDesk),
            'operations',
            $reservation->station,
            'Retour à inspecter',
            "{$actor->name} a signalé le retour du matériel de « {$reservation->title} ».",
            route('reservations.show', $reservation->id, absolute: false),
            ['kind' => 'return_awaiting_inspection', 'reservation_id' => $reservation->id],
        );
    }

    public function equipmentIssueOpened(EquipmentIssue $issue, User $actor): void
    {
        $issue->loadMissing(['station', 'equipmentItem']);

        $assetTag = $issue->equipmentItem->asset_tag;
        $message = match ($issue->type) {
            EquipmentIssueType::Damage => "Dommage signalé pour {$assetTag}.",
            EquipmentIssueType::Missing => "Matériel manquant signalé pour {$assetTag}.",
            EquipmentIssueType::Maintenance => "Maintenance démarrée pour {$assetTag}.",
            EquipmentIssueType::Preventive => "Entretien préventif à effectuer pour {$assetTag}.",
        };

        $this->send(
            $this->stationMembersAllowedTo($issue->station, $actor, StationCapability::ManageMaintenance),
            'equipment',
            $issue->station,
            'Nouvel incident matériel',
            $message,
            route('issues.index', ['status' => 'open'], absolute: false),
            ['kind' => 'equipment_issue_opened', 'issue_id' => $issue->id],
        );
    }

    public function equipmentIssueStatusChanged(EquipmentIssue $issue, User $actor): void
    {
        $issue->loadMissing(['station', 'equipmentItem', 'openedBy', 'reservation.requestedBy', 'reservation.responsibleUser']);

        $this->send(
            $this->participants($issue->station, [
                $issue->openedBy,
                $issue->reservation?->requestedBy,
                $issue->reservation?->responsibleUser,
            ], $actor),
            'equipment',
            $issue->station,
            'Incident résolu',
            "L’incident concernant {$issue->equipmentItem->asset_tag} a été résolu.",
            route('equipment.show', $issue->equipment_item_id, absolute: false),
            [
                'kind' => 'equipment_issue_resolved',
                'issue_id' => $issue->id,
                'equipment_item_id' => $issue->equipment_item_id,
                'status' => $issue->status->value,
            ],
        );
    }

    /**
     * Tell members they were made responsible for an issue (the repair or its follow-up).
     *
     * @param  Collection<int, User>  $assignees
     */
    public function equipmentIssueAssigned(EquipmentIssue $issue, Collection $assignees, User $actor): void
    {
        $issue->loadMissing(['station', 'equipmentItem']);
        $equipment = "{$issue->equipmentItem->asset_tag} · {$issue->equipmentItem->name}";

        $this->send(
            $this->participants($issue->station, $assignees->all(), $actor),
            'equipment',
            $issue->station,
            $issue->type->isMaintenanceWork() ? 'Maintenance assignée' : 'Incident assigné',
            match ($issue->type) {
                EquipmentIssueType::Maintenance => "{$actor->name} vous a assigné la maintenance de {$equipment}.",
                EquipmentIssueType::Preventive => "{$actor->name} vous a assigné l’entretien préventif de {$equipment}.",
                default => "{$actor->name} vous a assigné l’incident « {$issue->type->label()} » concernant {$equipment}.",
            },
            route('issues.index', ['assigned' => 'me'], absolute: false),
            [
                'kind' => 'equipment_issue_assigned',
                'issue_id' => $issue->id,
                'equipment_item_id' => $issue->equipment_item_id,
            ],
        );
    }

    /**
     * Alias kept for the old service method name.
     */
    public function equipmentIssueResolved(EquipmentIssue $issue, User $actor): void
    {
        $this->equipmentIssueStatusChanged($issue, $actor);
    }

    /**
     * Tell the station managers that a colleague reported a problem on equipment (a new issue or a
     * complement to the open one). The equipment stays in service until a manager triages it.
     */
    public function equipmentIssueReported(EquipmentIssue $issue, User $actor, bool $appended = false): void
    {
        $issue->loadMissing(['station', 'equipmentItem']);

        $equipment = "{$issue->equipmentItem->asset_tag} · {$issue->equipmentItem->name}";

        $this->send(
            $this->stationMembersAllowedTo($issue->station, $actor, StationCapability::ManageMaintenance),
            'equipment',
            $issue->station,
            'Problème signalé sur du matériel',
            $appended
                ? "{$actor->name} complète le signalement en cours pour {$equipment}."
                : "{$actor->name} signale un problème sur {$equipment}.",
            route('issues.index', ['status' => 'open'], absolute: false),
            [
                'kind' => 'equipment_issue_reported',
                'issue_id' => $issue->id,
                'equipment_item_id' => $issue->equipment_item_id,
            ],
        );
    }

    /**
     * Tell the equipment desk (managers and technicians), once per plan and run, that preventive maintenance has come due.
     *
     * @param  int  $issuesCount  the number of preventive issues just opened for the plan
     * @param  User|null  $actor  the manager who triggered the run, if any (not notified)
     * @param  Collection<int, User>|null  $assignees  the responsible people of the plan the work orders were assigned to: told so, whatever their role
     */
    public function maintenanceDue(MaintenancePlan $plan, int $issuesCount, ?User $actor = null, ?Collection $assignees = null): void
    {
        $plan->loadMissing('station');

        $recipients = $plan->station->users()
            ->wherePivotIn('role', $plan->station->rolesAllowedTo(StationCapability::ManageMaintenance))
            ->when($actor !== null, fn ($query) => $query->whereKeyNot($actor?->id))
            ->whereNull('users.disabled_at')
            ->orderBy('users.id')
            ->get()
            ->values();
        $assignees = ($assignees ?? collect())
            ->filter(fn (User $user): bool => $user->isActive() && ! $user->is($actor))
            ->unique('id')
            ->values();
        $dueOn = $plan->next_due_on === null ? '' : " Échéance : {$plan->next_due_on->format('d.m.Y')}.";
        $message = ($issuesCount > 1
            ? "« {$plan->name} » est à prévoir pour {$issuesCount} matériels."
            : "« {$plan->name} » est à prévoir pour 1 matériel.").$dueOn;
        $context = ['kind' => 'maintenance_due', 'plan_id' => $plan->id, 'issues_count' => $issuesCount];

        $this->send(
            $recipients->reject(fn (User $user): bool => $assignees->contains('id', $user->id))->values(),
            'equipment',
            $plan->station,
            'Entretien à prévoir',
            $message,
            route('maintenance.index', absolute: false),
            $context,
        );
        $this->send(
            $assignees,
            'equipment',
            $plan->station,
            'Entretien à prévoir',
            "{$message} Vous en êtes responsable.",
            route('issues.index', ['assigned' => 'me'], absolute: false),
            $context,
        );
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @param  array<string, string|int>  $context
     */
    private function send(Collection $recipients, string $category, Station $station, string $title, string $message, string $actionPath, array $context): void
    {
        foreach ($recipients as $recipient) {
            $this->sendNotification->handle(
                $recipient,
                $category,
                $title,
                "[{$station->name}] {$message}",
                $actionPath,
                true,
                ['station_id' => $station->id, ...$context],
            );
        }
    }

    private function withLoadoutNote(string $message, ?string $loadoutNote): string
    {
        return $loadoutNote === null || $loadoutNote === '' ? $message : "{$message} {$loadoutNote}";
    }

    /**
     * Active members whose role holds the capability in the station, excluding the actor.
     *
     * @return Collection<int, User>
     */
    private function stationMembersAllowedTo(Station $station, User $actor, StationCapability $capability): Collection
    {
        return $station->users()
            ->wherePivotIn('role', $station->rolesAllowedTo($capability))
            ->whereKeyNot($actor->id)
            ->whereNull('users.disabled_at')
            ->orderBy('users.id')
            ->get()
            ->values();
    }

    /**
     * Distinct, active participants excluding the actor and anyone no longer a member of the station.
     *
     * @param  array<int, User|null>  $users
     * @return Collection<int, User>
     */
    private function participants(Station $station, array $users, User $actor): Collection
    {
        $candidates = collect($users)
            ->filter(fn (?User $user): bool => $user !== null && ! $user->is($actor) && $user->isActive())
            ->unique('id')
            ->values();

        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $memberIds = $station->users()->whereKey($candidates->pluck('id'))->pluck('users.id')->all();

        return $candidates
            ->filter(fn (User $user): bool => in_array($user->id, $memberIds, true))
            ->values();
    }
}
