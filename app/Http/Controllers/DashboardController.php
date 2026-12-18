<?php

namespace App\Http\Controllers;

use App\Actions\Maintenance\MaintenanceOverview;
use App\Actions\Productions\DashboardProductions;
use App\Actions\Reservations\ReservationConflictService;
use App\Actions\Vehicles\DashboardVehicles;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\MembershipRole;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Head\Facades\Head;

class DashboardController extends Controller
{
    private const EQUIPMENT_COLUMNS = 'id,asset_tag,name,condition,lifecycle_status,custody_status';

    /** Reservation statuses during which equipment may be out or awaiting inspection. */
    private const IN_CUSTODY = [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending];

    /** Reservation statuses during which reserved lines may still be handed over. */
    private const AWAITING_HANDOVER = [ReservationStatus::Approved, ReservationStatus::CheckedOut];

    /** Number of days after today covered by the "coming days" agenda. */
    private const AGENDA_DAYS = 7;

    public function __invoke(Request $request, ReservationConflictService $conflicts): Response
    {
        /** @var User $user */
        $user = $request->user();
        $station = $user->resolveCurrentStation();

        if ($station === null) {
            return $this->onboarding();
        }

        $role = MembershipRole::from((string) $user->membershipFor($station)?->getAttribute('role'));
        $isManagementView = $station->allows($role, StationCapability::OperateDesk);
        $canViewReservations = $user->can('viewAny', Reservation::class);
        $canViewIssues = $user->can('viewAny', EquipmentIssue::class);
        $now = now();
        $todayStart = now($station->timezone)->startOfDay()->utc();
        $todayEnd = now($station->timezone)->endOfDay()->utc();
        $agendaEnd = now($station->timezone)->addDays(self::AGENDA_DAYS)->endOfDay()->utc();

        Head::title($isManagementView ? 'Tableau de bord des opérations' : 'Mon tableau de bord');

        return Inertia::render('Dashboard', [
            'dashboard' => [
                'mode' => $isManagementView ? 'management' : 'member',
                'role' => $role->value,
                'capabilities' => [
                    'can_auto_approve' => $user->canAutoApproveFor($station),
                    'can_self_service' => $user->canSelfServiceFor($station),
                    'can_manage' => $role->canManageStation(),
                ],
                'metrics' => $isManagementView
                    ? $this->managementMetrics($station, $now, $todayStart, $todayEnd, $agendaEnd)
                    : $this->memberMetrics($station, $user, $now, $todayStart, $todayEnd),
            ],
            'memberWorkspace' => $isManagementView
                ? null
                : $this->memberWorkspace($station, $user, $canViewReservations),
            'managementWorkspace' => $isManagementView
                ? $this->managementWorkspace($station, $now, $todayStart, $todayEnd, $agendaEnd, $conflicts, $canViewReservations, $canViewIssues)
                : null,
            'managerSummary' => $role->canManageStation() ? $this->managerSummary($station, $now) : null,
            'maintenanceSummary' => $isManagementView && $canViewIssues ? app(MaintenanceOverview::class)->counts($station, $now) : null,
            'productionsAgenda' => app(DashboardProductions::class)->handle($station, $user),
            'vehiclesBoard' => $isManagementView ? app(DashboardVehicles::class)->handle($station, $user) : null,
            'timezone' => $station->timezone,
        ]);
    }

    /**
     * Station-less users (fresh accounts, invitees) get an onboarding card instead of the operational views.
     */
    private function onboarding(): Response
    {
        return Inertia::render('Dashboard', [
            'dashboard' => [
                'mode' => 'no_station',
                'role' => null,
                'capabilities' => [
                    'can_auto_approve' => false,
                    'can_self_service' => false,
                    'can_manage' => false,
                ],
                'metrics' => (object) [],
            ],
            'memberWorkspace' => null,
            'managementWorkspace' => null,
            'managerSummary' => null,
            'maintenanceSummary' => null,
            'productionsAgenda' => [],
            'timezone' => config('app.timezone'),
        ]);
    }

