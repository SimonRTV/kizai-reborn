<?php

namespace Tests\Feature\Material;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Enums\LocationType;
use App\Enums\ProductionStatus;
use App\Enums\ReservationStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class FoundationSchemaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_foundation_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('productions', [
            'id', 'station_id', 'created_by_id', 'lead_user_id', 'code', 'name', 'client', 'status', 'starts_on', 'ends_on',
            'location_name', 'location_address', 'notes', 'archived_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('production_user', ['id', 'production_id', 'user_id', 'role_label', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('vehicles', [
            'id', 'station_id', 'equipment_item_id', 'kit_id', 'location_id', 'plate', 'vin', 'seats', 'payload_kg',
            'license_category', 'fuel_type', 'odometer_km', 'notes', 'archived_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('maintenance_plans', [
            'id', 'station_id', 'equipment_item_id', 'equipment_category_id', 'name', 'interval_months', 'interval_km', 'lead_days',
            'next_due_on', 'next_due_km', 'last_done_on', 'is_active', 'notes', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumn('kits', 'is_indivisible'));
        $this->assertTrue(Schema::hasColumns('reservations', ['production_id', 'vehicle_id']));
        $this->assertTrue(Schema::hasColumns('equipment_issues', ['expected_back_on', 'scheduled_for', 'vendor', 'cost_cents', 'maintenance_plan_id']));
        $this->assertTrue(Schema::hasColumns('equipment_items', ['purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference']));
        $this->assertTrue(Schema::hasColumn('stations', 'currency'));
        $this->assertTrue(Schema::hasColumn('condition_reports', 'odometer_km'));
    }

    public function test_foreign_keys_added_to_existing_tables_are_enforced_and_keep_the_previous_ones(): void
    {
        $reservationKeys = collect(Schema::getForeignKeys('reservations'))->keyBy(fn (array $key): string => $key['columns'][0]);

        $this->assertSame('productions', $reservationKeys['production_id']['foreign_table']);
        $this->assertSame('set null', $reservationKeys['production_id']['on_delete']);
        $this->assertSame('vehicles', $reservationKeys['vehicle_id']['foreign_table']);
        $this->assertSame('set null', $reservationKeys['vehicle_id']['on_delete']);
        $this->assertSame('cascade', $reservationKeys['station_id']['on_delete']);
        $this->assertEqualsCanonicalizing(
            ['production_id', 'vehicle_id', 'station_id', 'requested_by_id', 'responsible_user_id', 'approved_by_id'],
            $reservationKeys->keys()->all(),
        );

        $issueKeys = collect(Schema::getForeignKeys('equipment_issues'))->keyBy(fn (array $key): string => $key['columns'][0]);

        $this->assertSame('maintenance_plans', $issueKeys['maintenance_plan_id']['foreign_table']);
        $this->assertSame('set null', $issueKeys['maintenance_plan_id']['on_delete']);
        $this->assertSame('restrict', $issueKeys['equipment_item_id']['on_delete']);

        $reservationIndexes = array_column(Schema::getIndexes('reservations'), 'name');

        foreach (['reservation_calendar', 'reservations_status_index', 'reservations_production_id_index', 'reservations_vehicle_id_index'] as $index) {
            $this->assertContains($index, $reservationIndexes);
        }

        $this->assertContains('issue_queue', array_column(Schema::getIndexes('equipment_issues'), 'name'));
    }

    public function test_production_casts_defaults_and_relations(): void
    {
        $station = Station::factory()->create();
        $creator = User::factory()->create();
        $lead = User::factory()->create();
        $production = Production::factory()->for($station)->create([
            'created_by_id' => $creator->id,
            'lead_user_id' => $lead->id,
            'starts_on' => '2027-03-01',
            'ends_on' => '2027-03-04',
        ]);
        $crewMember = User::factory()->create();
        $production->crew()->attach($crewMember, ['role_label' => 'Ingénieur du son']);
        $reservation = Reservation::factory()->for($station)->create(['production_id' => $production->id]);

        $production = $production->fresh() ?? $production;

        $this->assertSame(ProductionStatus::Planned, (new Production)->status);
        $this->assertSame(ProductionStatus::Planned, $production->status);
        $this->assertSame('2027-03-01', $production->starts_on->toDateString());
        $this->assertSame('2027-03-01', $production->toArray()['starts_on']);
        $this->assertSame('2027-03-04', $production->toArray()['ends_on']);
        $this->assertNull($production->archived_at);
        $this->assertTrue($production->station->is($station));
        $this->assertTrue($production->createdBy?->is($creator));
        $this->assertTrue($production->leadUser?->is($lead));
        $this->assertSame([$crewMember->id], $production->crew->modelKeys());
        $this->assertSame('Ingénieur du son', $production->crew->sole()->getRelationValue('pivot')->getAttribute('role_label'));
        $this->assertNotNull($production->crew->sole()->getRelationValue('pivot')->getAttribute('created_at'));
        $this->assertSame([$reservation->id], $production->reservations->modelKeys());
        $this->assertTrue($reservation->production?->is($production));
        $this->assertSame([$production->id], $crewMember->productions->modelKeys());
        $this->assertSame('Ingénieur du son', $crewMember->productions->sole()->getRelationValue('pivot')->getAttribute('role_label'));
        $this->assertSame([$production->id], $station->productions->modelKeys());
    }

    public function test_production_factory_states(): void
    {
        $lead = User::factory()->create();

        $this->assertSame(ProductionStatus::Confirmed, Production::factory()->confirmed()->create()->status);
        $this->assertSame(ProductionStatus::Cancelled, Production::factory()->cancelled()->create()->status);
        $this->assertNotNull(Production::factory()->archived()->create()->archived_at);
        $this->assertSame($lead->id, Production::factory()->ledBy($lead)->create()->lead_user_id);
        $this->assertNotNull(Production::factory()->ledBy()->create()->leadUser);

        $wrapped = Production::factory()->wrapped()->create();

        $this->assertSame(ProductionStatus::Wrapped, $wrapped->status);
        $this->assertTrue($wrapped->ends_on->isPast());
        $this->assertTrue($wrapped->starts_on->lessThanOrEqualTo($wrapped->ends_on));
    }

    public function test_production_codes_are_unique_per_station_and_optional(): void
    {
        $station = Station::factory()->create();
        Production::factory()->for($station)->create(['code' => 'JT-19']);
        Production::factory()->for(Station::factory())->create(['code' => 'JT-19']);
        Production::factory()->for($station)->count(2)->create(['code' => null]);

        $this->assertSame(2, Production::query()->where('code', 'JT-19')->count());

        $this->expectException(QueryException::class);

        Production::factory()->for($station)->create(['code' => 'JT-19']);
    }

    public function test_a_user_crews_a_production_only_once(): void
    {
        $production = Production::factory()->create();
        $user = User::factory()->create();
        $production->crew()->attach($user);

        $this->expectException(QueryException::class);

        $production->crew()->attach($user);
    }

    public function test_deleting_a_production_or_a_vehicle_keeps_its_reservations(): void
    {
        $station = Station::factory()->create();
        $production = Production::factory()->for($station)->create();
        $vehicle = Vehicle::factory()->for($station)->create();
        $reservation = Reservation::factory()->for($station)->create([
            'production_id' => $production->id,
            'vehicle_id' => $vehicle->id,
        ]);

        $this->assertTrue($reservation->vehicle?->is($vehicle));
        $this->assertSame([$reservation->id], $vehicle->reservations->modelKeys());

        $production->delete();
        $vehicle->delete();

        $this->assertModelExists($reservation);
        $this->assertNull($reservation->fresh()?->production_id);
        $this->assertNull($reservation->fresh()?->vehicle_id);
    }

    public function test_vehicle_factory_builds_a_coherent_graph_in_one_station(): void
    {
        $station = Station::factory()->create();
        $vehicle = Vehicle::factory()->for($station)->create();

        $this->assertSame(1, Station::query()->count());
        $this->assertSame($station->id, $vehicle->station_id);
        $this->assertSame($station->id, $vehicle->equipmentItem->station_id);
        $this->assertSame($station->id, $vehicle->location?->station_id);
        $this->assertSame(LocationType::Vehicle, $vehicle->location?->type);
        $this->assertNull($vehicle->kit_id);
        $this->assertIsInt($vehicle->odometer_km);
        $this->assertIsInt($vehicle->seats);
        $this->assertIsInt($vehicle->payload_kg);
        $this->assertTrue($vehicle->equipmentItem->vehicle?->is($vehicle));
        $this->assertTrue($vehicle->location?->vehicle?->is($vehicle));
        $this->assertSame([$vehicle->id], $station->vehicles->modelKeys());
        $this->assertSame(0, (new Vehicle)->odometer_km);
    }

    public function test_vehicle_factory_without_an_explicit_station_still_uses_a_single_station(): void
    {
        $vehicle = Vehicle::factory()->withLoadout()->create();

        $this->assertSame(1, Station::query()->count());
        $this->assertSame([$vehicle->station_id], EquipmentItem::query()->distinct()->pluck('station_id')->all());
        $this->assertSame([$vehicle->station_id], Location::query()->distinct()->pluck('station_id')->all());
        $this->assertSame([$vehicle->station_id], Kit::query()->distinct()->pluck('station_id')->all());
    }

    public function test_vehicle_loadout_is_an_indivisible_kit_with_the_chassis_and_the_fitted_items(): void
    {
        $station = Station::factory()->create();
        $vehicle = Vehicle::factory()->for($station)->withLoadout(4)->create();
        $kit = $vehicle->kit;

        $this->assertInstanceOf(Kit::class, $kit);
        $this->assertTrue($kit->is_indivisible);
        $this->assertSame($station->id, $kit->station_id);
        $this->assertSame($vehicle->location_id, $kit->home_location_id);
        $this->assertTrue($kit->vehicle?->is($vehicle));
        $this->assertSame($kit->id, $vehicle->fresh()?->kit_id);
        $this->assertCount(5, $kit->equipmentItems);
        $this->assertContains($vehicle->equipment_item_id, $kit->equipmentItems->modelKeys());

        $fitted = $kit->equipmentItems->reject(fn (EquipmentItem $item): bool => $item->id === $vehicle->equipment_item_id);

        $this->assertCount(4, $fitted);
        $this->assertSame([$station->id], $fitted->pluck('station_id')->unique()->values()->all());
        $this->assertSame([$vehicle->location_id], $fitted->pluck('current_location_id')->unique()->values()->all());
        $this->assertSame(1, Station::query()->count());
    }

    public function test_vehicle_factory_optional_location_and_default_loadout_size(): void
    {
        $bare = Vehicle::factory()->withoutLocation()->create();

        $this->assertNull($bare->location_id);
        $this->assertSame(0, Location::query()->count());

        $loaded = Vehicle::factory()->withoutLocation()->withLoadout()->create();

        $this->assertNotNull($loaded->location_id);
        $this->assertSame(LocationType::Vehicle, $loaded->location?->type);
        $this->assertSame($loaded->station_id, $loaded->location?->station_id);
        $this->assertCount(4, $loaded->kit?->equipmentItems ?? []);
        $this->assertNotNull(Vehicle::factory()->archived()->create()->archived_at);
    }

    public function test_vehicle_plates_are_stored_with_their_normalised_form_for_comparison(): void
    {
        $station = Station::factory()->create();
        $active = Vehicle::factory()->for($station)->create(['plate' => 'VD 123 456']);
        // Plates move from an archived van to its replacement: the schema no longer forbids sharing one,
        // SaveVehicle / RestoreVehicle keep it to one van in service per station.
        $archived = Vehicle::factory()->for($station)->archived()->create(['plate' => 'vd-123.456']);

        $this->assertSame('VD123456', $active->plate_normalized);
        $this->assertSame('VD123456', $archived->fresh()?->plate_normalized);
        $this->assertSame('vd-123.456', $archived->fresh()?->plate);
        $this->assertSame([$active->id], Vehicle::activeWithPlate($station->id, 'vd 123456')->pluck('id')->all());
        $this->assertArrayNotHasKey('plate_normalized', $active->toArray());

        $active->update(['plate' => 'GE 1']);
        $this->assertSame('GE1', $active->fresh()?->plate_normalized);
    }

    public function test_a_chassis_a_kit_and_a_location_each_belong_to_one_vehicle(): void
    {
        $station = Station::factory()->create();
        $vehicle = Vehicle::factory()->for($station)->withLoadout(1)->create();

        foreach (['equipment_item_id', 'kit_id', 'location_id'] as $column) {
            try {
                Vehicle::factory()->for($station)->create([$column => $vehicle->getAttribute($column)]);
                $this->fail("Two vehicles must not share {$column}.");
            } catch (QueryException) {
                $this->assertSame(1, Vehicle::query()->where($column, $vehicle->getAttribute($column))->count());
            }
        }
    }

    public function test_a_chassis_cannot_be_deleted_while_its_vehicle_exists_and_kit_or_location_removal_detaches(): void
    {
        $vehicle = Vehicle::factory()->withLoadout(1)->create();

        $vehicle->kit?->delete();
        $vehicle->location?->delete();

        $this->assertNull($vehicle->fresh()?->kit_id);
        $this->assertNull($vehicle->fresh()?->location_id);

        $this->expectException(QueryException::class);

        $vehicle->equipmentItem->delete();
    }

    public function test_kits_are_divisible_by_default(): void
    {
        $kit = Kit::factory()->create();

        $this->assertFalse((new Kit)->is_indivisible);
        $this->assertFalse($kit->is_indivisible);
        $this->assertFalse($kit->fresh()?->is_indivisible);
        $this->assertNull($kit->archived_at);
        $this->assertNull($kit->vehicle);
        $this->assertTrue(Kit::factory()->indivisible()->create()->fresh()?->is_indivisible);
        $this->assertNotNull(Kit::factory()->archived()->create()->archived_at);
    }

    public function test_maintenance_plan_targets_an_item_of_its_station_by_default(): void
    {
        $station = Station::factory()->create();
        $plan = MaintenancePlan::factory()->for($station)->create(['next_due_on' => '2027-06-30', 'last_done_on' => '2026-06-30']);
        $plan = $plan->fresh() ?? $plan;

        $this->assertSame(1, Station::query()->count());
        $this->assertSame($station->id, $plan->equipmentItem?->station_id);
        $this->assertNull($plan->equipment_category_id);
        $this->assertNull($plan->category);
        $this->assertSame(12, $plan->interval_months);
        $this->assertSame(14, $plan->lead_days);
        $this->assertTrue($plan->is_active);
        $this->assertSame('2027-06-30', $plan->toArray()['next_due_on']);
        $this->assertSame('2026-06-30', $plan->last_done_on?->toDateString());
        $this->assertSame([$plan->id], $plan->equipmentItem->maintenancePlans->modelKeys());
        $this->assertSame([$plan->id], $station->maintenancePlans->modelKeys());
        $this->assertSame(14, (new MaintenancePlan)->lead_days);
        $this->assertTrue((new MaintenancePlan)->is_active);
    }

    public function test_maintenance_plan_factory_states(): void
    {
        $station = Station::factory()->create();
        $category = EquipmentCategory::factory()->for($station)->create();

        $categoryPlan = MaintenancePlan::factory()->for($station)->forCategory($category)->create();
        $this->assertNull($categoryPlan->equipment_item_id);
        $this->assertTrue($categoryPlan->category?->is($category));

        $generated = MaintenancePlan::factory()->for($station)->forCategory()->create();
        $this->assertNull($generated->equipment_item_id);
        $this->assertSame($station->id, $generated->category?->station_id);

        $mileage = MaintenancePlan::factory()->byMileage(20_000, 80_000)->create()->fresh();
        $this->assertNull($mileage?->interval_months);
        $this->assertNull($mileage?->next_due_on);
        $this->assertSame(20_000, $mileage?->interval_km);
        $this->assertSame(80_000, $mileage?->next_due_km);

        $elsewhere = EquipmentCategory::factory()->create();
        $stations = Station::query()->count();
        $elsewherePlan = MaintenancePlan::factory()->forCategory($elsewhere)->create();
        $this->assertSame($elsewhere->station_id, $elsewherePlan->station_id);
        $this->assertSame($stations, Station::query()->count());

        $equipment = EquipmentItem::factory()->for($station)->create();
        $itemPlan = MaintenancePlan::factory()->forCategory($elsewhere)->forItem($equipment)->create();
        $this->assertSame($station->id, $itemPlan->station_id);
        $this->assertTrue($itemPlan->equipmentItem?->is($equipment));
        $this->assertNull($itemPlan->equipment_category_id);
        $this->assertSame($stations, Station::query()->count());

        $this->assertTrue(MaintenancePlan::factory()->overdue()->create()->next_due_on?->isPast());
        $this->assertTrue(MaintenancePlan::factory()->dueSoon()->create()->next_due_on?->between(now(), now()->addDays(14)));
        $this->assertFalse(MaintenancePlan::factory()->inactive()->create()->is_active);
    }

    public function test_a_maintenance_plan_needs_a_target(): void
    {
        $this->expectException(LogicException::class);

        MaintenancePlan::factory()->create(['equipment_item_id' => null]);
    }

    public function test_a_maintenance_plan_cannot_target_both_an_item_and_a_category(): void
    {
        $station = Station::factory()->create();

        $this->expectException(LogicException::class);

        MaintenancePlan::factory()->for($station)->create([
            'equipment_category_id' => EquipmentCategory::factory()->for($station)->create()->id,
        ]);
    }

    public function test_preventive_issues_carry_the_work_order_fields_and_survive_their_plan(): void
    {
        $station = Station::factory()->create();
        $equipment = EquipmentItem::factory()->for($station)->create();
        $plan = MaintenancePlan::factory()->for($station)->create(['equipment_item_id' => $equipment->id]);
        $issue = EquipmentIssue::factory()->for($station)->create([
            'equipment_item_id' => $equipment->id,
            'maintenance_plan_id' => $plan->id,
            'type' => EquipmentIssueType::Preventive,
            'scheduled_for' => '2027-01-10',
            'expected_back_on' => '2027-01-12',
            'vendor' => 'Atelier Visuals SA',
            'cost_cents' => 45_050,
        ]);
        $issue = $issue->fresh() ?? $issue;

        $this->assertSame(EquipmentIssueType::Preventive, $issue->type);
        $this->assertSame('Entretien préventif', $issue->type->label());
        $this->assertSame('2027-01-10', $issue->toArray()['scheduled_for']);
        $this->assertSame('2027-01-12', $issue->expected_back_on?->toDateString());
        $this->assertSame('Atelier Visuals SA', $issue->vendor);
        $this->assertSame(45_050, $issue->cost_cents);
        $this->assertTrue($issue->maintenancePlan?->is($plan));
        $this->assertSame([$issue->id], $plan->issues->modelKeys());

        $plan->delete();

        $this->assertModelExists($issue);
        $this->assertNull($issue->fresh()?->maintenance_plan_id);
    }

    public function test_deleting_an_equipment_item_or_a_category_removes_its_maintenance_plans(): void
    {
        $station = Station::factory()->create();
        $itemPlan = MaintenancePlan::factory()->for($station)->create();
        $categoryPlan = MaintenancePlan::factory()->for($station)->forCategory()->create();

        $itemPlan->equipmentItem?->delete();
        $categoryPlan->category?->delete();

        $this->assertModelMissing($itemPlan);
        $this->assertModelMissing($categoryPlan);
    }

    public function test_equipment_value_fields_are_cast(): void
    {
        $equipment = EquipmentItem::factory()->create([
            'purchase_price_cents' => 1_249_900,
            'replacement_value_cents' => 1_400_000,
            'warranty_until' => '2028-02-29',
            'supplier' => 'Visuals Switzerland',
            'invoice_reference' => 'F-2026-0042',
        ])->fresh();

        $this->assertSame(1_249_900, $equipment?->purchase_price_cents);
        $this->assertSame(1_400_000, $equipment?->replacement_value_cents);
        $this->assertSame('2028-02-29', $equipment?->makeVisible(EquipmentItem::MANAGER_ONLY_FIELDS)->toArray()['warranty_until']);
        $this->assertSame('Visuals Switzerland', $equipment?->supplier);
        $this->assertSame('F-2026-0042', $equipment?->invoice_reference);

        $plain = EquipmentItem::factory()->create()->fresh();

        $this->assertNull($plain?->purchase_price_cents);
        $this->assertNull($plain?->warranty_until);
        $this->assertNull($plain?->vehicle);
    }

    public function test_equipment_item_factory_states(): void
    {
        $default = EquipmentItem::factory()->create();

        $this->assertSame(EquipmentCustodyStatus::Available, $default->custody_status);
        $this->assertSame(EquipmentLifecycleStatus::Active, $default->lifecycle_status);
        $this->assertSame(EquipmentCustodyStatus::CheckedOut, EquipmentItem::factory()->checkedOut()->create()->custody_status);
        $this->assertSame(EquipmentCustodyStatus::PendingInspection, EquipmentItem::factory()->pendingInspection()->create()->custody_status);
        $this->assertSame(EquipmentLifecycleStatus::Maintenance, EquipmentItem::factory()->inMaintenance()->create()->lifecycle_status);

        $missing = EquipmentItem::factory()->missing()->create();

        $this->assertSame(EquipmentLifecycleStatus::Missing, $missing->lifecycle_status);
        $this->assertSame(EquipmentCondition::Missing, $missing->condition);
        $this->assertNull($missing->current_location_id);

        $retired = EquipmentItem::factory()->retired()->create();

        $this->assertSame(EquipmentLifecycleStatus::Retired, $retired->lifecycle_status);
        $this->assertNotNull($retired->retired_at);
    }

    public function test_reservation_factory_states(): void
    {
        $this->assertSame(ReservationStatus::Requested, Reservation::factory()->create()->status);
        $this->assertSame(ReservationStatus::Draft, Reservation::factory()->draft()->create()->status);
        $this->assertSame(ReservationStatus::Requested, Reservation::factory()->draft()->requested()->create()->status);

        $approved = Reservation::factory()->approved()->create();

        $this->assertSame(ReservationStatus::Approved, $approved->status);
        $this->assertNotNull($approved->approved_at);
        $this->assertNotNull($approved->approvedBy);
        $this->assertNull($approved->checked_out_at);

        $checkedOut = Reservation::factory()->checkedOut()->create();

        $this->assertSame(ReservationStatus::CheckedOut, $checkedOut->status);
        $this->assertNotNull($checkedOut->approved_by_id);
        $this->assertTrue($checkedOut->starts_at->isPast());
        $this->assertTrue($checkedOut->ends_at->isFuture());
        $this->assertNotNull($checkedOut->checked_out_at);
        $this->assertNull($checkedOut->completed_at);

        $completed = Reservation::factory()->completed()->create();

        $this->assertSame(ReservationStatus::Completed, $completed->status);
        $this->assertTrue($completed->ends_at->isPast());
        $this->assertNotNull($completed->checked_out_at);
        $this->assertNotNull($completed->completed_at);
        $this->assertNull($completed->production);
        $this->assertNull($completed->vehicle);
    }

    public function test_stations_default_to_swiss_francs(): void
    {
        $station = Station::factory()->create();

        $this->assertSame('CHF', (new Station)->currency);
        $this->assertSame('CHF', $station->currency);
        $this->assertSame('CHF', $station->fresh()?->currency);
        $this->assertSame('EUR', Station::factory()->create(['currency' => 'EUR'])->fresh()?->currency);
    }

    public function test_condition_reports_record_an_optional_odometer_reading(): void
    {
        $this->assertNull(ConditionReport::factory()->create()->fresh()?->odometer_km);
        $this->assertSame(84_215, ConditionReport::factory()->create(['odometer_km' => '84215'])->fresh()?->odometer_km);
    }

    public function test_ledger_entry_factory_draws_gapless_sequences_from_the_station_counter(): void
    {
        $station = Station::factory()->create();

        $first = LedgerEntry::factory()->for($station)->create();
        $second = LedgerEntry::factory()->for($station)->create();
        $batch = LedgerEntry::factory()->for($station)->count(2)->create();
        $elsewhere = LedgerEntry::factory()->create();

        $this->assertSame([1, 2, 3, 4], [$first->sequence, $second->sequence, ...$batch->pluck('sequence')->all()]);
        $this->assertSame(1, $elsewhere->sequence);
        $this->assertSame(4, $station->fresh()?->ledger_sequence);

        $recorded = app(RecordLedgerEntry::class)->handle($station, null, LedgerEventType::VehicleCreated, 'Véhicule créé');

        $this->assertSame(5, $recorded->sequence);
        $this->assertSame(LedgerEventType::VehicleCreated, $recorded->fresh()?->event_type);
        $this->assertSame(9, LedgerEntry::factory()->for($station)->create(['sequence' => 9])->sequence);
    }

    public function test_new_enum_cases_have_french_labels(): void
    {
        $this->assertSame(
            ['planned' => 'Planifiée', 'confirmed' => 'Confirmée', 'wrapped' => 'Terminée', 'cancelled' => 'Annulée'],
            collect(ProductionStatus::cases())->mapWithKeys(fn (ProductionStatus $status): array => [$status->value => $status->label()])->all(),
        );
        $this->assertSame('preventive', EquipmentIssueType::Preventive->value);
        $this->assertSame('Entretien préventif', EquipmentIssueType::Preventive->label());

        foreach ([
            'reservation.extended' => LedgerEventType::ReservationExtended,
            'vehicle.created' => LedgerEventType::VehicleCreated,
            'vehicle.updated' => LedgerEventType::VehicleUpdated,
            'equipment.returned_to_service' => LedgerEventType::EquipmentReturnedToService,
        ] as $value => $case) {
            $this->assertSame($value, $case->value);
            $this->assertNotSame('', $case->label());
            $this->assertNotSame('', $case->filterLabel());
        }
    }

    public function test_status_badge_labels_and_colours_the_new_statuses(): void
    {
        $component = (string) file_get_contents(resource_path('js/components/material/StatusBadge.vue'));

        foreach (ProductionStatus::cases() as $status) {
            $this->assertStringContainsString("{$status->value}: '{$status->label()}'", $component);
        }

        $this->assertStringContainsString("preventive: 'Entretien préventif'", $component);

        foreach ([LedgerEventType::ReservationExtended, LedgerEventType::VehicleCreated, LedgerEventType::VehicleUpdated, LedgerEventType::EquipmentReturnedToService] as $event) {
            $this->assertStringContainsString("'{$event->value}': '{$event->label()}'", $component);
        }

        foreach (['planned', 'confirmed', 'wrapped', 'preventive'] as $coloured) {
            $this->assertSame(1, substr_count($component, "{$coloured}: '"), "{$coloured} needs one label");
            $this->assertGreaterThanOrEqual(1, substr_count($component, "'{$coloured}'"), "{$coloured} needs a colour");
        }
    }

    public function test_material_navigation_icons_are_registered_for_the_new_items(): void
    {
        $icons = (string) file_get_contents(resource_path('js/lib/materialNavigationIcons.ts'));

        foreach (["'chart-gantt': ChartGantt", 'clapperboard: Clapperboard', 'truck: Truck', 'wrench: Wrench'] as $entry) {
            $this->assertStringContainsString($entry, $icons);
        }
    }
}
