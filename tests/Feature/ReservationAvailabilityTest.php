<?php

namespace Tests\Feature;

use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationAvailabilityTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $user;

    private Location $location;

    private EquipmentCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->user = $this->createStationMember($this->station);
        $this->location = Location::factory()->for($this->station)->create();
        $this->category = EquipmentCategory::factory()->for($this->station)->create();
    }

    public function test_availability_search_returns_only_free_assets_and_suggests_same_category_alternatives(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(4);
        $blocked = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-BLOCKED',
            'equipment_category_id' => $this->category->id,
            'current_location_id' => $this->location->id,
        ]);
        $alternative = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-FREE',
            'equipment_category_id' => $this->category->id,
            'current_location_id' => $this->location->id,
        ]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
        $reservation->items()->create(['equipment_item_id' => $blocked->id]);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal($startsAt),
                'ends_at' => $this->stationLocal($endsAt),
                'equipment_category_id' => $this->category->id,
                'location_id' => $this->location->id,
                'equipment_item_ids' => [$blocked->id],
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'equipment')
            ->assertJsonPath('equipment.0.id', $alternative->id)
            ->assertJsonPath('equipment.0.asset_tag', 'CAM-FREE')
            ->assertJsonPath('equipment.0.category', $this->category->name)
            ->assertJsonPath('equipment.0.location', $this->location->name)
            ->assertJsonPath('unavailable_equipment.0.id', $blocked->id)
            ->assertJsonPath('unavailable_equipment.0.reason', "Déjà réservé du {$this->stationDisplay($startsAt)} au {$this->stationDisplay($endsAt)}.")
            ->assertJsonPath('unavailable_equipment.0.alternatives.0.id', $alternative->id)
            ->assertJsonPath('unavailable_equipment_item_ids.0', $blocked->id);
    }

    public function test_availability_uses_half_open_periods_and_only_exposes_complete_available_kits(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(2);
        $touching = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'TOUCHING']);
        $blocked = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'KIT-BLOCKED']);
        $touchingReservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $endsAt,
            'ends_at' => $endsAt->addHour(),
        ]);
        $touchingReservation->items()->create(['equipment_item_id' => $touching->id]);
        $overlap = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'requested',
            'starts_at' => $startsAt->addHour(),
            'ends_at' => $endsAt->addHour(),
        ]);
        $overlap->items()->create(['equipment_item_id' => $blocked->id]);
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach([$touching->id, $blocked->id]);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal($startsAt),
                'ends_at' => $this->stationLocal($endsAt),
                'kit_ids' => [$kit->id],
            ]))
            ->assertOk()
            ->assertJsonFragment(['id' => $touching->id])
            ->assertJsonCount(0, 'kits')
            ->assertJsonPath('unavailable_kits.0.id', $kit->id)
            ->assertJsonPath('unavailable_kits.0.reason', 'Un ou plusieurs éléments du kit sont indisponibles pour cette période.')
            ->assertJsonPath('unavailable_kit_ids.0', $kit->id);
    }

    public function test_a_selected_kit_archived_since_the_original_booking_is_reported_as_unavailable(): void
    {
        $kit = Kit::factory()->for($this->station)->archived()->create();
        $kit->equipmentItems()->attach(EquipmentItem::factory()->for($this->station)->create());
        $startsAt = now()->addWeek();

        $this->actingAs($this->user)->getJson(route('reservations.availability', [
            'starts_at' => $this->stationLocal($startsAt),
            'ends_at' => $this->stationLocal($startsAt->addHours(2)),
            'kit_ids' => [$kit->id],
        ]))->assertOk()
            ->assertJsonCount(0, 'kits')
            ->assertJsonPath('unavailable_kits.0.id', $kit->id)
            ->assertJsonPath('unavailable_kits.0.reason', 'Ce kit est archivé.')
            ->assertJsonPath('unavailable_kit_ids', [$kit->id]);
    }

    public function test_availability_validation_is_station_scoped(): void
    {
        $foreignEquipment = EquipmentItem::factory()->create();

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => now()->addDay()->format('Y-m-d H:i'),
                'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
                'equipment_item_ids' => [$foreignEquipment->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('equipment_item_ids.0');
    }

    public function test_members_cannot_exclude_reservations_they_are_not_allowed_to_edit(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $manager->id,
            'responsible_user_id' => $manager->id,
            'status' => 'approved',
        ]);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => now()->addDay()->format('Y-m-d H:i'),
                'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
                'reservation_id' => $reservation->id,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'reservation_id' => 'Cette réservation ne peut pas être exclue de la vérification de disponibilité.',
            ]);
    }

    public function test_an_editable_reservation_is_excluded_from_its_own_availability_check(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(2);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'requested',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
        $reservation->items()->create(['equipment_item_id' => $equipment->id]);
        $query = [
            'starts_at' => $this->stationLocal($startsAt),
            'ends_at' => $this->stationLocal($endsAt),
            'equipment_item_ids' => [$equipment->id],
        ];

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', $query))
            ->assertOk()
            ->assertJsonCount(0, 'equipment')
            ->assertJsonPath('unavailable_equipment_item_ids.0', $equipment->id);

        $this->getJson(route('reservations.availability', [...$query, 'reservation_id' => $reservation->id]))
            ->assertOk()
            ->assertJsonPath('equipment.0.id', $equipment->id)
            ->assertJsonCount(0, 'unavailable_equipment');
    }

    public function test_operationally_unavailable_selections_are_reported_and_searches_are_filtered(): void
    {
        $maintenance = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'MIC-REPAIR',
            'lifecycle_status' => 'maintenance',
        ]);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LIGHT-01', 'name' => 'Projecteur LED']);
        $match = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-42', 'name' => 'Caméra 100%']);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => now()->addDay()->format('Y-m-d H:i'),
                'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
                'search' => '100%',
                'equipment_item_ids' => [$maintenance->id],
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'equipment')
            ->assertJsonPath('equipment.0.id', $match->id)
            ->assertJsonPath('unavailable_equipment.0.id', $maintenance->id)
            ->assertJsonPath('unavailable_equipment.0.reason', 'En maintenance.');
    }

    public function test_overdue_equipment_is_not_offered_for_a_period_starting_now(): void
    {
        $overdueCamera = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'CAM-LATE']);
        $free = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-HOME']);
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach([$overdueCamera->id, $free->id]);
        $overdue = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
        ]);
        $overdue->items()->create(['equipment_item_id' => $overdueCamera->id, 'status' => 'issued']);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal(now()),
                'ends_at' => $this->stationLocal(now()->addHours(3)),
                'equipment_item_ids' => [$overdueCamera->id],
                'kit_ids' => [$kit->id],
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'equipment')
            ->assertJsonPath('equipment.0.id', $free->id)
            ->assertJsonCount(0, 'kits')
            ->assertJsonPath('unavailable_equipment.0.id', $overdueCamera->id)
            ->assertJsonPath('unavailable_equipment.0.reason', 'Actuellement sorti et pas encore retourné.')
            ->assertJsonPath('unavailable_kit_ids.0', $kit->id);

        // Once the borrower reported the return, the camera is back but not released by a manager yet.
        $overdue->items()->update(['status' => 'return_reported']);
        $overdue->update(['status' => 'return_pending']);
        $overdueCamera->update(['custody_status' => 'pending_inspection']);
        $this->getJson(route('reservations.availability', [
            'starts_at' => $this->stationLocal(now()),
            'ends_at' => $this->stationLocal(now()->addHours(3)),
            'equipment_item_ids' => [$overdueCamera->id],
        ]))
            ->assertOk()
            ->assertJsonPath('unavailable_equipment.0.id', $overdueCamera->id)
            ->assertJsonPath('unavailable_equipment.0.reason', 'Inspection du retour en attente.');

        // The overdue loan blocks "as if it ended now": a later period is offered again.
        $this->getJson(route('reservations.availability', [
            'starts_at' => $this->stationLocal(now()->addDay()),
            'ends_at' => $this->stationLocal(now()->addDay()->addHours(3)),
            'equipment_item_ids' => [$overdueCamera->id],
            'kit_ids' => [$kit->id],
        ]))
            ->assertOk()
            ->assertJsonCount(2, 'equipment')
            ->assertJsonCount(1, 'kits')
            ->assertJsonCount(0, 'unavailable_equipment');
    }

    public function test_the_search_applies_the_same_operational_rule_as_saving_and_approving(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $backOn = now($this->station->timezone)->addDays(4)->startOfDay();
        $onTheBench = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'A-BENCH', 'name' => 'A']);
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $onTheBench->id,
            'opened_by_id' => $manager->id,
            'expected_back_on' => $backOn->toDateString(),
        ]);
        $awaitingInspection = EquipmentItem::factory()->for($this->station)->pendingInspection()->create(['asset_tag' => 'B-INSPECT', 'name' => 'B']);
        $retired = EquipmentItem::factory()->for($this->station)->retired()->create(['asset_tag' => 'C-RETIRED', 'name' => 'C']);
        $missing = EquipmentItem::factory()->for($this->station)->missing()->create(['asset_tag' => 'D-MISSING', 'name' => 'D']);
        $selection = [$onTheBench->id, $awaitingInspection->id, $retired->id, $missing->id];

        $response = $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $backOn->subDay()->setTime(9, 0)->format('Y-m-d H:i'),
                'ends_at' => $backOn->subDay()->setTime(17, 0)->format('Y-m-d H:i'),
                'equipment_item_ids' => $selection,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'equipment')
            ->assertJsonPath('equipment.0.id', $awaitingInspection->id)
            ->assertJsonCount(3, 'unavailable_equipment');

        $this->assertEquals([
            $onTheBench->id => "En maintenance jusqu’au {$backOn->format('d.m.Y')}.",
            $retired->id => 'Retiré du service.',
            $missing->id => 'Signalé comme manquant.',
        ], collect($response->json('unavailable_equipment'))->pluck('reason', 'id')->all());

        // From the expected return date the item on the bench can be booked again.
        $this->getJson(route('reservations.availability', [
            'starts_at' => $backOn->setTime(9, 0)->format('Y-m-d H:i'),
            'ends_at' => $backOn->setTime(17, 0)->format('Y-m-d H:i'),
            'equipment_item_ids' => $selection,
        ]))
            ->assertOk()
            ->assertJsonCount(2, 'equipment')
            ->assertJsonPath('equipment.0.id', $onTheBench->id)
            ->assertJsonPath('equipment.1.id', $awaitingInspection->id)
            ->assertJsonCount(2, 'unavailable_equipment');
    }

    public function test_free_equipment_is_grouped_by_type_with_the_units_a_quantity_can_be_taken_from(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(4);
        $type = ['equipment_category_id' => $this->category->id, 'manufacturer' => 'Sony', 'model' => 'FX6'];
        $booked = EquipmentItem::factory()->for($this->station)->create([...$type, 'asset_tag' => 'CAM-001', 'name' => 'Caméra cinéma 01']);
        $second = EquipmentItem::factory()->for($this->station)->create([...$type, 'asset_tag' => 'CAM-010', 'name' => 'Caméra cinéma 10']);
        $first = EquipmentItem::factory()->for($this->station)->create([...$type, 'asset_tag' => 'CAM-002', 'name' => 'Caméra cinéma 02', 'model' => 'fx6']);
        $otherModel = EquipmentItem::factory()->for($this->station)->create([
            'equipment_category_id' => $this->category->id,
            'manufacturer' => 'Canon',
            'model' => 'C300',
            'name' => 'Caméra cinéma 03',
        ]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
        $reservation->items()->create(['equipment_item_id' => $booked->id]);

        $groups = $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal($startsAt),
                'ends_at' => $this->stationLocal($endsAt),
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'equipment_groups')
            ->json('equipment_groups');

        $sony = collect($groups)->firstWhere('manufacturer', 'Sony');
        $this->assertSame('Caméra cinéma', $sony['name']);
        $this->assertSame($this->category->name, $sony['category']);
        $this->assertSame(2, $sony['available_count']);
        $this->assertSame([$first->id, $second->id], array_column($sony['items'], 'id'));
        $this->assertSame([$otherModel->id], array_column(collect($groups)->firstWhere('manufacturer', 'Canon')['items'], 'id'));
    }

    public function test_booked_units_stay_listed_in_their_type_with_the_reason_but_are_never_offered(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(4);
        $type = ['equipment_category_id' => $this->category->id, 'manufacturer' => 'Sony', 'model' => 'FX6'];
        $booked = EquipmentItem::factory()->for($this->station)->create([...$type, 'asset_tag' => 'CAM-001', 'name' => 'Caméra cinéma 01']);
        $free = EquipmentItem::factory()->for($this->station)->create([...$type, 'asset_tag' => 'CAM-002', 'name' => 'Caméra cinéma 02']);
        $onlyUnit = EquipmentItem::factory()->for($this->station)->create([
            'equipment_category_id' => $this->category->id,
            'manufacturer' => 'DJI',
            'model' => 'Ronin',
            'asset_tag' => 'GIM-001',
            'name' => 'Stabilisateur',
        ]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $startsAt->subHour(),
            'ends_at' => $endsAt->addHour(),
        ]);
        $reservation->items()->createMany([['equipment_item_id' => $booked->id], ['equipment_item_id' => $onlyUnit->id]]);
        $reason = "Déjà réservé du {$this->stationDisplay($startsAt->subHour())} au {$this->stationDisplay($endsAt->addHour())}.";

        $response = $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal($startsAt),
                'ends_at' => $this->stationLocal($endsAt),
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'equipment')
            ->assertJsonPath('equipment.0.id', $free->id)
            ->assertJsonCount(0, 'unavailable_equipment')
            ->assertJsonCount(2, 'equipment_groups');
        $groups = collect($response->json('equipment_groups'));

        $sony = $groups->firstWhere('manufacturer', 'Sony');
        $this->assertSame(1, $sony['available_count']);
        $this->assertSame([$free->id], array_column($sony['items'], 'id'));
        $this->assertSame([$booked->id => $reason], array_column($sony['unavailable_items'], 'reason', 'id'));

        // A type without any free unit is still listed, so the form can tell why it cannot be booked.
        $gimbal = $groups->firstWhere('manufacturer', 'DJI');
        $this->assertSame('Stabilisateur', $gimbal['name']);
        $this->assertSame(0, $gimbal['available_count']);
        $this->assertSame([], $gimbal['items']);
        $this->assertSame([$onlyUnit->id => $reason], array_column($gimbal['unavailable_items'], 'reason', 'id'));
    }

    public function test_a_booked_unit_tells_which_reservations_hold_it_to_those_who_may_open_them(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(8);
        $booked = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $this->category->id, 'asset_tag' => 'CAM-001']);
        $colleague = $this->createStationMember($this->station, userAttributes: ['name' => 'Camille Colleague', 'email' => 'camille@example.test']);
        $morning = Reservation::factory()->for($this->station)->create([
            'title' => 'Tournage du matin',
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(2),
        ]);
        $afternoon = Reservation::factory()->for($this->station)->create([
            'title' => 'Tournage confidentiel',
            'requested_by_id' => $colleague->id,
            'responsible_user_id' => $colleague->id,
            'status' => 'requested',
            'starts_at' => $startsAt->addHours(4),
            'ends_at' => $startsAt->addHours(6),
        ]);
        $morning->items()->create(['equipment_item_id' => $booked->id]);
        $afternoon->items()->create(['equipment_item_id' => $booked->id]);
        $query = [
            'starts_at' => $this->stationLocal($startsAt),
            'ends_at' => $this->stationLocal($endsAt),
            'equipment_item_ids' => [$booked->id],
        ];

        $response = $this->actingAs($this->user)->getJson(route('reservations.availability', $query))->assertOk();

        // The member's own reservation is detailed; the colleague's one is told like in the read-only calendar.
        $reservations = $response->json('equipment_groups.0.unavailable_items.0.reservations');
        $this->assertSame($reservations, $response->json('unavailable_equipment.0.reservations'));
        $this->assertSame([$morning->id, $afternoon->id], array_column($reservations, 'id'));
        $this->assertSame([
            'id' => $morning->id,
            'title' => 'Tournage du matin',
            'status' => 'approved',
            'starts_at' => $morning->starts_at->toJSON(),
            'ends_at' => $morning->ends_at->toJSON(),
            'responsible_user' => ['id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email],
            'can_view_details' => true,
        ], $reservations[0]);
        $this->assertSame([
            'id' => $afternoon->id,
            'title' => 'Réservé',
            'status' => 'requested',
            'starts_at' => $afternoon->starts_at->toJSON(),
            'ends_at' => $afternoon->ends_at->toJSON(),
            'responsible_user' => ['id' => $colleague->id, 'name' => 'Camille Colleague', 'email' => null],
            'can_view_details' => false,
        ], $reservations[1]);

        // A manager may open every reservation of the station.
        $managed = $this->actingAs($this->createStationMember($this->station, 'manager'))
            ->getJson(route('reservations.availability', $query))
            ->assertOk()
            ->json('unavailable_equipment.0.reservations');

        $this->assertSame(['Tournage du matin', 'Tournage confidentiel'], array_column($managed, 'title'));
        $this->assertSame([true, true], array_column($managed, 'can_view_details'));
        $this->assertSame('camille@example.test', $managed[1]['responsible_user']['email']);
    }

    public function test_a_unit_unavailable_for_another_reason_than_a_booking_lists_no_reservation(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $inMaintenance = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'A-BENCH']);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(2),
        ]);
        $reservation->items()->create(['equipment_item_id' => $inMaintenance->id]);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal($startsAt),
                'ends_at' => $this->stationLocal($startsAt->addHours(2)),
                'equipment_item_ids' => [$inMaintenance->id],
            ]))
            ->assertOk()
            ->assertJsonPath('equipment_groups.0.unavailable_items.0.reason', 'En maintenance.')
            ->assertJsonPath('equipment_groups.0.unavailable_items.0.reservations', [])
            ->assertJsonPath('unavailable_equipment.0.reservations', []);
    }

    public function test_units_in_maintenance_stay_listed_with_the_reason_until_their_expected_return(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $backOn = now($this->station->timezone)->addDays(4)->startOfDay();
        $onTheBench = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'A-BENCH', 'name' => 'Micro A']);
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $onTheBench->id,
            'opened_by_id' => $manager->id,
            'expected_back_on' => $backOn->toDateString(),
        ]);
        $withoutDate = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'B-BENCH', 'name' => 'Micro B']);
        EquipmentItem::factory()->for($this->station)->retired()->create(['name' => 'Retiré']);
        EquipmentItem::factory()->for($this->station)->missing()->create(['name' => 'Manquant']);

        $groups = $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $backOn->subDay()->setTime(9, 0)->format('Y-m-d H:i'),
                'ends_at' => $backOn->subDay()->setTime(17, 0)->format('Y-m-d H:i'),
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'equipment')
            ->assertJsonCount(2, 'equipment_groups')
            ->json('equipment_groups');

        $this->assertEquals([
            $onTheBench->id => "En maintenance jusqu’au {$backOn->format('d.m.Y')}.",
            $withoutDate->id => 'En maintenance.',
        ], collect($groups)->flatMap(fn (array $group): array => $group['unavailable_items'])->pluck('reason', 'id')->all());
        $this->assertSame([0, 0], array_column($groups, 'available_count'));

        // From the expected return date the unit is offered again.
        $groups = $this->getJson(route('reservations.availability', [
            'starts_at' => $backOn->setTime(9, 0)->format('Y-m-d H:i'),
            'ends_at' => $backOn->setTime(17, 0)->format('Y-m-d H:i'),
        ]))
            ->assertOk()
            ->assertJsonPath('equipment.0.id', $onTheBench->id)
            ->json('equipment_groups');

        $this->assertSame([$withoutDate->id], collect($groups)->flatMap(fn (array $group): array => $group['unavailable_items'])->pluck('id')->all());
    }

    public function test_equipment_out_on_an_overdue_loan_is_listed_as_not_returned_yet(): void
    {
        $overdueCamera = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'CAM-LATE']);
        $overdue = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
        ]);
        $overdue->items()->create(['equipment_item_id' => $overdueCamera->id, 'status' => 'issued']);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal(now()),
                'ends_at' => $this->stationLocal(now()->addHours(3)),
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'equipment')
            ->assertJsonPath('equipment_groups.0.available_count', 0)
            ->assertJsonPath('equipment_groups.0.unavailable_items.0.id', $overdueCamera->id)
            ->assertJsonPath('equipment_groups.0.unavailable_items.0.reason', 'Actuellement sorti et pas encore retourné.');
    }

    public function test_equipment_without_a_manufacturer_or_model_is_only_grouped_with_units_of_the_same_name(): void
    {
        $untyped = ['equipment_category_id' => $this->category->id, 'manufacturer' => null, 'model' => null];
        EquipmentItem::factory()->for($this->station)->count(2)->create([...$untyped, 'name' => 'Trépied']);
        EquipmentItem::factory()->for($this->station)->create([...$untyped, 'name' => 'Pied de micro']);

        $groups = $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal(now()->addDay()),
                'ends_at' => $this->stationLocal(now()->addDays(2)),
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'equipment_groups')
            ->json('equipment_groups');

        $this->assertSame(['Pied de micro' => 1, 'Trépied' => 2], array_column($groups, 'available_count', 'name'));
    }

    public function test_equipment_fitted_in_a_van_is_left_out_of_the_groups(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(1)->create();
        $fitted = $vehicle->kit->equipmentItems->firstWhere('id', '!=', $vehicle->equipment_item_id);
        $free = EquipmentItem::factory()->for($this->station)->create([
            'equipment_category_id' => $fitted->equipment_category_id,
            'manufacturer' => $fitted->manufacturer,
            'model' => $fitted->model,
        ]);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal(now()->addDay()),
                'ends_at' => $this->stationLocal(now()->addDays(2)),
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'equipment_groups')
            ->assertJsonPath('equipment_groups.0.available_count', 1)
            ->assertJsonPath('equipment_groups.0.items.0.id', $free->id);
    }

    public function test_groups_count_every_free_unit_beyond_the_capped_flat_list(): void
    {
        EquipmentItem::factory()->for($this->station)->count(120)->create([
            'equipment_category_id' => $this->category->id,
            'manufacturer' => 'Bebob',
            'model' => 'V150',
        ]);

        $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal(now()->addDay()),
                'ends_at' => $this->stationLocal(now()->addDays(2)),
            ]))
            ->assertOk()
            ->assertJsonCount(100, 'equipment')
            ->assertJsonCount(1, 'equipment_groups')
            ->assertJsonPath('equipment_groups.0.available_count', 120);
    }

    public function test_alternatives_prefer_the_same_type_and_never_offer_a_unit_that_is_already_selected(): void
    {
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(4);
        $type = ['equipment_category_id' => $this->category->id, 'manufacturer' => 'Sony', 'model' => 'FX6'];
        $otherType = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $this->category->id, 'name' => 'AAA', 'manufacturer' => 'Canon', 'model' => 'C300']);
        $booked = EquipmentItem::factory()->for($this->station)->create([...$type, 'name' => 'FX6 1']);
        $alsoSelected = EquipmentItem::factory()->for($this->station)->create([...$type, 'name' => 'FX6 2']);
        $sameType = EquipmentItem::factory()->for($this->station)->create([...$type, 'name' => 'FX6 3']);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->user->id,
            'responsible_user_id' => $this->user->id,
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
        $reservation->items()->create(['equipment_item_id' => $booked->id]);

        $alternatives = $this->actingAs($this->user)
            ->getJson(route('reservations.availability', [
                'starts_at' => $this->stationLocal($startsAt),
                'ends_at' => $this->stationLocal($endsAt),
                'equipment_item_ids' => [$booked->id, $alsoSelected->id],
            ]))
            ->assertOk()
            ->json('unavailable_equipment.0.alternatives');

        $this->assertSame([$sameType->id, $otherType->id], array_column($alternatives, 'id'));
    }

    private function stationLocal(CarbonInterface $moment): string
    {
        return $moment->setTimezone($this->station->timezone)->format('Y-m-d H:i');
    }

    private function stationDisplay(CarbonInterface $moment): string
    {
        return $moment->setTimezone($this->station->timezone)->format('d.m.Y H:i');
    }
}
