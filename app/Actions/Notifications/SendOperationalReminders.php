<?php

namespace App\Actions\Notifications;

use App\Actions\Maintenance\MaintenanceOverview;
use App\Enums\EquipmentIssueStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentIssue;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Send the deduplicated pickup and return reminders and the daily station operations digests.
 *
 * Return reminders go to the responsible user of a reservation that still has issued equipment (once per due
 * date in the next 24 hours, then once per station-local day for up to 30 days when overdue). Equipment whose
 * return was reported and only awaits inspection is no longer the borrower's concern. The responsible user of
 * an approved reservation is reminded once of a pickup planned in the next 24 hours, and the station managers
 * are told once when a loan becomes overdue. The digest goes to the active managers and technicians of every
 * non-archived station at 07:00 station-local time, and also counts the preventive maintenance to plan and
 * the equipment whose maintenance runs past its expected return. Nothing is ever cancelled automatically.
 */
class SendOperationalReminders
{
    public const CATEGORY = 'operations';

    public const OVERDUE_WINDOW_DAYS = 30;

    public const DIGEST_LOCAL_HOUR = 7;

    /**
     * Digest count labels (singular, plural), in display order.
     *
     * @var array<string, array{string, string}>
     */
    public const DIGEST_LABELS = [
        'pending_approvals' => ['demande à décider', 'demandes à décider'],
        'departures_today' => ['départ du jour', 'départs du jour'],
        'unclaimed_approvals' => ['réservation approuvée non retirée', 'réservations approuvées non retirées'],
        'overdue_returns' => ['retour en retard', 'retours en retard'],
        'pending_inspections' => ['retour à inspecter', 'retours à inspecter'],
        'open_issues' => ['incident ouvert', 'incidents ouverts'],
        'maintenance_due' => ['entretien à prévoir', 'entretiens à prévoir'],
        'maintenance_late' => ['matériel en maintenance dont le retour est dépassé', 'matériels en maintenance dont le retour est dépassé'],
    ];

    private int $sent = 0;

    /**
     * Managers and technicians already loaded during this run, by station id.
     *
     * @var array<int, Collection<int, User>>
     */
    private array $managersByStation = [];

    public function __construct(
        private SendNotification $sendNotification,
        private MaintenanceOverview $maintenance,
    ) {}

    /**
     * Run the reminder passes and return the number of notifications written.
     */
    public function handle(CarbonInterface $now): int
    {
        $this->sent = 0;
        $this->managersByStation = [];
        $now = CarbonImmutable::instance($now)->utc();

        if (! config('starter.features.notifications')) {
            return 0;
        }

        $this->sendPickupReminders($now);
        $this->sendUpcomingReturnReminders($now);
        $this->sendOverdueReturnReminders($now);
        $this->sendOperationsDigests($now);

        return $this->sent;
    }

    /**
     * "Sortie prévue demain": approved reservations starting within 24 hours, once per start date.
     */
    private function sendPickupReminders(CarbonInterface $now): void
    {
        Reservation::query()
            ->where('status', ReservationStatus::Approved)
            ->whereBetween('starts_at', [$now, $now->addDay()])
            ->with(['station:id,name,timezone', 'responsibleUser'])
            ->lazyById()
            ->each(function (Reservation $reservation): void {
                $recipient = $reservation->responsibleUser;

                if ($recipient === null) {
                    return;
                }

                $station = $reservation->station;
                $startsAt = $reservation->starts_at->setTimezone($station->timezone)->format('d.m.Y H:i');

                $this->notifyOnce(
                    $recipient,
                    $station,
                    'Sortie prévue demain',
                    "Le matériel de « {$reservation->title} » est à retirer le {$startsAt}.",
                    $this->reservationPath($reservation),
                    "reservation-pickup:{$reservation->id}:{$reservation->starts_at->getTimestamp()}",
                    ['kind' => 'reservation_pickup_due', 'reservation_id' => $reservation->id],
                );
            });
    }

    private function sendUpcomingReturnReminders(CarbonInterface $now): void
    {
        $this->reservationsStillOut()
            ->whereBetween('ends_at', [$now, $now->addDay()])
            ->with(['station:id,name,timezone', 'responsibleUser'])
            ->lazyById()
            ->each(function (Reservation $reservation): void {
                $reminderKey = "reservation-return-due:{$reservation->id}:{$reservation->ends_at->getTimestamp()}";

                $this->sendDueReminder($reservation, false, $reminderKey);
            });
    }