    /**
     * Counters follow the item statuses, so partially handed-over or partially returned reservations count too:
     * a handover is pending while a line is still reserved, an inspection while a return is reported, and a
     * loan is only overdue or due while equipment is still issued.
     *
     * @return array{pending_approvals: int, pending_handover: int, open_issues: int, pending_inspection: int, overdue: int, due_today: int, departures_today: int, departures_week: int, returns_week: int, checked_out: int, maintenance: int, missing: int}
     */
    private function managementMetrics(Station $station, CarbonInterface $now, CarbonInterface $todayStart, CarbonInterface $todayEnd, CarbonInterface $agendaEnd): array
    {
        return [
            'pending_approvals' => $station->reservations()->where('status', ReservationStatus::Requested)->count(),
            'pending_handover' => $this->awaitingHandover($station)->count(),
            'open_issues' => $station->equipmentIssues()->where('status', EquipmentIssueStatus::Open)->count(),
            'pending_inspection' => $this->awaitingInspection($station)->count(),
            'overdue' => $this->stillOut($station)->where('ends_at', '<', $now)->count(),
            'due_today' => $this->stillOut($station)->whereBetween('ends_at', [$todayStart, $todayEnd])->count(),
            'departures_today' => $this->departures($station)->whereBetween('starts_at', [$todayStart, $todayEnd])->count(),
            'departures_week' => $this->departures($station)->where('starts_at', '>', $todayEnd)->where('starts_at', '<=', $agendaEnd)->count(),
            'returns_week' => $this->stillOut($station)->where('ends_at', '>', $todayEnd)->where('ends_at', '<=', $agendaEnd)->count(),
            'checked_out' => $station->equipmentItems()->where('custody_status', EquipmentCustodyStatus::CheckedOut)->count(),
            'maintenance' => $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Maintenance)->count(),
            'missing' => $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Missing)->count(),
        ];
    }

    /**
     * The member's own figures: reservations they requested or are responsible for.
     *
     * @return array{available: int, pending_approvals: int, upcoming: int, checked_out: int, due_today: int, overdue: int}
     */
    private function memberMetrics(Station $station, User $user, CarbonInterface $now, CarbonInterface $todayStart, CarbonInterface $todayEnd): array
    {
        $reservations = $station->reservations()->concerning($user);
        $stillOut = $this->stillOut($station)->concerning($user);

        return [
            'available' => $station->equipmentItems()
                ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
                ->where('custody_status', EquipmentCustodyStatus::Available)
                ->count(),
            'pending_approvals' => (clone $reservations)->where('status', ReservationStatus::Requested)->count(),
            'upcoming' => (clone $reservations)->where('status', ReservationStatus::Approved)->where('starts_at', '>=', $now)->count(),
            'checked_out' => (clone $reservations)->whereIn('status', self::IN_CUSTODY)->count(),
            'due_today' => (clone $stillOut)->whereBetween('ends_at', [$todayStart, $todayEnd])->count(),
            'overdue' => (clone $stillOut)->where('ends_at', '<', $now)->count(),
        ];
    }

    /**
     * The to-do list covers reservations the member requested or is responsible for; equipment in care only
     * the ones they are responsible for.
     *
     * @return array{attention: Collection<int, Reservation>, equipment_in_care: Collection<int, Reservation>}
     */
    private function memberWorkspace(Station $station, User $user, bool $canViewReservations): array
    {
        if (! $canViewReservations) {
            return ['attention' => new Collection, 'equipment_in_care' => new Collection];
        }

        $activeStatuses = [
            ReservationStatus::Draft,
            ReservationStatus::Requested,
            ReservationStatus::Approved,
            ReservationStatus::CheckedOut,
            ReservationStatus::ReturnPending,
        ];
        $custodyItemStatuses = [ReservationItemStatus::Issued, ReservationItemStatus::ReturnReported];

        return [
            'attention' => $station->reservations()
                ->concerning($user)
                ->whereIn('status', $activeStatuses)
                ->with(['responsibleUser:id,name', 'items:id,reservation_id,equipment_item_id,status'])
                ->orderBy('ends_at')
                ->limit(8)
                ->get(),
            'equipment_in_care' => $this->withoutEquipmentImages($station->reservations()
                ->where('responsible_user_id', $user->id)
                ->whereIn('status', self::IN_CUSTODY)
                ->whereHas('items', fn ($query) => $query->whereIn('status', $custodyItemStatuses))
                ->with([
                    'items' => fn ($query) => $query
                        ->whereIn('status', $custodyItemStatuses)
                        ->with('equipmentItem:'.self::EQUIPMENT_COLUMNS),
                ])
                ->orderBy('ends_at')
                ->limit(8)
                ->get()),
        ];
    }

    /**
     * @return array{pending_approvals: Collection<int, Reservation>, reservation_conflicts: array<int, array<string, mixed>>, handover_reservations: Collection<int, Reservation>, returns_to_inspect: Collection<int, Reservation>, overdue_reservations: Collection<int, Reservation>, checked_out_reservations: Collection<int, Reservation>, agenda: array{today: array{departures: Collection<int, Reservation>, returns: Collection<int, Reservation>}, week: array{departures: Collection<int, Reservation>, returns: Collection<int, Reservation>}}, open_issues: Collection<int, EquipmentIssue>, unavailable_equipment: Collection<int, EquipmentItem>}
     */
    private function managementWorkspace(
        Station $station,
        CarbonInterface $now,
        CarbonInterface $todayStart,
        CarbonInterface $todayEnd,
        CarbonInterface $agendaEnd,
        ReservationConflictService $conflicts,
        bool $canViewReservations,
        bool $canViewIssues,
    ): array {
        $reservationRelationships = [
            'responsibleUser:id,name',
            'items.equipmentItem:'.self::EQUIPMENT_COLUMNS,
        ];

        $unavailableEquipment = $station->equipmentItems()
            ->whereIn('lifecycle_status', [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing])
            ->with(['category:id,name', 'currentLocation:id,name'])
            ->orderBy('asset_tag')
            ->limit(8)
            ->get()
            ->each(fn (EquipmentItem $item): EquipmentItem => $item->withoutAppends());

        $openIssues = $canViewIssues
            ? $station->equipmentIssues()
                ->where('status', EquipmentIssueStatus::Open)
                ->with([
                    'equipmentItem:'.self::EQUIPMENT_COLUMNS,
                    'reservation:id,title',
                ])
                ->oldest('opened_at')
                ->limit(6)
                ->get()
                ->each(fn (EquipmentIssue $issue): EquipmentItem => $issue->equipmentItem->withoutAppends())
            : new Collection;

        if (! $canViewReservations) {
            return [
                'pending_approvals' => new Collection,
                'reservation_conflicts' => [],
                'handover_reservations' => new Collection,
                'returns_to_inspect' => new Collection,
                'overdue_reservations' => new Collection,
                'checked_out_reservations' => new Collection,
                'agenda' => [
                    'today' => ['departures' => new Collection, 'returns' => new Collection],
                    'week' => ['departures' => new Collection, 'returns' => new Collection],
                ],
                'open_issues' => $openIssues,
                'unavailable_equipment' => $unavailableEquipment,
            ];
        }

        $pendingApprovals = $this->withoutEquipmentImages($station->reservations()
            ->where('status', ReservationStatus::Requested)
            ->with($reservationRelationships)
            ->orderBy('starts_at')
            ->limit(6)
            ->get());

        $approvalConflicts = $conflicts->summariesForMany($station, $pendingApprovals);
        $pendingApprovals->each(function (Reservation $reservation) use ($approvalConflicts): void {
            $reservation->setAttribute('approval_conflicts', $approvalConflicts[$reservation->id] ?? []);
        });

        return [
            'pending_approvals' => $pendingApprovals,
            'reservation_conflicts' => $conflicts->pairsForStation($station)->values()->all(),
            'handover_reservations' => $this->withoutEquipmentImages($this->awaitingHandover($station)
                ->with([
                    'responsibleUser:id,name',
                    'items' => fn ($query) => $query
                        ->where('status', ReservationItemStatus::Reserved)
                        ->with('equipmentItem:'.self::EQUIPMENT_COLUMNS),
                ])
                ->orderBy('starts_at')
                ->limit(6)
                ->get()),
            'returns_to_inspect' => $this->withoutEquipmentImages($this->awaitingInspection($station)
                ->with([
                    'responsibleUser:id,name',
                    'items' => fn ($query) => $query
                        ->where('status', ReservationItemStatus::ReturnReported)
                        ->with('equipmentItem:'.self::EQUIPMENT_COLUMNS),
                ])
                ->orderBy('ends_at')
                ->limit(6)
                ->get()),
            'overdue_reservations' => $this->withoutEquipmentImages($this->stillOut($station)
                ->where('ends_at', '<', $now)
                ->with($reservationRelationships)
                ->orderBy('ends_at')
                ->limit(6)
                ->get()),
            'checked_out_reservations' => $this->withoutEquipmentImages($station->reservations()
                ->whereIn('status', self::IN_CUSTODY)
                ->with($reservationRelationships)
                ->orderBy('ends_at')
                ->limit(8)
                ->get()),
            'agenda' => [
                'today' => [
                    'departures' => $this->agenda($this->departures($station)->whereBetween('starts_at', [$todayStart, $todayEnd]), 'starts_at'),
                    'returns' => $this->agenda($this->stillOut($station)->whereBetween('ends_at', [$todayStart, $todayEnd]), 'ends_at'),
                ],
                'week' => [
                    'departures' => $this->agenda($this->departures($station)->where('starts_at', '>', $todayEnd)->where('starts_at', '<=', $agendaEnd), 'starts_at'),
                    'returns' => $this->agenda($this->stillOut($station)->where('ends_at', '>', $todayEnd)->where('ends_at', '<=', $agendaEnd), 'ends_at'),
                ],
            ],
            'open_issues' => $openIssues,
            'unavailable_equipment' => $unavailableEquipment,
        ];
    }

    /**
     * Reservations with a line still waiting to be handed over, including partially handed-over ones.
     *
     * @return HasMany<Reservation, Station>
     */
    private function awaitingHandover(Station $station): HasMany
    {
        return $station->reservations()
            ->whereIn('status', self::AWAITING_HANDOVER)
            ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::Reserved));
    }

    /**
     * Reservations with a reported return waiting for inspection, including partially returned ones.
     *
     * @return HasMany<Reservation, Station>
     */
    private function awaitingInspection(Station $station): HasMany
    {
        return $station->reservations()
            ->whereIn('status', self::IN_CUSTODY)
            ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::ReturnReported));
    }

    /**
     * Reservations with equipment still in the borrower's hands (a reported return is no longer "out").
     *
     * @return HasMany<Reservation, Station>
     */
    private function stillOut(Station $station): HasMany
    {
        return $station->reservations()
            ->whereIn('status', self::IN_CUSTODY)
            ->whereHas('items', fn (Builder $query) => $query->where('status', ReservationItemStatus::Issued));
    }

    /**
     * Approved reservations that have not left yet.
     *
     * @return HasMany<Reservation, Station>
     */
    private function departures(Station $station): HasMany
    {
        return $station->reservations()->where('status', ReservationStatus::Approved);
    }

    /**
     * A short, light list for the departures and returns blocks.
     *
     * @param  HasMany<Reservation, Station>  $reservations
     * @return Collection<int, Reservation>
     */
    private function agenda(HasMany $reservations, string $orderBy): Collection
    {
        return $reservations
            ->select(['id', 'station_id', 'responsible_user_id', 'title', 'status', 'starts_at', 'ends_at'])
            ->with('responsibleUser:id,name')
            ->withCount('items')
            ->orderBy($orderBy)
            ->limit(6)
            ->get();
    }

    /**
     * @return array{members: int, managers: int, pending_invitations: int, active_locations: int, active_equipment: int, available_equipment: int, availability_percent: int, stale_approvals: int, aging_issues: int, equipment_without_category: int, equipment_without_location: int, expired_invitations: int}
     */
    private function managerSummary(Station $station, CarbonInterface $now): array
    {
        $activeEquipment = $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Active);
        $activeEquipmentCount = (clone $activeEquipment)->count();
        $availableEquipmentCount = (clone $activeEquipment)
            ->where('custody_status', EquipmentCustodyStatus::Available)
            ->count();

        return [
            'members' => $station->users()->wherePivot('role', '!=', MembershipRole::Manager->value)->count(),
            'managers' => $station->users()->wherePivot('role', MembershipRole::Manager->value)->count(),
            'pending_invitations' => $station->invitations()
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', $now)
                ->count(),
            'active_locations' => $station->locations()->where('is_active', true)->count(),
            'active_equipment' => $activeEquipmentCount,
            'available_equipment' => $availableEquipmentCount,
            'availability_percent' => $activeEquipmentCount === 0
                ? 100
                : (int) round(($availableEquipmentCount / $activeEquipmentCount) * 100),
            'stale_approvals' => $station->reservations()
                ->where('status', ReservationStatus::Requested)
                ->where('created_at', '<', $now->copy()->subDay())
                ->count(),
            'aging_issues' => $station->equipmentIssues()
                ->where('status', EquipmentIssueStatus::Open)
                ->where('opened_at', '<', $now->copy()->subWeek())
                ->count(),
            'equipment_without_category' => (clone $activeEquipment)->whereNull('equipment_category_id')->count(),
            'equipment_without_location' => (clone $activeEquipment)->whereNull('current_location_id')->count(),
            'expired_invitations' => $station->invitations()
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '<=', $now)
                ->count(),
        ];
    }

    /**
     * The dashboard shows no catalog images: drop the image appends so serialization does not query media per item.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return Collection<int, Reservation>
     */
    private function withoutEquipmentImages(Collection $reservations): Collection
    {
        $reservations->each(function (Reservation $reservation): void {
            $reservation->items->each(fn (ReservationItem $item): EquipmentItem => $item->equipmentItem->withoutAppends());
        });

        return $reservations;
    }
}
