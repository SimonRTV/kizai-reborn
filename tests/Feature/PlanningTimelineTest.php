<?php

namespace Tests\Feature;

use App\Actions\Reservations\BuildPlanningTimeline;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class PlanningTimelineTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
        // Wednesday 21 October 2026, 10:00 in Zurich (summer time).
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_every_member_opens_the_read_only_station_planning_from_the_navigation(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $equipment = EquipmentItem::factory()->for($station)->create(['name' => 'Caméra A']);

        $this->actingAs($member)
            ->get(route('planning.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('planning/Index')
                ->where('filters.from', '2026-09-21')
                ->where('filters.days', 126)
                ->where('filters.group', 'category')
                ->where('groups', ['category', 'kit', 'vehicle', 'production'])
                ->where('window.starts_at', '2026-09-20T22:00:00Z')
                ->where('window.to', '2027-01-24')
                ->where('window.current_from', '2026-10-19')
                ->where('window.today', '2026-10-21')
                ->has('columns', 126)
                ->where('columns.30.date', '2026-10-21')
                ->where('columns.30.is_today', true)
                ->where('columns.33.is_weekend', true)
                ->has('rows.data', 1)
                ->where('rows.data.0.id', $equipment->id)
                ->where('rows.data.0.href', "/equipment/{$equipment->id}")
                ->where('canManage', false)
                ->where('canCreate', true)
                ->where('navigation.material', fn (mixed $items): bool => collect($items)->contains(
                    fn (array $item): bool => $item['key'] === 'planning' && $item['title'] === 'Planning' && $item['href'] === '/planning',
                ))
                ->where('navigation.material', fn (mixed $items): bool => collect($items)->firstWhere('key', 'reservations')['title'] === 'Mes réservations'));
    }

    public function test_the_planning_needs_the_reservation_permission_and_a_login(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $this->revokeMaterialPermission($member, 'reservations.view');

        $this->get(route('planning.index'))->assertRedirect(route('login'));
        $this->actingAs($member)->get(route('planning.index'))->assertForbidden();
    }

    public function test_unknown_filters_fall_back_and_groups_follow_the_viewer_permissions(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $this->revokeMaterialPermission($member, 'productions.view');

        $this->actingAs($member)
            ->get(route('planning.index', ['from' => '2026-02-31', 'days' => 'x', 'group' => 'production', 'category' => 'x', 'page' => -3]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.from', '2026-09-21')
                ->where('filters.days', 126)
                ->where('filters.group', 'category')
                ->where('filters.category', null)
                ->where('filters.page', 1)
                ->where('groups', ['category', 'kit', 'vehicle']));
    }

    public function test_the_timeline_loads_any_period_up_to_a_bounded_length(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $equipment = EquipmentItem::factory()->for($station)->create();
        $nextYear = $this->reservation($station, $manager, $equipment, 'approved', '2027-09-01 12:00', '2027-09-02 12:00');

        $this->actingAs($manager)
            ->get(route('planning.index', ['from' => '2026-10-19', 'days' => 400]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('window.days', 400)
                ->where('window.to', '2027-11-22')
                ->where('bars.0.reservation_id', $nextYear->id)
                ->where('bars.0.offset_start', 317.5)
                ->where('bars.0.offset_end', 318.5)
                ->reloadOnly(['window', 'bars'], fn (Assert $reload) => $reload
                    ->has('bars', 1)
                    ->missing('categories')));

        $this->actingAs($manager)
            ->get(route('planning.index', ['from' => '2026-10-19', 'days' => 90000]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('window.days', BuildPlanningTimeline::MAX_WINDOW_DAYS)
                ->has('columns', BuildPlanningTimeline::MAX_WINDOW_DAYS));

        $this->actingAs($manager)
            ->get(route('planning.index', ['days' => 14]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('window.from', '2026-10-19')
                ->where('window.to', '2026-11-01'));
    }

    public function test_equipment_rows_are_sorted_by_category_and_filtered(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $cameras = EquipmentCategory::factory()->for($station)->create(['name' => 'Caméras']);
        $audio = EquipmentCategory::factory()->for($station)->create(['name' => 'Audio']);
        $studio = Location::factory()->for($station)->create();
        $micro = EquipmentItem::factory()->for($station)->create(['equipment_category_id' => $audio->id, 'name' => 'Micro HF', 'asset_tag' => 'AUD-001']);
        $camera = EquipmentItem::factory()->for($station)->create(['equipment_category_id' => $cameras->id, 'name' => 'Caméra cinéma', 'asset_tag' => 'CAM-001', 'current_location_id' => $studio->id]);
        $loose = EquipmentItem::factory()->for($station)->create(['equipment_category_id' => null, 'name' => 'Adaptateur 100%', 'asset_tag' => 'ADA-001']);
        $inMaintenance = EquipmentItem::factory()->for($station)->inMaintenance()->create(['equipment_category_id' => $cameras->id, 'name' => 'Zoom', 'asset_tag' => 'CAM-002']);
        EquipmentItem::factory()->for($station)->retired()->create(['equipment_category_id' => $cameras->id]);
        EquipmentItem::factory()->for($station)->missing()->create(['equipment_category_id' => $cameras->id]);
        EquipmentItem::factory()->create(['name' => 'Autre station']);

        $rows = fn (array $filters = []): array => $this->timeline($station, $manager, $filters)['rows']->items();

        $this->assertSame([$micro->id, $camera->id, $inMaintenance->id, $loose->id], array_column($rows(), 'id'));
        $this->assertSame(['Audio', 'Caméras', 'Caméras', 'Sans catégorie'], array_column($rows(), 'group'));
        $this->assertSame([
            'id' => $camera->id,
            'type' => 'equipment',
            'label' => 'Caméra cinéma',
            'code' => 'CAM-001',
            'sublabel' => 'Caméras',
            'group' => 'Caméras',
            'href' => "/equipment/{$camera->id}",
            'band' => null,
        ], $rows()[1]);
        $this->assertSame([$camera->id, $inMaintenance->id], array_column($rows(['category' => $cameras->id]), 'id'));
        $this->assertSame([$camera->id], array_column($rows(['location' => $studio->id]), 'id'));
        $this->assertSame([$micro->id], array_column($rows(['search' => 'hf']), 'id'));
        $this->assertSame([$loose->id], array_column($rows(['search' => '100%']), 'id'));
        $this->assertSame([], array_column($rows(['search' => '_']), 'id'));
    }

    public function test_equipment_bars_cover_blocking_reservations_overlapping_the_window(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $equipment = EquipmentItem::factory()->for($station)->create();
        $approved = $this->reservation($station, $member, $equipment, 'approved', '2026-10-22 09:00', '2026-10-23 17:00', ['title' => 'Tournage A']);
        $requested = $this->reservation($station, $member, $equipment, 'requested', '2026-10-30 09:00', '2026-11-03 17:00');
        $this->reservation($station, $member, $equipment, 'cancelled', '2026-10-22 09:00', '2026-10-23 17:00');
        $this->reservation($station, $member, $equipment, 'completed', '2026-10-20 09:00', '2026-10-20 17:00');
        $this->reservation($station, $member, $equipment, 'approved', '2026-11-02 00:00', '2026-11-03 00:00');
        $this->reservation($station, $member, $equipment, 'approved', '2026-10-10 09:00', '2026-10-19 00:00');
        $notIssued = $this->reservation($station, $member, $equipment, 'checked_out', '2026-10-24 09:00', '2026-10-25 17:00');
        $notIssued->items()->update(['status' => 'not_issued']);

        $bars = $this->timeline($station, $manager)['bars'];

        $this->assertSame([$approved->id, $requested->id], array_column($bars, 'reservation_id'));
        $this->assertSame([
            'id' => "reservation:{$approved->id}:{$equipment->id}",
            'row_id' => $equipment->id,
            'reservation_id' => $approved->id,
            'title' => 'Tournage A',
            'status' => 'approved',
            'starts_at' => '2026-10-22T07:00:00Z',
            'ends_at' => '2026-10-23T15:00:00Z',
            'booked_ends_at' => '2026-10-23T15:00:00Z',
            'kind' => 'reservation',
            'can_view_details' => true,
            'responsible' => $member->name,
            'production' => null,
            'vehicle' => null,
            'items_count' => 1,
            'open_ended' => false,
            'offset_start' => 3.375,
            'offset_end' => 4.7083,
            'clipped_start' => false,
            'clipped_end' => false,
        ], $bars[0]);
        $this->assertSame(14.0, $bars[1]['offset_end']);
        $this->assertTrue($bars[1]['clipped_end']);
    }

    public function test_members_only_see_their_own_reservations_in_detail(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $colleague = $this->createStationMember($station);
        $production = Production::factory()->for($station)->create(['code' => 'JDS', 'name' => 'Journal du soir']);
        $equipment = EquipmentItem::factory()->for($station)->create();
        $mine = $this->reservation($station, $member, $equipment, 'approved', '2026-10-22 09:00', '2026-10-22 17:00', ['title' => 'Mon tournage', 'production_id' => $production->id]);
        $theirs = $this->reservation($station, $colleague, $equipment, 'approved', '2026-10-23 09:00', '2026-10-23 17:00', ['title' => 'Tournage confidentiel', 'production_id' => $production->id]);

        $this->actingAs($member)
            ->get(route('planning.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('bars', 2)
                ->where('bars.0.reservation_id', $mine->id)
                ->where('bars.0.title', 'Mon tournage')
                ->where('bars.0.can_view_details', true)
                ->where('bars.0.production', ['id' => $production->id, 'code' => 'JDS', 'name' => 'Journal du soir'])
                ->where('bars.1.reservation_id', $theirs->id)
                ->where('bars.1.title', 'Réservé')
                ->where('bars.1.can_view_details', false)
                ->where('bars.1.production', null)
                ->where('bars.1.responsible', $colleague->name));

        $managerBars = $this->timeline($station, $manager)['bars'];

        $this->assertSame(['Mon tournage', 'Tournage confidentiel'], array_column($managerBars, 'title'));
        $this->assertSame([true, true], array_column($managerBars, 'can_view_details'));
    }

    public function test_equipment_still_out_extends_its_bar_until_now_and_from_an_early_pickup(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $equipment = EquipmentItem::factory()->for($station)->checkedOut()->create();
        $notCollected = EquipmentItem::factory()->for($station)->create();
        $overdue = $this->reservation($station, $manager, $equipment, 'checked_out', '2026-10-12 09:00', '2026-10-15 17:00');
        $overdue->items()->update(['status' => 'issued', 'issued_at' => Carbon::parse('2026-10-12 07:00:00', 'UTC')]);
        $noShow = $this->reservation($station, $manager, $notCollected, 'approved', '2026-10-12 09:00', '2026-10-15 17:00');
        $early = $this->reservation($station, $manager, $notCollected, 'checked_out', '2026-10-28 09:00', '2026-10-29 17:00');
        $early->items()->update(['status' => 'issued', 'issued_at' => Carbon::parse('2026-10-21 07:30:00', 'UTC')]);

        $bars = collect($this->timeline($station, $manager)['bars'])->keyBy('reservation_id');

        $this->assertFalse($bars->has($noShow->id));
        $this->assertSame('overdue', $bars[$overdue->id]['kind']);
        $this->assertSame('2026-10-21T08:00:00Z', $bars[$overdue->id]['ends_at']);
        $this->assertSame('2026-10-15T15:00:00Z', $bars[$overdue->id]['booked_ends_at']);
        $this->assertSame(0.0, $bars[$overdue->id]['offset_start']);
        $this->assertTrue($bars[$overdue->id]['clipped_start']);
        $this->assertSame(2.4167, $bars[$overdue->id]['offset_end']);
        $this->assertSame('reservation', $bars[$early->id]['kind']);
        $this->assertSame('2026-10-21T07:30:00Z', $bars[$early->id]['starts_at']);
    }

    public function test_maintenance_bars_follow_expected_returns_and_scheduled_preventive_work(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $planned = EquipmentItem::factory()->for($station)->inMaintenance()->create(['asset_tag' => 'CAM-001']);
        $unplanned = EquipmentItem::factory()->for($station)->inMaintenance()->create(['asset_tag' => 'CAM-002']);
        $serviced = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'CAM-003']);
        EquipmentIssue::factory()->for($station)->create([
            'equipment_item_id' => $planned->id,
            'opened_at' => Carbon::parse('2026-10-20 06:00:00', 'UTC'),
            'expected_back_on' => '2026-10-24',
            'description' => 'Capteur rayé',
            'vendor' => 'Atelier secret',
        ]);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $planned->id, 'status' => 'resolved', 'expected_back_on' => '2026-12-24']);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $unplanned->id, 'opened_at' => Carbon::parse('2026-10-01 06:00:00', 'UTC')]);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $serviced->id, 'type' => 'preventive', 'scheduled_for' => '2026-10-27']);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $serviced->id, 'type' => 'preventive', 'scheduled_for' => '2026-12-27']);

        $bars = collect($this->timeline($station, $member)['bars'])->keyBy('row_id');

        $this->assertCount(3, $bars);
        $this->assertSame('maintenance', $bars[$planned->id]['kind']);
        $this->assertSame('En maintenance · retour prévu le 24.10.2026', $bars[$planned->id]['title']);
        $this->assertSame('2026-10-20T06:00:00Z', $bars[$planned->id]['starts_at']);
        $this->assertSame('2026-10-23T22:00:00Z', $bars[$planned->id]['ends_at']);
        $this->assertSame(5.0, $bars[$planned->id]['offset_end']);
        $this->assertFalse($bars[$planned->id]['open_ended']);
        $this->assertNull($bars[$planned->id]['reservation_id']);
        $this->assertFalse($bars[$planned->id]['can_view_details']);
        $this->assertTrue($bars[$unplanned->id]['open_ended']);
        $this->assertTrue($bars[$unplanned->id]['clipped_start']);
        $this->assertTrue($bars[$unplanned->id]['clipped_end']);
        $this->assertSame('En maintenance · retour non planifié', $bars[$unplanned->id]['title']);
        $this->assertSame('preventive', $bars[$serviced->id]['status']);
        $this->assertSame('Entretien préventif prévu', $bars[$serviced->id]['title']);
        $this->assertSame([8.0, 9.0], [$bars[$serviced->id]['offset_start'], $bars[$serviced->id]['offset_end']]);
        $this->assertStringNotContainsString('Atelier', json_encode($bars->all(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Capteur', json_encode($bars->all(), JSON_THROW_ON_ERROR));
    }

    public function test_the_window_is_counted_in_station_days_across_the_end_of_summer_time(): void
    {
        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        $equipment = EquipmentItem::factory()->for($station)->create();
        $acrossChange = $this->reservation($station, $manager, $equipment, 'approved', '2026-10-25 12:00', '2026-10-26 12:00');
        $lastEvening = $this->reservation($station, $manager, $equipment, 'approved', '2026-11-01 20:00', '2026-11-01 23:30');
        $this->reservation($station, $manager, $equipment, 'approved', '2026-11-02 00:00', '2026-11-02 08:00');
        $firstNight = $this->reservation($station, $manager, $equipment, 'approved', '2026-10-18 20:00', '2026-10-19 00:30');

        $timeline = $this->timeline($station, $manager, ['from' => '2026-10-19', 'days' => 14]);
        $bars = collect($timeline['bars'])->keyBy('reservation_id');

        $this->assertSame('2026-10-18T22:00:00Z', $timeline['window']['starts_at']);
        $this->assertSame('2026-11-01T23:00:00Z', $timeline['window']['ends_at']);
        $this->assertSame('2026-11-01', $timeline['window']['to']);
        $this->assertSame([$firstNight->id, $acrossChange->id, $lastEvening->id], $bars->keys()->all());
        $this->assertSame('2026-10-25T11:00:00Z', $bars[$acrossChange->id]['starts_at']);
        $this->assertSame([6.5, 7.5], [$bars[$acrossChange->id]['offset_start'], $bars[$acrossChange->id]['offset_end']]);
        $this->assertSame([13.8333, 13.9792], [$bars[$lastEvening->id]['offset_start'], $bars[$lastEvening->id]['offset_end']]);
        $this->assertSame([0.0, 0.0208], [$bars[$firstNight->id]['offset_start'], $bars[$firstNight->id]['offset_end']]);
        $this->assertTrue($bars[$firstNight->id]['clipped_start']);

        $week = $this->timeline($station, $manager, ['from' => '2026-03-23', 'days' => 7]);

        $this->assertSame('2026-03-22T23:00:00Z', $week['window']['starts_at']);
        $this->assertSame('2026-03-29T22:00:00Z', $week['window']['ends_at']);
        $this->assertCount(7, $week['columns']);
    }

    public function test_kit_rows_show_the_bookings_of_their_members_and_leave_vans_out(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $kit = Kit::factory()->for($station)->create(['name' => 'Kit caméra ENG']);
        $members = EquipmentItem::factory()->for($station)->count(2)->create();
        $kit->equipmentItems()->attach($members->modelKeys());
        Kit::factory()->for($station)->archived()->create();
        Vehicle::factory()->for($station)->withLoadout()->create();
        $partial = $this->reservation($station, $manager, $members->first(), 'approved', '2026-10-22 09:00', '2026-10-22 17:00');

        $timeline = $this->timeline($station, $manager, ['group' => 'kit']);
        $rows = $timeline['rows']->items();

        $this->assertSame([$kit->id], array_column($rows, 'id'));
        $this->assertSame('kit', $rows[0]['type']);
        $this->assertSame("/kits/{$kit->id}", $rows[0]['href']);
        $this->assertStringStartsWith('2 éléments', $rows[0]['sublabel']);
        $this->assertSame([$partial->id], array_column($timeline['bars'], 'reservation_id'));
        $this->assertSame(1, $timeline['bars'][0]['items_count']);
    }

    public function test_van_rows_cover_the_chassis_the_loadout_and_reservations_travelling_in_the_van(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $vehicle = Vehicle::factory()->for($station)->withLoadout(2)->create(['plate' => 'VD 100 001']);
        $vehicle->load('kit.equipmentItems');
        Vehicle::factory()->for($station)->archived()->create();
        $fitted = $vehicle->kit->equipmentItems->firstWhere('id', '!=', $vehicle->equipment_item_id);
        $loadoutBooking = $this->reservation($station, $manager, $fitted, 'approved', '2026-10-22 09:00', '2026-10-22 17:00');
        $travelling = $this->reservation($station, $manager, EquipmentItem::factory()->for($station)->create(), 'approved', '2026-10-26 09:00', '2026-10-26 17:00', ['vehicle_id' => $vehicle->id]);
        $vehicle->equipmentItem->update(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $vehicle->equipment_item_id, 'expected_back_on' => '2026-10-22']);

        $timeline = $this->timeline($station, $manager, ['group' => 'vehicle']);
        $rows = $timeline['rows']->items();

        $this->assertSame([$vehicle->id], array_column($rows, 'id'));
        $this->assertSame('VD 100 001', $rows[0]['code']);
        $this->assertSame('2 équipements embarqués', $rows[0]['sublabel']);
        $bars = collect($timeline['bars']);
        $this->assertEqualsCanonicalizing([$loadoutBooking->id, $travelling->id, null], $bars->pluck('reservation_id')->all());
        $this->assertSame(0, $bars->firstWhere('reservation_id', $travelling->id)['items_count']);
        $this->assertStringStartsWith($vehicle->equipmentItem->asset_tag.' · En maintenance', $bars->firstWhere('kind', 'maintenance')['title']);
        $this->assertSame([], $this->timeline($station, $manager, ['group' => 'vehicle', 'search' => 'GE 999'])['rows']->items());
    }

    public function test_active_plans_show_their_next_due_date_until_a_work_order_takes_over(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $category = EquipmentCategory::factory()->for($station)->create();
        $camera = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'CAM-001', 'equipment_category_id' => $category->id]);
        $lens = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'OBJ-001']);
        $inWorkshop = EquipmentItem::factory()->for($station)->inMaintenance()->create(['asset_tag' => 'CAM-002', 'equipment_category_id' => $category->id]);
        MaintenancePlan::factory()->forCategory($category)->create(['next_due_on' => '2026-10-27']);
        MaintenancePlan::factory()->forItem($lens)->inactive()->create(['next_due_on' => '2026-10-27']);
        MaintenancePlan::factory()->forItem($lens)->create(['next_due_on' => '2027-03-01']);
        $opened = MaintenancePlan::factory()->forItem($lens)->create(['next_due_on' => '2026-10-22']);
        EquipmentIssue::factory()->for($station)->create([
            'equipment_item_id' => $lens->id,
            'maintenance_plan_id' => $opened->id,
            'type' => 'preventive',
            'scheduled_for' => '2026-10-29',
        ]);

        $bars = collect($this->timeline($station, $member)['bars'])->where('status', 'preventive')->groupBy('row_id');

        // The category plan marks its item in service on the due day; the one in the workshop keeps its maintenance bar only.
        $this->assertSame(['Entretien préventif prévu'], $bars[$camera->id]->pluck('title')->all());
        $this->assertSame([8.0, 9.0], [$bars[$camera->id][0]['offset_start'], $bars[$camera->id][0]['offset_end']]);
        $this->assertFalse($bars->has($inWorkshop->id));
        // The lens only shows its open work order (on its booked day): no second bar for that plan, none for
        // the inactive plan, none for the plan due outside the window.
        $this->assertSame([[10.0, 11.0]], $bars[$lens->id]->map(fn (array $bar): array => [$bar['offset_start'], $bar['offset_end']])->all());
    }

    public function test_a_plan_repeating_by_months_forecasts_its_later_occurrences_in_the_window(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $camera = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'CAM-001']);
        $van = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'VAN-001']);
        // Due before the window and already opened as a work order: only its forecast one month later shows.
        $monthly = MaintenancePlan::factory()->forItem($camera)->create(['interval_months' => 1, 'next_due_on' => '2026-09-27']);
        EquipmentIssue::factory()->for($station)->create([
            'equipment_item_id' => $camera->id,
            'maintenance_plan_id' => $monthly->id,
            'type' => 'preventive',
            'scheduled_for' => '2026-09-27',
        ]);
        MaintenancePlan::factory()->forItem($van)->byMileage()->create(['next_due_on' => '2026-10-20']);

        $bars = collect($this->timeline($station, $member)['bars'])->where('status', 'preventive')->groupBy('row_id');

        $this->assertSame(['Entretien préventif prévu (prévisionnel)'], $bars[$camera->id]->pluck('title')->all());
        $this->assertSame([8.0, 9.0], [$bars[$camera->id][0]['offset_start'], $bars[$camera->id][0]['offset_end']]);
        // Without a monthly interval there is nothing to forecast after the next due date.
        $this->assertSame(['Entretien préventif prévu'], $bars[$van->id]->pluck('title')->all());
    }

    public function test_the_maintenance_filter_keeps_only_the_resources_and_bars_of_maintenance(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $category = EquipmentCategory::factory()->for($station)->create();
        $booked = EquipmentItem::factory()->for($station)->create(['name' => 'A booked']);
        $inWorkshop = EquipmentItem::factory()->for($station)->inMaintenance()->create(['name' => 'B workshop']);
        $planned = EquipmentItem::factory()->for($station)->create(['name' => 'C planned', 'equipment_category_id' => $category->id]);
        $ordered = EquipmentItem::factory()->for($station)->create(['name' => 'D ordered']);
        $paused = EquipmentItem::factory()->for($station)->create(['name' => 'E paused']);
        $this->reservation($station, $manager, $booked, 'approved', '2026-10-22 08:00', '2026-10-23 18:00');
        $this->reservation($station, $manager, $planned, 'approved', '2026-10-22 08:00', '2026-10-23 18:00');
        MaintenancePlan::factory()->forCategory($category)->create(['next_due_on' => '2026-10-27']);
        MaintenancePlan::factory()->forItem($paused)->inactive()->create(['next_due_on' => '2026-10-27']);
        // Planned outside the period on screen: not listed.
        MaintenancePlan::factory()->forItem($booked)->create(['next_due_on' => '2027-06-01']);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $ordered->id, 'type' => 'preventive', 'scheduled_for' => '2026-10-28']);

        $this->actingAs($manager)
            ->get(route('planning.index', ['from' => '2026-10-19', 'days' => 14, 'maintenance' => 1]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.maintenance', true)
                // Rows with a category come first.
                ->where('rows.data', fn (mixed $rows): bool => collect($rows)->pluck('id')->all() === [$planned->id, $inWorkshop->id, $ordered->id])
                ->where('bars', fn (mixed $bars): bool => collect($bars)->pluck('kind')->unique()->all() === ['maintenance']
                    && collect($bars)->pluck('row_id')->all() === [$planned->id, $inWorkshop->id, $ordered->id])
                ->etc());

        // Productions hold no equipment: nothing to list.
        $this->actingAs($manager)
            ->get(route('planning.index', ['group' => 'production', 'maintenance' => 1]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 0)->has('bars', 0)->etc());
    }

    public function test_a_fitted_item_in_maintenance_does_not_keep_the_van_row_at_the_depot(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $vehicle = Vehicle::factory()->for($station)->withLoadout(1)->create(['plate' => 'VD 100 002']);
        $vehicle->load('kit.equipmentItems');
        $fitted = $vehicle->kit->equipmentItems->firstWhere('id', '!=', $vehicle->equipment_item_id);
        $fitted->update(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $fitted->id, 'expected_back_on' => '2026-10-24']);

        $bar = collect($this->timeline($station, $manager, ['group' => 'vehicle'])['bars'])->sole();

        $this->assertSame('maintenance', $bar['kind']);
        $this->assertSame("{$fitted->asset_tag} · En maintenance · retour prévu le 24.10.2026 — le véhicule part sans", $bar['title']);
    }

    public function test_production_rows_show_their_dates_and_reservations(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $equipment = EquipmentItem::factory()->for($station)->create();
        $current = Production::factory()->for($station)->create(['name' => 'Journal du soir', 'starts_on' => '2026-10-20', 'ends_on' => '2026-10-22']);
        $laterWithBooking = Production::factory()->for($station)->create(['name' => 'Débat', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-02']);
        Production::factory()->for($station)->cancelled()->create(['starts_on' => '2026-10-20', 'ends_on' => '2026-10-22']);
        Production::factory()->for($station)->archived()->create(['starts_on' => '2026-10-20', 'ends_on' => '2026-10-22']);
        Production::factory()->for($station)->create(['starts_on' => '2026-12-20', 'ends_on' => '2026-12-22']);
        $booking = $this->reservation($station, $manager, $equipment, 'approved', '2026-10-21 09:00', '2026-10-21 17:00', ['production_id' => $current->id]);
        $prep = $this->reservation($station, $manager, $equipment, 'requested', '2026-10-28 09:00', '2026-10-28 17:00', ['production_id' => $laterWithBooking->id]);

        $timeline = $this->timeline($station, $manager, ['group' => 'production']);
        $rows = $timeline['rows']->items();

        $this->assertSame([$current->id, $laterWithBooking->id], array_column($rows, 'id'));
        $this->assertSame(['offset_start' => 1.0, 'offset_end' => 4.0], $rows[0]['band']);
        $this->assertNull($rows[1]['band']);
        $this->assertSame('20.10.2026 – 22.10.2026', $rows[0]['sublabel']);
        $this->assertSame([$current->id, $laterWithBooking->id], array_column($timeline['bars'], 'row_id'));
        $this->assertSame([$booking->id, $prep->id], array_column($timeline['bars'], 'reservation_id'));
    }

    public function test_a_past_production_with_equipment_still_out_keeps_its_row_while_the_bar_is_drawn(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $camera = EquipmentItem::factory()->for($station)->create();
        $tripod = EquipmentItem::factory()->for($station)->create();
        $past = Production::factory()->for($station)->create(['name' => 'Tournage de septembre', 'starts_on' => '2026-09-01', 'ends_on' => '2026-09-03']);
        $pastAwaitingInspection = Production::factory()->for($station)->cancelled()->create(['name' => 'Annulé mais pas rendu', 'starts_on' => '2026-09-05', 'ends_on' => '2026-09-06']);
        $pastReturned = Production::factory()->for($station)->create(['starts_on' => '2026-09-01', 'ends_on' => '2026-09-03']);
        $overdue = $this->reservation($station, $manager, $camera, 'checked_out', '2026-09-01 09:00', '2026-09-03 17:00', ['production_id' => $past->id]);
        $overdue->items()->update(['status' => 'issued', 'issued_at' => Carbon::parse('2026-09-01 07:00:00', 'UTC')]);
        $reported = $this->reservation($station, $manager, $tripod, 'return_pending', '2026-09-05 09:00', '2026-09-06 17:00', ['production_id' => $pastAwaitingInspection->id]);
        $reported->items()->update(['status' => 'return_reported', 'issued_at' => Carbon::parse('2026-09-05 07:00:00', 'UTC')]);
        $returned = $this->reservation($station, $manager, $camera, 'completed', '2026-09-01 09:00', '2026-09-03 17:00', ['production_id' => $pastReturned->id]);
        $returned->items()->update(['status' => 'returned', 'issued_at' => Carbon::parse('2026-09-01 07:00:00', 'UTC'), 'returned_at' => Carbon::parse('2026-09-03 15:00:00', 'UTC')]);

        $timeline = $this->timeline($station, $manager, ['group' => 'production']);
        $bars = collect($timeline['bars'])->keyBy('row_id');

        $this->assertEqualsCanonicalizing([$past->id, $pastAwaitingInspection->id], array_column($timeline['rows']->items(), 'id'));
        $this->assertSame('overdue', $bars[$past->id]['kind']);
        $this->assertSame($overdue->id, $bars[$past->id]['reservation_id']);
        $this->assertSame('reservation', $bars[$pastAwaitingInspection->id]['kind']);

        // The bar runs from the pickup until now: a window before the pickup or after today has no row for it.
        $this->assertEqualsCanonicalizing([$past->id, $pastAwaitingInspection->id], array_column($this->timeline($station, $manager, ['group' => 'production', 'from' => '2026-09-14', 'days' => 7])['rows']->items(), 'id'));
        $this->assertSame([], $this->timeline($station, $manager, ['group' => 'production', 'from' => '2026-08-17', 'days' => 14])['rows']->items());
        $this->assertSame([], $this->timeline($station, $manager, ['group' => 'production', 'from' => '2026-11-02', 'days' => 14])['rows']->items());
    }

    public function test_a_return_waiting_for_inspection_keeps_blocking_until_now_without_being_late(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $vehicle = Vehicle::factory()->for($station)->withLoadout(1)->create();
        $vehicle->load('kit.equipmentItems');
        $production = Production::factory()->for($station)->create(['starts_on' => '2026-10-12', 'ends_on' => '2026-10-20']);
        $awaitingInspection = $this->reservation($station, $manager, $vehicle->equipmentItem, 'return_pending', '2026-10-12 09:00', '2026-10-15 17:00', ['production_id' => $production->id]);
        $awaitingInspection->items()->update(['status' => 'return_reported', 'issued_at' => Carbon::parse('2026-10-12 07:00:00', 'UTC')]);
        $partlyBack = $this->reservation($station, $manager, $vehicle->equipmentItem, 'checked_out', '2026-10-13 09:00', '2026-10-15 17:00');
        $partlyBack->items()->update(['status' => 'return_reported', 'issued_at' => Carbon::parse('2026-10-13 07:00:00', 'UTC')]);
        $partlyBack->items()->create(['equipment_item_id' => EquipmentItem::factory()->for($station)->create()->id, 'status' => 'issued', 'issued_at' => Carbon::parse('2026-10-13 07:00:00', 'UTC')]);

        foreach (['category', 'vehicle', 'production'] as $group) {
            $bars = collect($this->timeline($station, $manager, ['group' => $group])['bars'])->where('reservation_id', $awaitingInspection->id);

            $this->assertNotEmpty($bars, $group);
            $this->assertSame(['reservation'], $bars->pluck('kind')->unique()->values()->all(), $group);
            $this->assertSame(['return_pending'], $bars->pluck('status')->unique()->values()->all(), $group);
            $this->assertSame(['2026-10-21T08:00:00Z'], $bars->pluck('ends_at')->unique()->values()->all(), $group);
        }

        $equipmentBars = collect($this->timeline($station, $manager)['bars'])->where('reservation_id', $partlyBack->id)->keyBy('row_id');

        $this->assertSame('reservation', $equipmentBars[$vehicle->equipment_item_id]['kind']);
        $this->assertSame('2026-10-21T08:00:00Z', $equipmentBars[$vehicle->equipment_item_id]['ends_at']);
        $this->assertSame(['overdue'], $equipmentBars->except($vehicle->equipment_item_id)->pluck('kind')->values()->all());
    }

    public function test_maintenance_past_its_expected_return_stays_open_ended_and_is_not_late_on_its_due_day(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $late = EquipmentItem::factory()->for($station)->inMaintenance()->create(['asset_tag' => 'CAM-001']);
        $dueToday = EquipmentItem::factory()->for($station)->inMaintenance()->create(['asset_tag' => 'CAM-002']);
        EquipmentIssue::factory()->for($station)->create([
            'equipment_item_id' => $late->id,
            'opened_at' => Carbon::parse('2026-10-14 06:00:00', 'UTC'),
            'expected_back_on' => '2026-10-20',
        ]);
        EquipmentIssue::factory()->for($station)->create([
            'equipment_item_id' => $dueToday->id,
            'opened_at' => Carbon::parse('2026-10-14 06:00:00', 'UTC'),
            'expected_back_on' => '2026-10-21',
        ]);

        $current = collect($this->timeline($station, $member)['bars'])->keyBy('row_id');

        $this->assertSame('En maintenance · retour prévu le 20.10.2026 (en retard)', $current[$late->id]['title']);
        $this->assertTrue($current[$late->id]['open_ended']);
        $this->assertTrue($current[$late->id]['clipped_end']);
        $this->assertSame('2026-11-01T23:00:00Z', $current[$late->id]['ends_at']);
        $this->assertSame('En maintenance · retour prévu le 21.10.2026', $current[$dueToday->id]['title']);
        $this->assertFalse($current[$dueToday->id]['open_ended']);
        $this->assertSame('2026-10-21T08:00:00Z', $current[$dueToday->id]['ends_at']);

        $nextWeek = collect($this->timeline($station, $member, ['from' => '2026-10-26', 'days' => 7])['bars'])->keyBy('row_id');

        $this->assertSame([$late->id], $nextWeek->keys()->all());
        $this->assertSame([0.0, 7.0], [$nextWeek[$late->id]['offset_start'], $nextWeek[$late->id]['offset_end']]);
        $this->assertTrue($nextWeek[$late->id]['open_ended']);
    }

    public function test_the_van_location_filter_follows_where_the_chassis_is_parked(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $depot = Location::factory()->for($station)->create(['name' => 'Dépôt Genève']);
        $parked = Vehicle::factory()->for($station)->create(['plate' => 'GE 100 001']);
        $parked->equipmentItem->update(['current_location_id' => $depot->id]);
        $elsewhere = Vehicle::factory()->for($station)->create(['plate' => 'GE 100 002']);

        $rows = fn (int $location): array => array_column($this->timeline($station, $manager, ['group' => 'vehicle', 'location' => $location])['rows']->items(), 'id');

        $this->assertSame([$parked->id], $rows($depot->id));
        $this->assertSame([], $rows((int) $elsewhere->location_id));
    }

    public function test_production_crew_see_the_bookings_of_their_production_in_detail_as_the_policy_allows(): void
    {
        $station = $this->createStation();
        $crewMember = $this->createStationMember($station);
        $colleague = $this->createStationMember($station);
        $mine = Production::factory()->for($station)->create(['code' => 'TP', 'name' => 'Temps Présent', 'starts_on' => '2026-10-20', 'ends_on' => '2026-10-23']);
        $mine->crew()->attach($crewMember->id, ['role_label' => 'Cadreur']);
        $theirs = Production::factory()->for($station)->create(['starts_on' => '2026-10-20', 'ends_on' => '2026-10-23']);
        $equipment = EquipmentItem::factory()->for($station)->create();
        $shared = $this->reservation($station, $colleague, $equipment, 'approved', '2026-10-22 09:00', '2026-10-22 17:00', ['title' => 'Tournage TP', 'production_id' => $mine->id]);
        $other = $this->reservation($station, $colleague, $equipment, 'approved', '2026-10-23 09:00', '2026-10-23 17:00', ['title' => 'Autre tournage', 'production_id' => $theirs->id]);

        $this->assertTrue($crewMember->can('view', $shared));
        $this->assertFalse($crewMember->can('view', $other));

        foreach (['category', 'production'] as $group) {
            $bars = collect($this->timeline($station, $crewMember, ['group' => $group])['bars'])->keyBy('reservation_id');

            $this->assertSame('Tournage TP', $bars[$shared->id]['title'], $group);
            $this->assertTrue($bars[$shared->id]['can_view_details'], $group);
            $this->assertSame(['id' => $mine->id, 'code' => 'TP', 'name' => 'Temps Présent'], $bars[$shared->id]['production'], $group);
            $this->assertSame('Réservé', $bars[$other->id]['title'], $group);
            $this->assertFalse($bars[$other->id]['can_view_details'], $group);
        }
    }

    public function test_other_stations_never_reach_the_planning(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $otherStation = $this->createStation();
        $otherManager = $this->createStationMember($otherStation, 'manager');
        $foreignEquipment = EquipmentItem::factory()->for($otherStation)->create();
        $this->reservation($otherStation, $otherManager, $foreignEquipment, 'approved', '2026-10-22 09:00', '2026-10-22 17:00');
        Production::factory()->for($otherStation)->create(['starts_on' => '2026-10-20', 'ends_on' => '2026-10-22']);
        Vehicle::factory()->for($otherStation)->withLoadout()->create();
        Kit::factory()->for($otherStation)->create();

        foreach (['category', 'kit', 'vehicle', 'production'] as $group) {
            $this->actingAs($manager)
                ->get(route('planning.index', ['group' => $group]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('filters.group', $group)
                    ->has('rows.data', 0)
                    ->has('bars', 0));
        }
    }

    public function test_an_empty_day_opens_the_booking_form_with_the_resource_preselected(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $equipment = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'CAM-001', 'name' => 'Caméra A']);
        $kit = Kit::factory()->for($station)->create(['asset_tag' => 'KIT-001', 'name' => 'Kit son']);
        $kit->equipmentItems()->attach(EquipmentItem::factory()->for($station)->count(2)->create()->modelKeys());
        $vehicle = Vehicle::factory()->for($station)->withLoadout()->create();
        $retired = EquipmentItem::factory()->for($station)->retired()->create();
        $foreign = EquipmentItem::factory()->create();

        $this->actingAs($member)
            ->get(route('reservations.create', ['starts_at' => '2026-10-22T09:00', 'ends_at' => '2026-10-22T17:00', 'equipment' => $equipment->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->where('defaults.starts_at', '2026-10-22T09:00')
                ->where('defaults.equipment_items.0.id', $equipment->id)
                ->where('defaults.equipment_items.0.asset_tag', 'CAM-001')
                ->where('defaults.kits', []));

        $this->actingAs($member)
            ->get(route('reservations.create', ['kit' => $kit->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaults.equipment_items', [])
                ->where('defaults.kits.0.id', $kit->id)
                ->where('defaults.kits.0.equipment_count', 2));

        foreach ([['equipment' => $retired->id], ['equipment' => $foreign->id], ['kit' => $vehicle->kit_id], ['equipment' => 'pas-un-ulid']] as $query) {
            $this->actingAs($member)
                ->get(route('reservations.create', $query))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('defaults.equipment_items', [])
                    ->where('defaults.kits', []));
        }

        $this->actingAs($member)
            ->get(route('reservations.create', ['vehicle' => $vehicle->id]))
            ->assertInertia(fn (Assert $page) => $page->where('defaults.vehicle_id', $vehicle->id));
    }

    public function test_the_number_of_queries_does_not_grow_with_rows_and_bars(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);

        $production = Production::factory()->for($station)->create(['starts_on' => '2026-10-20', 'ends_on' => '2026-10-22']);
        $vehicle = Vehicle::factory()->for($station)->withLoadout(1)->create();
        $kit = Kit::factory()->for($station)->create();
        $kit->equipmentItems()->attach(EquipmentItem::factory()->for($station)->create()->id);

        $this->seedBusyEquipment($station, $member, $production, $vehicle, 2);
        $this->timeline($station, $manager);
        $few = $this->countQueries(fn () => $this->timeline($station, $manager));

        $this->seedBusyEquipment($station, $member, $production, $vehicle, 20);
        $many = $this->countQueries(function () use ($station, $manager): void {
            $timeline = $this->timeline($station, $manager);
            $this->assertCount(25, $timeline['rows']->items());
            $this->assertCount(66, $timeline['bars']);
        });

        $this->assertSame($few, $many);

        foreach (['kit', 'vehicle', 'production'] as $group) {
            $this->timeline($station, $manager, ['group' => $group]);
            $smallCount = $this->countQueries(fn () => $this->timeline($station, $manager, ['group' => $group]));
            Vehicle::factory()->for($station)->withLoadout()->count(3)->create();
            Production::factory()->for($station)->count(3)->create(['starts_on' => '2026-10-20', 'ends_on' => '2026-10-22']);
            $kit = Kit::factory()->for($station)->create();
            $kit->equipmentItems()->attach(EquipmentItem::factory()->for($station)->count(3)->create()->modelKeys());

            $this->assertSame($smallCount, $this->countQueries(fn () => $this->timeline($station, $manager, ['group' => $group])), $group);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function timeline(Station $station, User $viewer, array $filters = []): array
    {
        return app(BuildPlanningTimeline::class)->handle($station, $viewer, [
            'from' => '2026-10-19',
            'days' => 14,
            'group' => 'category',
            'category' => null,
            'location' => null,
            'search' => null,
            'page' => 1,
            ...$filters,
        ]);
    }

    /**
     * Create a booking of one item; times are station (Zurich) wall-clock times.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(Station $station, User $user, EquipmentItem $equipment, string $status, string $startsAt, string $endsAt, array $attributes = []): Reservation
    {
        $reservation = Reservation::factory()->for($station)->create([
            'requested_by_id' => $user->id,
            'responsible_user_id' => $user->id,
            'status' => $status,
            'starts_at' => Carbon::parse($startsAt, $station->timezone)->utc(),
            'ends_at' => Carbon::parse($endsAt, $station->timezone)->utc(),
            ...$attributes,
        ]);
        $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        return $reservation;
    }

    /**
     * Equipment with three bookings each (one of them overdue) and a maintenance issue every other item.
     */
    private function seedBusyEquipment(Station $station, User $member, Production $production, Vehicle $vehicle, int $count): void
    {

        for ($index = 0; $index < $count; $index++) {
            $equipment = EquipmentItem::factory()->for($station)->create([
                'equipment_category_id' => EquipmentCategory::factory()->for($station)->create()->id,
            ]);
            $this->reservation($station, $member, $equipment, 'approved', '2026-10-22 09:00', '2026-10-22 17:00', ['production_id' => $production->id, 'vehicle_id' => $vehicle->id]);
            $this->reservation($station, $member, $equipment, 'requested', '2026-10-26 09:00', '2026-10-27 17:00');
            $overdue = $this->reservation($station, $member, $equipment, 'checked_out', '2026-10-12 09:00', '2026-10-15 17:00');
            $overdue->items()->update(['status' => 'issued', 'issued_at' => now()->subWeek()]);

            if ($index % 2 === 0) {
                EquipmentIssue::factory()->for($station)->create(['equipment_item_id' => $equipment->id, 'type' => 'preventive', 'scheduled_for' => '2026-11-30']);
            }
        }
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    }
}