    private function sendOverdueReturnReminders(CarbonInterface $now): void
    {
        $this->reservationsStillOut()
            ->whereBetween('ends_at', [$now->subDays(self::OVERDUE_WINDOW_DAYS), $now])
            ->with(['station:id,name,timezone', 'responsibleUser'])
            ->lazyById()
            ->each(function (Reservation $reservation) use ($now): void {
                $localDate = $now->setTimezone($reservation->station->timezone)->toDateString();
                $reminderKey = "reservation-return-overdue:{$reservation->id}:{$localDate}";

                $this->sendDueReminder($reservation, true, $reminderKey);
                $this->notifyManagersOfOverdueReturn($reservation, $now);
            });
    }

    /**
     * Tell the station managers once per due date that a loan has become overdue.
     */
    private function notifyManagersOfOverdueReturn(Reservation $reservation, CarbonInterface $now): void
    {
        $station = $reservation->station;
        $endsAt = $reservation->ends_at->setTimezone($station->timezone)->format('d.m.Y H:i');
        $responsible = $reservation->responsibleUser === null
            ? ''
            : " (responsable : {$reservation->responsibleUser->name})";
        $message = "Le matériel de « {$reservation->title} »{$responsible} devait être rendu le {$endsAt}.";
        $pickupDetail = null;
        $withPickup = function () use ($reservation, $now, $message, &$pickupDetail): string {
            $pickupDetail ??= $this->nextPickupDetail($reservation, $now);

            return $message.$pickupDetail;
        };

        foreach ($this->stationManagers($station) as $manager) {
            if ($manager->id === $reservation->responsible_user_id) {
                continue;
            }

            $this->notifyOnce(
                $manager,
                $station,
                'Retour en retard',
                $manager->can(ReservationPolicy::VIEW) ? $withPickup : $message,
                $this->reservationPath($reservation),
                "reservation-overdue-manager:{$reservation->id}:{$reservation->ends_at->getTimestamp()}",
                ['kind' => 'reservation_overdue_manager', 'reservation_id' => $reservation->id],
            );
        }
    }

    private function nextPickupDetail(Reservation $overdue, CarbonInterface $now): string
    {
        $issuedEquipment = $overdue->items()->select('equipment_item_id')->where('status', ReservationItemStatus::Issued);
        $next = $overdue->station->reservations()
            ->where('status', ReservationStatus::Approved)
            ->where('ends_at', '>', $now)
            ->withWhereHas('items', fn ($items) => $items
                ->where('status', ReservationItemStatus::Reserved)
                ->whereIn('equipment_item_id', $issuedEquipment)
                ->with('equipmentItem:id,name,asset_tag'))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->first();

        if ($next === null) {
            return '';
        }

        $startsAt = $next->starts_at->setTimezone($overdue->station->timezone)->format('d.m.Y H:i');
        $equipment = $next->items
            ->map(fn (ReservationItem $line): string => "{$line->equipmentItem->asset_tag} ({$line->equipmentItem->name})")
            ->sort()->join(', ');

        return " Le retrait de « {$next->title} » est prévu le {$startsAt} avec {$equipment}.";
    }

