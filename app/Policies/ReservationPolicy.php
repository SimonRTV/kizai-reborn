<?php

namespace App\Policies;

use App\Enums\HandoffMode;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\Reservation;
use App\Models\User;

class ReservationPolicy
{
    public const VIEW = 'reservations.view';

    public const CREATE = 'reservations.create';

    public const APPROVE = 'reservations.approve';

    public const HANDOFF = 'reservations.handoff';

    public const RETURN = 'reservations.return';

    public const INSPECT_RETURNS = 'reservations.inspect_returns';

    public const CHECKOUTS_CREATE = 'checkouts.create';

    /** @var list<string> */
    public const PERMISSIONS = [
        self::VIEW,
        self::CREATE,
        self::APPROVE,
        self::HANDOFF,
        self::RETURN,
        self::INSPECT_RETURNS,
        self::CHECKOUTS_CREATE,
    ];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les réservations qui vous concernent, celles des productions sur lesquelles vous travaillez ou toutes celles de la station pour ses responsables et techniciens.',
        self::CREATE => 'Créer, modifier et annuler ses demandes de réservation.',
        self::APPROVE => 'Approuver ou refuser les réservations.',
        self::HANDOFF => 'Préparer et remettre le matériel réservé.',
        self::RETURN => 'Signaler le retour du matériel.',
        self::INSPECT_RETURNS => 'Inspecter et accepter les retours.',
        self::CHECKOUTS_CREATE => 'Utiliser le scanner et le panier de sortie.',
    ];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    /**
     * Managers, the requester and the responsible person; and, for a reservation of a production, the
     * people who work on it (creator, lead, crew) since TV crews prepare their gear together.
     */
    public function view(User $user, Reservation $reservation): bool
    {
        return $user->can(self::VIEW)
            && ($this->concernsOrOperates($user, $reservation) || $this->worksOnProductionOf($user, $reservation));
    }

    public function create(User $user): bool
    {
        return $user->can(self::CREATE) && $user->currentStation !== null;
    }

    public function update(User $user, Reservation $reservation): bool
    {
        if (! $user->can(self::CREATE)
            || ! $this->concernsOrManages($user, $reservation)
            || ! in_array($reservation->status, [ReservationStatus::Draft, ReservationStatus::Requested, ReservationStatus::Approved], true)) {
            return false;
        }

        return $user->canInStation($reservation->station, StationCapability::ManageReservations)
            || ($reservation->requested_by_id === $user->id
                && in_array($reservation->status, [ReservationStatus::Draft, ReservationStatus::Requested], true));
    }

    /**
     * Managers may cancel any open booking of their station. The requester and the responsible user may
     * release their own booking, even once approved, as long as none of its equipment has been issued.
     */
    public function cancel(User $user, Reservation $reservation): bool
    {
        if (! $user->can(self::CREATE)
            || ! $this->concernsOrManages($user, $reservation)
            || ! in_array($reservation->status, [ReservationStatus::Draft, ReservationStatus::Requested, ReservationStatus::Approved], true)) {
            return false;
        }

        return $user->canInStation($reservation->station, StationCapability::ManageReservations)
            || ! $reservation->items()
                ->whereIn('status', [
                    ReservationItemStatus::Issued,
                    ReservationItemStatus::ReturnReported,
                    ReservationItemStatus::Returned,
                    ReservationItemStatus::Missing,
                ])
                ->exists();
    }

    /**
     * Push back the end of an approved or checked-out reservation: its requester, its responsible person or a
     * manager of the station (only a manager may override a conflict, see ExtendReservation).
     */
    public function extend(User $user, Reservation $reservation): bool
    {
        return $user->can(self::CREATE)
            && $this->concernsOrManages($user, $reservation)
            && in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true);
    }

    public function repeat(User $user, Reservation $reservation): bool
    {
        return $user->can(self::CREATE)
            && $this->view($user, $reservation)
            && ($user->canInStation($reservation->station, StationCapability::ManageReservations)
                || $reservation->requested_by_id === $user->id
                || $reservation->responsible_user_id === $user->id);
    }

    public function approve(User $user, Reservation $reservation): bool
    {
        return $user->can(self::APPROVE)
            && $user->current_station_id === $reservation->station_id
            && $user->canInStation($reservation->station, StationCapability::ManageReservations);
    }

    public function checkout(User $user, Reservation $reservation): bool
    {
        return $user->can(self::HANDOFF) && $this->canHandOff($user, $reservation);
    }

    public function pack(User $user, Reservation $reservation): bool
    {
        return $user->can(self::HANDOFF)
            && in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)
            && $this->canHandOff($user, $reservation);
    }

    public function returnEquipment(User $user, Reservation $reservation): bool
    {
        return $user->can(self::RETURN)
            && $this->concernsOrOperates($user, $reservation)
            && ($user->canInStation($reservation->station, StationCapability::OperateDesk)
                || ($reservation->responsible_user_id === $user->id && $user->canSelfServiceFor($reservation->station)));
    }

    public function acceptReturn(User $user, Reservation $reservation): bool
    {
        return $user->can(self::INSPECT_RETURNS)
            && $user->current_station_id === $reservation->station_id
            && $user->canInStation($reservation->station, StationCapability::OperateDesk);
    }

    public function useQrCheckout(User $user): bool
    {
        return $user->can(self::CHECKOUTS_CREATE) && $user->currentStation !== null;
    }

    /**
     * Old station rule for viewing: same active station and either a manager or the requester/responsible.
     */
    private function concernsOrManages(User $user, Reservation $reservation): bool
    {
        return $user->current_station_id === $reservation->station_id
            && ($user->canInStation($reservation->station, StationCapability::ManageReservations) || $reservation->concerns($user));
    }

    /**
     * Station member who works on the production the reservation belongs to (viewing only).
     */
    /**
     * The equipment desk (managers and technicians) sees and handles every reservation of its station.
     */
    private function concernsOrOperates(User $user, Reservation $reservation): bool
    {
        return $user->current_station_id === $reservation->station_id
            && ($user->canInStation($reservation->station, StationCapability::OperateDesk) || $reservation->concerns($user));
    }

    private function worksOnProductionOf(User $user, Reservation $reservation): bool
    {
        $production = $reservation->production;

        return $production !== null
            && $user->current_station_id === $reservation->station_id
            && $production->station_id === $reservation->station_id
            && $user->belongsToStation($reservation->station)
            && $production->isFollowedBy($user);
    }

    private function canHandOff(User $user, Reservation $reservation): bool
    {
        return $this->concernsOrOperates($user, $reservation)
            && ($user->canInStation($reservation->station, StationCapability::OperateDesk)
                || ($reservation->handoff_mode === HandoffMode::SelfService
                    && $reservation->responsible_user_id === $user->id
                    && $user->canSelfServiceFor($reservation->station)));
    }
}
