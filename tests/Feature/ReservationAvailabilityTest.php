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
            ->assertJsonPath('unavailable_equipment.0.reason', 'Indisponible pour cette période.')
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

    private function stationLocal(CarbonInterface $moment): string
    {
        return $moment->setTimezone($this->station->timezone)->format('Y-m-d H:i');
    }
}
