<?php

namespace Tests\Feature;

use App\Actions\Stations\AssignStationTeamRole;
use App\Models\EquipmentItem;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationIndexTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_reservation_task_lists_apply_server_side_role_and_attention_filters_beyond_the_calendar_month(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $otherMember = $this->createStationMember($station);
        $overdue = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subMonth(),
        ]);
        $overdue->items()->create([
            'equipment_item_id' => EquipmentItem::factory()->for($station)->create()->id,
            'status' => 'issued',
        ]);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $otherMember->id,
            'responsible_user_id' => $otherMember->id,
            'status' => 'approved',
        ]);
        Reservation::factory()->create([
            'status' => 'checked_out',
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subMonth(),
        ]);

        $this->actingAs($manager)
            ->get(route('reservations.index', ['view' => 'list', 'attention' => 'overdue']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Index')
                ->where('filters.view', 'list')
                ->where('filters.attention', 'overdue')
                ->where('filters.scope', 'all')
                ->where('canManage', true)
                ->has('responsiblePeople', 3)
                ->has('reservations.data', 1)
                ->where('reservations.data.0.id', $overdue->id)
                ->etc());

        $this->actingAs($member)
            ->get(route('reservations.index', ['view' => 'list', 'scope' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.scope', 'mine')
                ->where('canManage', false)
                ->where('responsiblePeople', [['id' => $member->id, 'name' => $member->name]])
                ->has('reservations.data', 1)
                ->where('reservations.data.0.id', $overdue->id)
                ->etc());
    }

    public function test_reservation_calendar_is_complete_while_task_lists_are_paginated(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $startsAt = now($station->timezone)->startOfMonth()->addDays(2)->setTime(9, 0)->utc();

        Reservation::factory()->count(501)->for($station)->create([
            'requested_by_id' => $manager->id,
            'responsible_user_id' => $manager->id,
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
        ]);

        $this->actingAs($manager)
            ->get(route('reservations.index', ['view' => 'calendar']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations', 501)
                ->where('month', now($station->timezone)->format('Y-m'))
                ->where('timezone', $station->timezone)
                ->etc());

        $this->get(route('reservations.index', ['view' => 'list']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservations.total', 501)
                ->has('reservations.data', 50)
                ->has('reservations.links')
                ->etc());
    }

    public function test_calendar_filters_by_month_status_and_responsible_person(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        // The 21st of next month: never on the visible grid of the current month, which also shows the
        // adjacent-month days completing its first and last weeks.
        $nextMonth = now($station->timezone)->startOfMonth()->addMonthNoOverflow()->addDays(20)->setTime(10, 0)->utc();
        $inNextMonth = Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'requested',
            'starts_at' => $nextMonth,
            'ends_at' => $nextMonth->addHours(2),
        ]);
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $manager->id,
            'responsible_user_id' => $manager->id,
            'status' => 'approved',
            'starts_at' => $nextMonth,
            'ends_at' => $nextMonth->addHours(2),
        ]);
        $month = $nextMonth->setTimezone($station->timezone)->format('Y-m');

        $this->actingAs($manager)
            ->get(route('reservations.index', ['month' => $month]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('month', $month)
                ->where('filters.view', 'calendar')
                ->has('reservations', 2)
                ->etc());

        $this->get(route('reservations.index', ['month' => $month, 'status' => 'requested']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'requested')
                ->has('reservations', 1)
                ->where('reservations.0.id', $inNextMonth->id)
                ->etc());

        $this->get(route('reservations.index', ['month' => $month, 'responsible' => $member->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.responsible', $member->id)
                ->has('reservations', 1)
                ->where('reservations.0.id', $inNextMonth->id)
                ->etc());

        $this->get(route('reservations.index', ['month' => 'not-a-month', 'view' => 'bogus', 'status' => 'bogus']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('month', now($station->timezone)->format('Y-m'))
                ->where('filters.view', 'calendar')
                ->where('filters.status', null)
                ->has('reservations', 0)
                ->etc());
    }

    public function test_the_calendar_loads_the_adjacent_month_days_shown_by_the_month_grid(): void
    {
        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        $reservationOn = function (string $localStart, string $title) use ($station, $manager): Reservation {
            $startsAt = Carbon::parse($localStart, $station->timezone)->utc();

            return Reservation::factory()->for($station)->create([
                'requested_by_id' => $manager->id,
                'responsible_user_id' => $manager->id,
                'status' => 'approved',
                'title' => $title,
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->clone()->addHour(),
            ]);
        };

        // The December 2026 grid starts on Monday 30 November and shows the first days of January.
        $leading = $reservationOn('2026-11-30 00:15', 'Leading day');
        $inMonth = $reservationOn('2026-12-15 09:00', 'In the month');
        $trailing = $reservationOn('2027-01-02 09:00', 'Trailing day');
        $reservationOn('2026-11-29 22:00', 'Before the grid');
        $reservationOn('2027-01-20 09:00', 'After the grid');

        $this->actingAs($manager)
            ->get(route('reservations.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('month', '2026-12')
                ->has('reservations', 3)
                ->where('reservations', fn ($reservations) => collect($reservations)->pluck('id')->sort()->values()->all()
                    === collect([$leading->id, $inMonth->id, $trailing->id])->sort()->values()->all())
                ->etc());
    }

    /**
     * EnsureActiveStation now only offers station creation to users who may create one; everybody else
     * lands on the dashboard onboarding instead of a page they would be refused on.
     */
    public function test_station_less_users_are_sent_to_station_creation_or_the_dashboard_onboarding(): void
    {
        $mayCreateTheFirstStation = User::factory()->create();
        app(AssignStationTeamRole::class)->handle($mayCreateTheFirstStation);

        $this->actingAs($mayCreateTheFirstStation)
            ->get(route('reservations.index'))
            ->assertRedirect(route('stations.create'));

        $this->actingAs(User::factory()->create())
            ->get(route('reservations.index'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_handover_and_inspection_queues_follow_line_statuses_like_the_dashboard(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $toHandOver = $this->reservationWithLines($station, $member, 'approved', ['reserved']);
        $partlyHandedOver = $this->reservationWithLines($station, $member, 'checked_out', ['issued', 'reserved']);
        $fullyOut = $this->reservationWithLines($station, $member, 'checked_out', ['issued']);
        $partlyReturned = $this->reservationWithLines($station, $member, 'checked_out', ['return_reported', 'issued']);
        $returnPending = $this->reservationWithLines($station, $member, 'return_pending', ['return_reported']);
        $this->reservationWithLines($station, $member, 'requested', ['reserved']);
        $this->reservationWithLines($station, $member, 'completed', ['returned']);
        $this->reservationWithLines($this->createStation(), $this->createStationMember(), 'approved', ['reserved']);

        $this->actingAs($manager)
            ->get(route('reservations.index', ['view' => 'list', 'attention' => 'handover']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.attention', 'handover')
                ->where('reservations.data', fn (mixed $rows): bool => collect($rows)->pluck('id')->sort()->values()->all()
                    === collect([$toHandOver->id, $partlyHandedOver->id])->sort()->values()->all())
                ->etc());

        $this->actingAs($manager)
            ->get(route('reservations.index', ['view' => 'list', 'attention' => 'inspection']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.attention', 'inspection')
                ->where('reservations.data', fn (mixed $rows): bool => collect($rows)->pluck('id')->sort()->values()->all()
                    === collect([$partlyReturned->id, $returnPending->id])->sort()->values()->all())
                ->etc());

        $this->assertNotContains($fullyOut->id, [$toHandOver->id, $partlyHandedOver->id, $partlyReturned->id, $returnPending->id]);

        $this->actingAs($manager)
            ->get(route('reservations.index', ['view' => 'list', 'attention' => 'everything']))
            ->assertInertia(fn (Assert $page) => $page->where('filters.attention', null)->etc());
    }

    public function test_overdue_and_due_today_lists_leave_out_returns_waiting_for_inspection_like_the_dashboard(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 09:00', 'Europe/Zurich'));
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $stillOut = $this->reservationWithLines($station, $member, 'checked_out', ['issued']);
        $partlyReturned = $this->reservationWithLines($station, $member, 'checked_out', ['return_reported', 'issued']);
        $awaitingInspection = $this->reservationWithLines($station, $member, 'return_pending', ['return_reported']);
        $dueTodayOut = $this->reservationWithLines($station, $member, 'checked_out', ['issued']);
        $dueTodayReturned = $this->reservationWithLines($station, $member, 'return_pending', ['return_reported']);

        foreach ([$stillOut, $partlyReturned, $awaitingInspection] as $reservation) {
            $reservation->update(['starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(2)]);
        }

        foreach ([$dueTodayOut, $dueTodayReturned] as $reservation) {
            $reservation->update(['starts_at' => now()->subDays(2), 'ends_at' => now()->addHours(6)]);
        }

        $listed = fn (string $attention): array => collect($this->actingAs($manager)
            ->get(route('reservations.index', ['view' => 'list', 'attention' => $attention]))
            ->assertOk()
            ->viewData('page')['props']['reservations']['data'])
            ->pluck('id')->sort()->values()->all();

        $this->assertSame(collect([$stillOut->id, $partlyReturned->id])->sort()->values()->all(), $listed('overdue'));
        $this->assertSame([$dueTodayOut->id], $listed('due_today'));

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.metrics.overdue', 2)
                ->where('dashboard.metrics.due_today', 1)
                ->etc());
    }

    public function test_production_crew_read_the_calendar_bookings_of_their_production_in_detail(): void
    {
        $station = $this->createStation();
        $crewMember = $this->createStationMember($station);
        $colleague = $this->createStationMember($station);
        $production = Production::factory()->for($station)->create(['name' => 'Temps Présent']);
        $production->crew()->attach($crewMember->id, ['role_label' => 'Cadreuse']);
        $otherProduction = Production::factory()->for($station)->create();
        $startsAt = now($station->timezone)->startOfMonth()->addDays(10)->setTime(9, 0)->utc();
        $shared = Reservation::factory()->for($station)->approved()->create([
            'requested_by_id' => $colleague->id,
            'responsible_user_id' => $colleague->id,
            'production_id' => $production->id,
            'title' => 'Tournage TP',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(4),
        ]);
        $other = Reservation::factory()->for($station)->approved()->create([
            'requested_by_id' => $colleague->id,
            'responsible_user_id' => $colleague->id,
            'production_id' => $otherProduction->id,
            'title' => 'Autre tournage',
            'starts_at' => $startsAt->addDay(),
            'ends_at' => $startsAt->addDay()->addHours(4),
        ]);

        $this->actingAs($crewMember)->get(route('reservations.show', $shared))->assertOk();

        $this->actingAs($crewMember)
            ->get(route('reservations.index', ['scope' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations', 2)
                ->where('reservations.0.id', $other->id)
                ->where('reservations.0.title', 'Réservé')
                ->where('reservations.0.can_view_details', false)
                ->where('reservations.1.id', $shared->id)
                ->where('reservations.1.title', 'Tournage TP')
                ->where('reservations.1.production.name', 'Temps Présent')
                ->where('reservations.1.can_view_details', true)
                ->etc());
    }

    public function test_members_read_the_station_calendar_anonymised_but_keep_their_own_list(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $colleague = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $production = Production::factory()->for($station)->create();
        $startsAt = now($station->timezone)->startOfMonth()->addDays(10)->setTime(9, 0)->utc();
        $mine = Reservation::factory()->for($station)->approved()->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'title' => 'Mon tournage',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(4),
        ]);
        $theirs = Reservation::factory()->for($station)->approved()->create([
            'requested_by_id' => $colleague->id,
            'responsible_user_id' => $colleague->id,
            'production_id' => $production->id,
            'title' => 'Tournage confidentiel',
            'purpose' => 'Sujet sensible',
            'destination' => 'Genève',
            'starts_at' => $startsAt->addDay(),
            'ends_at' => $startsAt->addDay()->addHours(4),
        ]);
        $theirs->items()->create(['equipment_item_id' => EquipmentItem::factory()->for($station)->create()->id]);
        Reservation::factory()->approved()->create(['starts_at' => $startsAt, 'ends_at' => $startsAt->addHour()]);

        $this->actingAs($member)
            ->get(route('reservations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.scope', 'mine')
                ->has('reservations', 1)
                ->etc());

        $this->actingAs($member)
            ->get(route('reservations.index', ['scope' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.scope', 'all')
                ->where('canManage', false)
                ->has('reservations', 2)
                ->where('reservations.0.id', $theirs->id)
                ->where('reservations.0.title', 'Réservé')
                ->where('reservations.0.purpose', '')
                ->where('reservations.0.destination', '')
                ->where('reservations.0.production', null)
                ->where('reservations.0.items', [])
                ->where('reservations.0.can_view_details', false)
                ->where('reservations.0.responsible_user', ['id' => $colleague->id, 'name' => $colleague->name])
                ->where('reservations.1.id', $mine->id)
                ->where('reservations.1.title', 'Mon tournage')
                ->where('reservations.1.can_view_details', true)
                ->etc());

        $this->actingAs($member)
            ->get(route('reservations.index', ['view' => 'list', 'scope' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.scope', 'mine')
                ->where('reservations.data', fn (mixed $rows): bool => collect($rows)->pluck('id')->all() === [$mine->id])
                ->etc());

        $this->actingAs($member)->get(route('reservations.show', $theirs))->assertForbidden();

        $this->actingAs($manager)
            ->get(route('reservations.index', ['scope' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservations.0.title', 'Tournage confidentiel')
                ->where('reservations.0.can_view_details', true)
                ->etc());
    }

    /**
     * @param  list<string>  $lineStatuses
     */
    private function reservationWithLines(Station $station, User $user, string $status, array $lineStatuses): Reservation
    {
        $reservation = Reservation::factory()->for($station)->create([
            'requested_by_id' => $user->id,
            'responsible_user_id' => $user->id,
            'status' => $status,
        ]);

        foreach ($lineStatuses as $lineStatus) {
            $reservation->items()->create([
                'equipment_item_id' => EquipmentItem::factory()->for($station)->create()->id,
                'status' => $lineStatus,
            ]);
        }

        return $reservation;
    }
}
