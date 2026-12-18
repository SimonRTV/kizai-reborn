<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Reservation;
use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Head\HeadManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use InteractsWithStations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('auth.user.id', $user->id)
                ->where('auth.user.name', $user->name),
            );
    }

    public function test_users_without_station_see_onboarding_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('dashboard.mode', 'no_station')
                ->where('dashboard.role', null)
                ->where('dashboard.capabilities', [
                    'can_auto_approve' => false,
                    'can_self_service' => false,
                    'can_manage' => false,
                ])
                ->where('memberWorkspace', null)
                ->where('managementWorkspace', null)
                ->where('managerSummary', null)
                ->where('timezone', config('app.timezone')),
            );

        $this->assertSame('Tableau de bord - '.config('app.name'), $this->dashboardTitleFor($user));
    }

    public function test_station_managers_see_the_management_dashboard(): void
    {
        $owner = $this->createStationMember(role: 'manager');

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('auth.user.id', $owner->id)
                ->where('auth.user.name', $owner->name)
                ->where('dashboard.mode', 'management')
                ->where('dashboard.role', 'manager')
                ->where('timezone', $owner->currentStation->timezone));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function modeTitles(): array
    {
        return [
            'manager' => ['manager', 'Tableau de bord des opérations'],
            'technician' => ['technician', 'Tableau de bord des opérations'],
            'member' => ['member', 'Mon tableau de bord'],
        ];
    }

    #[DataProvider('modeTitles')]
    public function test_dashboard_title_matches_mode(string $role, string $title): void
    {
        $user = $this->createStationMember(role: $role);

        $this->assertSame($title.' - '.config('app.name'), $this->dashboardTitleFor($user));
    }

    public function test_a_station_less_user_with_a_stale_station_falls_back_to_a_remaining_membership(): void
    {
        $station = $this->createStation(['name' => 'Station restante']);
        $user = $this->createStationMember($station, 'member');
        $user->update(['current_station_id' => $this->createStation()->id]);

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'member')
                ->where('auth.activeStation.id', $station->id));

        $this->assertSame($station->id, $user->fresh()->current_station_id);
    }

    public function test_technicians_see_station_wide_approvals_incidents_and_operational_reservations(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'technician');
        $member = $this->createStationMember($station, 'member');

        $requested = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'requested',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);
        $requestedEquipment = EquipmentItem::factory()->for($station)->create();
        $requested->items()->create(['equipment_item_id' => $requestedEquipment->id]);
        $blockingReservation = Reservation::factory()->for($station)->create([
            'requested_by_id' => $manager->id,
            'responsible_user_id' => $manager->id,
            'status' => 'approved',
            'starts_at' => now()->addDay()->addHour(),
            'ends_at' => now()->addDay()->addHours(3),
        ]);
        $blockingReservation->items()->create(['equipment_item_id' => $requestedEquipment->id]);
        $overdue = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subHour(),
        ]);
        $overdue->items()->create([
            'equipment_item_id' => EquipmentItem::factory()->for($station)->create(['custody_status' => 'checked_out'])->id,
            'status' => 'issued',
        ]);
        Reservation::factory()->create(['status' => 'requested']);

        $equipment = EquipmentItem::factory()->for($station)->create();
        EquipmentItem::factory()->for($station)->create(['custody_status' => 'pending_inspection']);
        $maintenance = EquipmentItem::factory()->for($station)->create(['lifecycle_status' => 'maintenance']);
        $returnPending = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'return_pending',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHour(),
        ]);
        $returnPending->items()->create([
            'equipment_item_id' => EquipmentItem::factory()->for($station)->create([
                'custody_status' => 'pending_inspection',
            ])->id,
            'status' => 'return_reported',
        ]);
        EquipmentIssue::factory()->for($station)->for($equipment)->create(['status' => 'open']);
        EquipmentIssue::factory()->for($station)->for($equipment)->create(['status' => 'resolved']);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('dashboard.mode', 'management')
                ->where('dashboard.role', 'technician')
                ->where('dashboard.metrics.pending_approvals', 1)
                ->where('dashboard.metrics.pending_handover', 1)
                ->where('dashboard.metrics.open_issues', 1)
                ->where('dashboard.metrics.pending_inspection', 1)
                ->where('dashboard.metrics.overdue', 1)
                ->where('dashboard.metrics.maintenance', 1)
                ->missing('dashboard.metrics.available')
                ->where('memberWorkspace', null)
                ->where('managerSummary', null)
                ->has('managementWorkspace.pending_approvals', 1)
                ->where('managementWorkspace.pending_approvals.0.id', $requested->id)
                ->where('managementWorkspace.pending_approvals.0.responsible_user.name', $member->name)
                ->has('managementWorkspace.pending_approvals.0.approval_conflicts', 1)
                ->where('managementWorkspace.pending_approvals.0.approval_conflicts.0.id', $blockingReservation->id)
                ->where('managementWorkspace.pending_approvals.0.approval_conflicts.0.equipment.0.id', $requestedEquipment->id)
                ->has('managementWorkspace.reservation_conflicts', 1)
                ->where('managementWorkspace.reservation_conflicts.0.reservation.id', $requested->id)
                ->where('managementWorkspace.reservation_conflicts.0.conflicting_reservation.id', $blockingReservation->id)
                ->where('managementWorkspace.reservation_conflicts.0.equipment.0.id', $requestedEquipment->id)
                ->has('managementWorkspace.handover_reservations', 1)
                ->where('managementWorkspace.handover_reservations.0.id', $blockingReservation->id)
                ->has('managementWorkspace.handover_reservations.0.items', 1)
                ->where('managementWorkspace.handover_reservations.0.items.0.status', 'reserved')
                ->has('managementWorkspace.returns_to_inspect', 1)
                ->where('managementWorkspace.returns_to_inspect.0.id', $returnPending->id)
                ->has('managementWorkspace.returns_to_inspect.0.items', 1)
                ->has('managementWorkspace.overdue_reservations', 1)
                ->where('managementWorkspace.overdue_reservations.0.id', $overdue->id)
                ->has('managementWorkspace.open_issues', 1)
                ->has('managementWorkspace.unavailable_equipment', 1)
                ->where('managementWorkspace.unavailable_equipment.0.id', $maintenance->id)
                ->etc());
    }

    public function test_partially_processed_reservations_stay_in_the_handover_and_inspection_lists(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station, 'member');
        $reservation = fn (string $status, mixed $endsAt, array $lines): Reservation => tap(
            Reservation::factory()->for($station)->create([
                'requested_by_id' => $member->id,
                'responsible_user_id' => $member->id,
                'status' => $status,
                'starts_at' => now()->subDays(3),
                'ends_at' => $endsAt,
            ]),
            fn (Reservation $reservation) => collect($lines)->each(fn (string $lineStatus) => $reservation->items()->create([
                'equipment_item_id' => EquipmentItem::factory()->for($station)->create()->id,
                'status' => $lineStatus,
            ])),
        );

        $partialHandover = $reservation('checked_out', now()->addDay(), ['issued', 'reserved']);
        $partialReturn = $reservation('checked_out', now()->addDays(2), ['issued', 'return_reported', 'return_reported']);
        $awaitingInspection = $reservation('return_pending', now()->subDay(), ['return_reported', 'returned']);
        $reservation('completed', now()->subDay(), ['returned', 'not_issued']);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.metrics.pending_handover', 1)
                ->where('dashboard.metrics.pending_inspection', 2)
                ->where('dashboard.metrics.overdue', 0)
                ->has('managementWorkspace.handover_reservations', 1)
                ->where('managementWorkspace.handover_reservations.0.id', $partialHandover->id)
                ->has('managementWorkspace.handover_reservations.0.items', 1)
                ->where('managementWorkspace.handover_reservations.0.items.0.status', 'reserved')
                ->has('managementWorkspace.returns_to_inspect', 2)
                ->where('managementWorkspace.returns_to_inspect.0.id', $awaitingInspection->id)
                ->has('managementWorkspace.returns_to_inspect.0.items', 1)
                ->where('managementWorkspace.returns_to_inspect.1.id', $partialReturn->id)
                ->has('managementWorkspace.returns_to_inspect.1.items', 2)
                ->where('managementWorkspace.returns_to_inspect.1.items.0.status', 'return_reported')
                ->has('managementWorkspace.overdue_reservations', 0)
                ->has('managementWorkspace.checked_out_reservations', 3)
                ->etc());

        $this->actingAs($member)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.metrics.checked_out', 3)
                ->where('dashboard.metrics.overdue', 0)
                ->etc());
    }

    public function test_managers_get_the_departures_and_returns_of_today_and_of_the_coming_days(): void
    {
        $this->travelTo(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station, 'member');
        $reservation = fn (string $status, string $startsAt, string $endsAt, string $line): Reservation => tap(
            Reservation::factory()->for($station)->create([
                'requested_by_id' => $member->id,
                'responsible_user_id' => $member->id,
                'status' => $status,
                'starts_at' => Carbon::parse($startsAt, 'Europe/Zurich')->utc(),
                'ends_at' => Carbon::parse($endsAt, 'Europe/Zurich')->utc(),
            ]),
            fn (Reservation $reservation) => $reservation->items()->create([
                'equipment_item_id' => EquipmentItem::factory()->for($station)->create()->id,
                'status' => $line,
            ]),
        );

        $leavingToday = $reservation('approved', '2026-08-10 14:00', '2026-08-12 18:00', 'reserved');
        $leavingLateToday = $reservation('approved', '2026-08-10 23:45', '2026-08-20 18:00', 'reserved');
        $leavingThisWeek = $reservation('approved', '2026-08-13 09:00', '2026-08-14 18:00', 'reserved');
        $reservation('approved', '2026-08-18 00:15', '2026-08-19 18:00', 'reserved');
        $reservation('requested', '2026-08-10 15:00', '2026-08-12 18:00', 'reserved');
        $backToday = $reservation('checked_out', '2026-08-08 09:00', '2026-08-10 18:00', 'issued');
        $backThisWeek = $reservation('checked_out', '2026-08-08 09:00', '2026-08-17 23:30', 'issued');
        $reservation('return_pending', '2026-08-08 09:00', '2026-08-10 19:00', 'return_reported');

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.metrics.departures_today', 2)
                ->where('dashboard.metrics.due_today', 1)
                ->where('dashboard.metrics.departures_week', 1)
                ->where('dashboard.metrics.returns_week', 1)
                ->where('managementWorkspace.agenda.today.departures', fn ($reservations) => collect($reservations)->pluck('id')->all() === [$leavingToday->id, $leavingLateToday->id])
                ->where('managementWorkspace.agenda.today.departures.0.title', $leavingToday->title)
                ->where('managementWorkspace.agenda.today.departures.0.status', 'approved')
                ->where('managementWorkspace.agenda.today.departures.0.items_count', 1)
                ->where('managementWorkspace.agenda.today.departures.0.responsible_user.name', $member->name)
                ->where('managementWorkspace.agenda.today.returns', fn ($reservations) => collect($reservations)->pluck('id')->all() === [$backToday->id])
                ->where('managementWorkspace.agenda.week.departures', fn ($reservations) => collect($reservations)->pluck('id')->all() === [$leavingThisWeek->id])
                ->where('managementWorkspace.agenda.week.returns', fn ($reservations) => collect($reservations)->pluck('id')->all() === [$backThisWeek->id])
                ->etc());

        $withoutReservations = $this->createStationMember($station, 'manager');
        $this->revokeMaterialPermission($withoutReservations, 'reservations.view');

        $this->actingAs($withoutReservations->fresh())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('managementWorkspace.agenda.today.departures', 0)
                ->has('managementWorkspace.agenda.week.returns', 0)
                ->etc());
    }

    public function test_members_also_follow_the_reservations_they_requested_for_someone_else(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station, 'member');
        $colleague = $this->createStationMember($station, 'member');

        $requestedForColleague = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $colleague->id,
            'status' => 'approved',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);
        $outWithColleague = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $colleague->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subHour(),
        ]);
        $outWithColleague->items()->create([
            'equipment_item_id' => EquipmentItem::factory()->for($station)->create(['custody_status' => 'checked_out'])->id,
            'status' => 'issued',
        ]);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $colleague->id,
            'responsible_user_id' => $colleague->id,
            'status' => 'approved',
        ]);

        $this->actingAs($member)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'member')
                ->where('dashboard.metrics.upcoming', 1)
                ->where('dashboard.metrics.checked_out', 1)
                ->where('dashboard.metrics.overdue', 1)
                ->where('memberWorkspace.attention', fn ($reservations) => collect($reservations)->pluck('id')->all() === [$outWithColleague->id, $requestedForColleague->id])
                ->where('memberWorkspace.attention.0.items.0.status', 'issued')
                ->has('memberWorkspace.equipment_in_care', 0)
                ->etc());
    }

    public function test_the_manager_catalogue_links_list_equipment_without_category_or_location(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $location = Location::factory()->for($station)->create();
        $category = EquipmentCategory::factory()->for($station)->create();
        $complete = EquipmentItem::factory()->for($station)->create([
            'equipment_category_id' => $category->id,
            'current_location_id' => $location->id,
        ]);
        $uncategorised = EquipmentItem::factory()->for($station)->create([
            'equipment_category_id' => null,
            'current_location_id' => $location->id,
        ]);
        $unlocated = EquipmentItem::factory()->for($station)->create([
            'equipment_category_id' => $category->id,
            'current_location_id' => null,
        ]);
        EquipmentItem::factory()->for($station)->create([
            'equipment_category_id' => null,
            'current_location_id' => null,
            'lifecycle_status' => 'retired',
        ]);

        $this->actingAs($owner)
            ->get(route('equipment.index', ['without' => 'category', 'lifecycle' => 'active']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('without', 'category')
                ->where('equipment.data', fn ($items) => collect($items)->pluck('id')->all() === [$uncategorised->id]));
        $this->get(route('equipment.index', ['without' => 'location', 'lifecycle' => 'active']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('without', 'location')
                ->where('equipment.data', fn ($items) => collect($items)->pluck('id')->all() === [$unlocated->id]));
        $this->get(route('equipment.index', ['without' => 'anything']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('without', null)
                ->where('equipment.total', 3)
                ->where('equipment.data', fn ($items) => collect($items)->pluck('id')->contains($complete->id)));
        $this->get(route('equipment.index', ['without' => 'anything', 'lifecycle' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('equipment.total', 4));

        $source = (string) file_get_contents(resource_path('js/pages/Dashboard.vue'));
        $this->assertStringContainsString("without: 'category'", $source);
        $this->assertStringContainsString("without: 'location'", $source);
    }

    public function test_members_see_only_their_own_reservation_activity(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station, 'member', canSelfService: true);
        $otherMember = $this->createStationMember($station, 'member');

        Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'requested',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'approved',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(4),
        ]);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $otherMember->id,
            'responsible_user_id' => $otherMember->id,
            'status' => 'requested',
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(4),
        ]);
        $ownEquipment = EquipmentItem::factory()->for($station)->create([
            'custody_status' => 'checked_out',
        ]);
        $ownCheckedOut = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
        ]);
        $ownCheckedOut->items()->create([
            'equipment_item_id' => $ownEquipment->id,
            'status' => 'issued',
        ]);
        $otherEquipment = EquipmentItem::factory()->for($station)->create([
            'custody_status' => 'checked_out',
        ]);
        $otherCheckedOut = Reservation::factory()->for($station)->create([
            'requested_by_id' => $otherMember->id,
            'responsible_user_id' => $otherMember->id,
            'status' => 'checked_out',
        ]);
        $otherCheckedOut->items()->create([
            'equipment_item_id' => $otherEquipment->id,
            'status' => 'issued',
        ]);

        $this->actingAs($member)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('dashboard.mode', 'member')
                ->where('dashboard.role', 'member')
                ->where('dashboard.capabilities.can_self_service', true)
                ->where('dashboard.capabilities.can_auto_approve', false)
                ->where('dashboard.metrics.available', 0)
                ->where('dashboard.metrics.pending_approvals', 1)
                ->where('dashboard.metrics.upcoming', 1)
                ->where('dashboard.metrics.checked_out', 1)
                ->missing('dashboard.metrics.open_issues')
                ->missing('dashboard.metrics.pending_handover')
                ->where('managementWorkspace', null)
                ->where('managerSummary', null)
                ->has('memberWorkspace.attention', 3)
                ->has('memberWorkspace.equipment_in_care', 1)
                ->where('memberWorkspace.equipment_in_care.0.id', $ownCheckedOut->id)
                ->has('memberWorkspace.equipment_in_care.0.items', 1)
                ->where('memberWorkspace.equipment_in_care.0.items.0.equipment_item_id', $ownEquipment->id)
                ->where('memberWorkspace.equipment_in_care.0.items.0.equipment_item.asset_tag', $ownEquipment->asset_tag)
                ->etc());
    }

    public function test_managers_receive_governance_summaries_in_addition_to_operational_queues(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'technician');
        $members = collect([
            $this->createStationMember($station, 'member'),
            $this->createStationMember($station, 'member'),
        ]);
        Location::factory()->for($station)->count(2)->create(['is_active' => true]);
        Location::factory()->for($station)->create(['is_active' => false]);
        StationInvitation::factory()->for($station)->create(['expires_at' => now()->addDay()]);
        StationInvitation::factory()->for($station)->create(['expires_at' => now()->subDay()]);
        EquipmentItem::factory()->for($station)->create([
            'lifecycle_status' => 'active',
            'custody_status' => 'available',
            'equipment_category_id' => null,
            'current_location_id' => null,
        ]);
        $unavailableEquipment = EquipmentItem::factory()->for($station)->create([
            'lifecycle_status' => 'active',
            'custody_status' => 'checked_out',
            'equipment_category_id' => null,
            'current_location_id' => null,
        ]);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $members->first()->id,
            'responsible_user_id' => $members->first()->id,
            'status' => 'requested',
            'created_at' => now()->subDays(2),
        ]);
        EquipmentIssue::factory()->for($station)->for($unavailableEquipment)->create([
            'status' => 'open',
            'opened_at' => now()->subDays(8),
        ]);

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.role', 'manager')
                ->where('dashboard.capabilities.can_manage', true)
                ->where('managerSummary.members', 3)
                ->where('managerSummary.managers', 1)
                ->where('managerSummary.pending_invitations', 1)
                ->where('managerSummary.active_locations', 2)
                ->where('managerSummary.active_equipment', 2)
                ->where('managerSummary.available_equipment', 1)
                ->where('managerSummary.availability_percent', 50)
                ->where('managerSummary.stale_approvals', 1)
                ->where('managerSummary.aging_issues', 1)
                ->where('managerSummary.equipment_without_category', 2)
                ->where('managerSummary.equipment_without_location', 2)
                ->where('managerSummary.expired_invitations', 1)
                ->has('managementWorkspace')
                ->etc());
    }

    public function test_managers_without_issue_or_reservation_permissions_get_no_matching_lists(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $equipment = EquipmentItem::factory()->for($station)->create();
        EquipmentIssue::factory()->for($station)->for($equipment)->create(['status' => 'open']);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $manager->id,
            'responsible_user_id' => $manager->id,
            'status' => 'requested',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);

        $this->revokeMaterialPermission($manager, 'equipment_issues.view');

        $this->actingAs($manager->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'management')
                ->where('auth.can.viewIssues', false)
                ->has('managementWorkspace.open_issues', 0)
                ->has('managementWorkspace.pending_approvals', 1)
                ->etc());

        $reservationlessManager = $this->createStationMember($station, 'manager');
        $this->revokeMaterialPermission($reservationlessManager, 'reservations.view');

        $this->actingAs($reservationlessManager->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.can.viewReservations', false)
                ->has('managementWorkspace.pending_approvals', 0)
                ->has('managementWorkspace.reservation_conflicts', 0)
                ->has('managementWorkspace.checked_out_reservations', 0)
                ->etc());
    }

    public function test_managers_get_the_maintenance_tile_figures(): void
    {
        $station = $this->createStation(['timezone' => 'UTC']);
        $manager = $this->createStationMember($station, 'manager');
        $today = now('UTC')->startOfDay();
        $camera = EquipmentItem::factory()->for($station)->create();
        $light = EquipmentItem::factory()->for($station)->create();
        $overduePlan = MaintenancePlan::factory()->forItem($camera)->create(['next_due_on' => $today->copy()->subDays(3)->toDateString()]);
        EquipmentIssue::factory()->for($station)->for($camera)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $overduePlan->id,
            'scheduled_for' => $today->copy()->subDays(3)->toDateString(),
        ]);
        MaintenancePlan::factory()->forItem($light)->create(['next_due_on' => $today->copy()->addDays(5)->toDateString(), 'lead_days' => 14]);
        MaintenancePlan::factory()->forItem($light)->create(['next_due_on' => $today->copy()->addMonths(8)->toDateString()]);
        $late = EquipmentItem::factory()->for($station)->create(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->for($late)->create(['expected_back_on' => $today->copy()->subDay()->toDateString()]);
        $onTime = EquipmentItem::factory()->for($station)->create(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->for($onTime)->create(['expected_back_on' => $today->copy()->addWeek()->toDateString()]);
        // Another station never weighs on the tile.
        $foreign = EquipmentItem::factory()->for($this->createStation())->create(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($foreign->station)->for($foreign)->create(['expected_back_on' => $today->copy()->subDay()->toDateString()]);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'management')
                ->where('maintenanceSummary', ['due' => 2, 'overdue' => 1, 'in_progress' => 2, 'late' => 1])
                ->etc());
    }

    public function test_the_maintenance_tile_is_only_for_managers_who_may_view_issues(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $this->revokeMaterialPermission($manager, 'equipment_issues.view');
        $camera = EquipmentItem::factory()->for($station)->create(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->for($camera)->create();

        $this->actingAs($member)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'member')
                ->where('maintenanceSummary', null)
                ->etc());

        $this->actingAs($manager->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'management')
                ->where('maintenanceSummary', null)
                ->etc());

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.mode', 'no_station')
                ->where('maintenanceSummary', null)
                ->etc());

        $source = file_get_contents(resource_path('js/pages/Dashboard.vue')) ?: '';
        $card = file_get_contents(resource_path('js/components/maintenance/MaintenanceDashboardCard.vue')) ?: '';

        $this->assertStringContainsString('<MaintenanceDashboardCard', $source);
        $this->assertStringContainsString('v-if="maintenanceSummary"', $source);

        foreach (['À prévoir', 'En retard', 'En cours', 'Retour dépassé', "maintenanceIndex({ query: { tab: 'in_progress' } })"] as $needle) {
            $this->assertStringContainsString($needle, $card);
        }
    }

    public function test_dashboard_does_not_lazy_load_relations_or_leak_media_rows(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station, 'member');

        foreach (range(1, 3) as $index) {
            $equipment = EquipmentItem::factory()->for($station)->create([
                'custody_status' => 'checked_out',
            ]);
            $reservation = Reservation::factory()->for($station)->create([
                'requested_by_id' => $member->id,
                'responsible_user_id' => $member->id,
                'status' => 'checked_out',
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addHours($index),
            ]);
            $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);
            EquipmentIssue::factory()->for($station)->for($equipment)->create(['status' => 'open']);
        }

        Model::preventLazyLoading();

        try {
            $response = $this->actingAs($manager)->get(route('dashboard'))->assertOk();
        } finally {
            Model::preventLazyLoading(false);
        }

        $response->assertInertia(fn (Assert $page) => $page
            ->has('managementWorkspace.checked_out_reservations', 3)
            ->missing('managementWorkspace.checked_out_reservations.0.items.0.equipment_item.attachments')
            ->missing('managementWorkspace.checked_out_reservations.0.items.0.equipment_item.image_url')
            ->etc());

        Model::preventLazyLoading();

        try {
            $this->actingAs($member)->get(route('dashboard'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('memberWorkspace.equipment_in_care', 3)
                    ->missing('memberWorkspace.equipment_in_care.0.items.0.equipment_item.attachments')
                    ->etc());
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_dashboard_page_gates_feature_links_and_keeps_the_decision_dialog(): void
    {
        $source = (string) file_get_contents(resource_path('js/pages/Dashboard.vue'));

        foreach ([
            'can.checkout',
            'can.createReservations',
            'can.viewReservations',
            'can.viewEquipment',
            'can.viewIssues',
            'can.viewLedger',
            'can.manageStation',
            'can.createStation',
        ] as $gate) {
            $this->assertStringContainsString($gate, $source);
        }

        $this->assertStringContainsString('<ReservationDecisionDialog', $source);
        $this->assertStringContainsString('v-model:open="decisionOpen"', $source);
        $this->assertStringContainsString('Vous pouvez aussi rejoindre une station via une invitation.', $source);
        $this->assertStringContainsString('Demandez à un responsable de vous inviter', $source);

        foreach (['Autorisé', 'Par un responsable', 'Validation requise'] as $capabilityLabel) {
            $this->assertStringContainsString($capabilityLabel, $source);
        }

        foreach (['metrics.upcoming', 'metrics.available', 'agenda.today', 'agenda.week', "view: 'calendar'"] as $binding) {
            $this->assertStringContainsString($binding, $source);
        }

        $this->assertStringNotContainsString('<Head', $source);
        $this->assertStringNotContainsString('Chiffre d’affaires', $source);
    }

    private function dashboardTitleFor(User $user): string
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));

        $response = $this->actingAs($user)
            ->get(route('dashboard'), [Header::INERTIA => 'true', Header::VERSION => $version ?? ''])
            ->assertOk();

        $head = implode("\n", $response->json('props.'.HeadManager::INERTIA_PROP));
        $this->assertMatchesRegularExpression('/<title[^>]*>([^<]+)<\/title>/', $head);
        preg_match('/<title[^>]*>([^<]+)<\/title>/', $head, $matches);

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    }
}