    /**
     * Reservations with at least one item still in the borrower's hands.
     *
     * @return Builder<Reservation>
     */
    private function reservationsStillOut(): Builder
    {
        return Reservation::query()
            ->whereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending])
            ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::Issued));
    }

    private function sendDueReminder(Reservation $reservation, bool $isOverdue, string $reminderKey): void
    {
        $recipient = $reservation->responsibleUser;

        if ($recipient === null) {
            return;
        }

        $station = $reservation->station;
        $endsAt = $reservation->ends_at->setTimezone($station->timezone)->format('d.m.Y H:i');

        [$title, $message] = $isOverdue
            ? ['Retour en retard', "Le matériel de « {$reservation->title} » devait être rendu le {$endsAt}. Signalez le retour dès que possible."]
            : ['Retour à préparer', "Le matériel de « {$reservation->title} » doit être rendu dans les prochaines 24 heures."];

        $this->notifyOnce($recipient, $station, $title, $message, $this->reservationPath($reservation), $reminderKey, [
            'kind' => $isOverdue ? 'reservation_return_overdue' : 'reservation_return_due',
            'reservation_id' => $reservation->id,
        ]);
    }

    private function sendOperationsDigests(CarbonInterface $now): void
    {
        Station::query()
            ->whereNull('archived_at')
            ->lazyById()
            ->each(function (Station $station) use ($now): void {
                $localNow = $now->setTimezone($station->timezone);

                if ($localNow->hour !== self::DIGEST_LOCAL_HOUR) {
                    return;
                }

                $counts = $this->digestCounts($station, $now);

                if (array_sum($counts) === 0) {
                    return;
                }

                $reminderKey = "operations-digest:{$station->id}:{$localNow->toDateString()}";
                foreach ($this->stationManagers($station) as $recipient) {
                    $this->notifyOnce(
                        $recipient,
                        $station,
                        'Point opérations du jour',
                        self::digestSummary($counts),
                        route('dashboard', absolute: false),
                        $reminderKey,
                        ['kind' => 'operations_daily_digest', ...$counts],
                    );
                }
            });
    }

    /**
     * The counts of the daily digest, in the station's local day.
     *
     * Overdue returns still have issued equipment; returns to inspect are reservations with a reported return;
     * approved reservations whose period ended without any pickup are listed for a manual decision. Preventive
     * work to plan (open preventive issues and due plans) and equipment still in maintenance after its
     * expected return date come from the maintenance overview.
     *
     * @return array{pending_approvals: int, departures_today: int, unclaimed_approvals: int, overdue_returns: int, pending_inspections: int, open_issues: int, maintenance_due: int, maintenance_late: int}
     */
    public function digestCounts(Station $station, CarbonInterface $now): array
    {
        $now = CarbonImmutable::instance($now)->utc();
        $localNow = $now->setTimezone($station->timezone);
        $inCustody = [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending];
        $maintenance = $this->maintenance->counts($station, $now);

        return [
            'pending_approvals' => $station->reservations()->where('status', ReservationStatus::Requested)->count(),
            'departures_today' => $station->reservations()
                ->where('status', ReservationStatus::Approved)
                ->whereBetween('starts_at', [$localNow->startOfDay()->utc(), $localNow->endOfDay()->utc()])
                ->count(),
            'unclaimed_approvals' => $station->reservations()
                ->where('status', ReservationStatus::Approved)
                ->where('ends_at', '<', $now)
                ->count(),
            'overdue_returns' => $station->reservations()
                ->whereIn('status', $inCustody)
                ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::Issued))
                ->where('ends_at', '<', $now)
                ->count(),
            'pending_inspections' => $station->reservations()
                ->whereIn('status', $inCustody)
                ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::ReturnReported))
                ->count(),
            'open_issues' => EquipmentIssue::query()
                ->where('station_id', $station->id)
                ->where('status', EquipmentIssueStatus::Open)
                ->count(),
            'maintenance_due' => $maintenance['due'],
            'maintenance_late' => $maintenance['late'],
        ];
    }

    /**
     * Render the non-zero digest counts, e.g. "1 demande à décider, 2 retours en retard et 1 incident ouvert.".
     *
     * @param  array<string, int>  $counts
     */
    public static function digestSummary(array $counts): string
    {
        $parts = [];

        foreach (self::DIGEST_LABELS as $key => [$singular, $plural]) {
            $count = $counts[$key] ?? 0;

            if ($count > 0) {
                $parts[] = $count.' '.($count > 1 ? $plural : $singular);
            }
        }

        return collect($parts)->join(', ', ' et ').'.';
    }

    /**
     * Write one workspace notification unless the recipient already has one with this reminder key.
     *
     * The cache guard prevents duplicates between overlapping runs.
     *
     * @param  string|(Closure(): string)  $message  Resolve pickup details only when delivering a new reminder.
     * @param  array<string, string|int>  $context
     */
    private function notifyOnce(User $recipient, Station $station, string $title, string|Closure $message, string $actionPath, string $reminderKey, array $context): void
    {
        if (! $recipient->isActive()) {
            return;
        }

        $alreadySent = $recipient->notifications()
            ->where('type', 'workspace')
            ->where('data->reminder_key', $reminderKey)
            ->exists();

        if ($alreadySent) {
            return;
        }

        $cacheKey = 'operational-reminder:'.hash('sha256', "{$recipient->id}:{$reminderKey}");

        if (! Cache::add($cacheKey, true, now()->addDay())) {
            return;
        }

        $notification = $this->sendNotification->handle(
            $recipient,
            self::CATEGORY,
            $title,
            "[{$station->name}] ".value($message),
            $actionPath,
            true,
            ['station_id' => $station->id, 'reminder_key' => $reminderKey, ...$context],
        );

        if ($notification !== null) {
            $this->sent++;
        }
    }

    /**
     * Managers and technicians of the station (activity is checked when notifying), loaded once per run.
     *
     * @return Collection<int, User>
     */
    private function stationManagers(Station $station): Collection
    {
        return $this->managersByStation[$station->id] ??= $station->users()
            ->wherePivotIn('role', $station->rolesAllowedTo(StationCapability::OperateDesk))
            ->orderBy('users.id')
            ->get()
            ->toBase();
    }

    private function reservationPath(Reservation $reservation): string
    {
        return route('reservations.show', $reservation->id, absolute: false);
    }
}
