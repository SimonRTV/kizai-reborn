<?php

namespace Tests\Feature;

use App\Actions\Kits\SaveKit;
use App\Actions\Navigation\BuildMaterialNavigation;
use App\Actions\Vehicles\SaveVehicle;
use App\Enums\LedgerEventType;
use App\Enums\LocationType;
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
use App\Policies\ProductionPolicy;
use App\Policies\VehiclePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class VehicleManagementTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $member;

    private Location $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->member = $this->createStationMember($this->station, userAttributes: ['name' => 'Marc Membre']);
        $this->warehouse = Location::factory()->for($this->station)->create(['name' => 'Dépôt']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_vehicles_appear_in_the_navigation_and_use_ulids(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create();

        $this->assertTrue(Str::isUlid($vehicle->id));
        $this->actingAs($this->member)->get('/vehicles/1')->assertNotFound();

        $item = collect(app(BuildMaterialNavigation::class)->handle($this->member))->firstWhere('key', 'vehicles');

        $this->assertSame(['key' => 'vehicles', 'title' => 'Véhicules', 'href' => '/vehicles', 'icon' => 'truck', 'group' => 'workspace'], $item);
    }

    public function test_a_manager_creates_a_van_with_its_chassis_cargo_space_and_indivisible_loadout(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'current_location_id' => $this->warehouse->id]);
        $tripod = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'TRI-01', 'current_location_id' => $this->warehouse->id]);

        $this->actingAs($this->manager)
            ->get(route('vehicles.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('vehicles/Form')
                ->where('vehicle', null)
                ->has('equipment', 2)
                ->where('fuelTypes.0', ['value' => 'diesel', 'label' => 'Diesel'])
                ->where('licenseCategories.0', 'B'));

        $response = $this->actingAs($this->manager)->post(route('vehicles.store'), [
            'plate' => 'vd 123 456',
            'vin' => 'WDB9066331S123456',
            'seats' => 3,
            'payload_kg' => 1200,
            'license_category' => 'B',
            'fuel_type' => 'diesel',
            'odometer_km' => 84200,
            'notes' => 'Clé dans la boîte du dépôt.',
            'asset_tag' => 'VAN-01',
            'name' => 'Car régie 1',
            'manufacturer' => 'Mercedes-Benz',
            'model' => 'Sprinter',
            'fitted_equipment_item_ids' => [$camera->id, $tripod->id],
        ]);

        $vehicle = Vehicle::query()->sole();
        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('vehicles.show', $vehicle))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Véhicule créé.']);

        $this->assertSame('VD 123 456', $vehicle->plate);
        $this->assertSame(84200, $vehicle->odometer_km);
        $chassis = $vehicle->equipmentItem;
        $this->assertSame('VAN-01', $chassis->asset_tag);
        $this->assertSame('Véhicules', $chassis->category?->name);
        $this->assertSame(LocationType::Vehicle, $vehicle->location?->type);
        $this->assertSame('Car régie 1 · VD 123 456', $vehicle->location->name);

        $kit = $vehicle->kit;
        $this->assertNotNull($kit);
        $this->assertTrue($kit->is_indivisible);
        $this->assertSame('VAN-01-DOT', $kit->asset_tag);
        $this->assertSame($vehicle->location_id, $kit->home_location_id);
        $this->assertEqualsCanonicalizing([$chassis->id, $camera->id, $tripod->id], $kit->equipmentItems()->pluck('equipment_items.id')->all());
        $this->assertSame($vehicle->location_id, $camera->fresh()?->current_location_id);
        $this->assertSame($vehicle->location_id, $tripod->fresh()?->current_location_id);

        $entry = LedgerEntry::query()->where('event_type', LedgerEventType::VehicleCreated)->sole();
        $this->assertSame($kit->id, $entry->kit_id);
        $this->assertSame(['vehicle_id' => $vehicle->id, 'plate' => 'VD 123 456'], $entry->payload);
        $this->assertSame($chassis->id, $entry->items()->sole()->equipment_item_id);
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentCreated)->exists());
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::KitCreated)->exists());
    }

    public function test_a_new_van_reuses_the_existing_category_and_a_free_vehicle_location(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'véhicules', 'is_active' => false]);
        $location = Location::factory()->for($this->station)->create(['name' => 'Car régie 1', 'type' => 'vehicle']);

        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['location_id' => $location->id]))
            ->assertSessionHasNoErrors();

        $vehicle = Vehicle::query()->sole();
        $this->assertSame($category->id, $vehicle->equipmentItem->equipment_category_id);
        $this->assertTrue($category->fresh()?->is_active);
        $this->assertSame($location->id, $vehicle->location_id);
        $this->assertSame(1, EquipmentCategory::query()->count());
    }

    public function test_vehicle_validation_refuses_duplicate_plates_taken_tags_and_items_of_another_kit(): void
    {
        Vehicle::factory()->for($this->station)->create(['plate' => 'VD 123 456']);
        $otherKit = Kit::factory()->for($this->station)->create(['name' => 'Kit son']);
        $boxed = EquipmentItem::factory()->for($this->station)->create();
        $otherKit->equipmentItems()->attach($boxed);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'VAN-02-DOT']);
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();
        $street = Location::factory()->for($this->station)->create(['type' => 'storage']);

        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['plate' => 'vd 123 456']))
            ->assertSessionHasErrors(['plate' => 'Cette plaque est déjà utilisée par un véhicule actif de la station : archivez l’ancien véhicule pour la reprendre.']);
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['plate' => 'VD123456']))
            ->assertSessionHasErrors(['plate' => 'Cette plaque est déjà utilisée par un véhicule actif de la station : archivez l’ancien véhicule pour la reprendre.']);
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['plate' => 'vd-123.456']))
            ->assertSessionHasErrors('plate');
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['plate' => '- . -']))
            ->assertSessionHasErrors(['plate' => 'La plaque doit contenir au moins une lettre ou un chiffre.']);
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['asset_tag' => 'VAN-02']))
            ->assertSessionHasErrors(['asset_tag' => 'L’identifiant VAN-02-DOT de la dotation fixe est déjà utilisé dans la station : choisissez un autre identifiant.']);
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['fitted_equipment_item_ids' => [$boxed->id]]))
            ->assertSessionHasErrors(['fitted_equipment_item_ids' => 'Un matériel ne peut appartenir qu’à un seul kit actif : retirez-le de son kit avant de l’installer dans le véhicule.']);
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['fitted_equipment_item_ids' => [$foreign->id]]))
            ->assertSessionHasErrors('fitted_equipment_item_ids.0');
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['location_id' => $street->id, 'fuel_type' => 'kerosene', 'asset_tag' => '']))
            ->assertSessionHasErrors(['location_id', 'fuel_type', 'asset_tag']);

        $this->assertSame(1, Vehicle::query()->count());
    }

    public function test_the_loadout_kit_tag_is_checked_regardless_of_case(): void
    {
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'van-03-dot']);
        Kit::factory()->for($this->station)->create(['asset_tag' => 'van-04-dot']);

        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['asset_tag' => 'VAN-03']))
            ->assertSessionHasErrors(['asset_tag' => 'L’identifiant VAN-03-DOT de la dotation fixe est déjà utilisé dans la station : choisissez un autre identifiant.']);
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['asset_tag' => 'VAN-04']))
            ->assertSessionHasErrors(['asset_tag' => 'L’identifiant VAN-04-DOT de la dotation fixe est déjà utilisé dans la station : choisissez un autre identifiant.']);

        try {
            app(SaveVehicle::class)->handle($this->station, $this->manager, [
                'plate' => 'VD 4',
                'chassis' => ['asset_tag' => 'VAN-04', 'name' => 'Fourgon ENG'],
                'fitted_equipment_item_ids' => [],
            ]);
            $this->fail('The loadout kit tag should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['L’identifiant VAN-04-DOT de la dotation fixe est déjà utilisé dans la station : choisissez un autre identifiant pour le véhicule.'], $exception->errors()['asset_tag']);
        }

        $this->assertSame(0, Vehicle::query()->count());
    }

    public function test_a_plate_moves_from_an_archived_van_to_its_replacement(): void
    {
        $old = Vehicle::factory()->for($this->station)->withLoadout()->archived()->create(['plate' => 'VD 123 456']);
        $other = Vehicle::factory()->for($this->station)->withLoadout()->create(['plate' => 'GE 1']);

        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload(['plate' => 'vd123456']))
            ->assertSessionHasNoErrors();

        $replacement = Vehicle::query()->whereKeyNot([$old->id, $other->id])->sole();
        $this->assertSame('VD123456', $replacement->plate);
        $this->assertSame('VD123456', $replacement->plate_normalized);
        $this->assertSame('VD123456', $old->fresh()?->plate_normalized);

        // Another van in service cannot take it over, whatever the spelling.
        $this->actingAs($this->manager)->put(route('vehicles.update', $other), $this->vehiclePayload([
            'plate' => 'VD 123-456',
            'asset_tag' => $other->equipmentItem->asset_tag,
            'odometer_km' => $other->odometer_km,
        ]))->assertSessionHasErrors(['plate' => 'Cette plaque est déjà utilisée par un véhicule actif de la station : archivez l’ancien véhicule pour la reprendre.']);

        // The old van only comes back once the plate is free again.
        $this->actingAs($this->manager)->post(route('vehicles.restore', $old))
            ->assertSessionHasErrors(['vehicle' => 'La plaque VD 123 456 est utilisée par le véhicule actif « Fourgon ENG » (VD123456) : archivez-le ou changez sa plaque avant de restaurer celui-ci.']);
        $this->assertNotNull($old->fresh()?->archived_at);

        $this->actingAs($this->manager)->delete(route('vehicles.destroy', $replacement))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('vehicles.restore', $old))->assertSessionHasNoErrors();
        $this->assertNull($old->fresh()?->archived_at);
    }

    public function test_members_view_vehicles_but_only_managers_manage_them(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create();

        $this->actingAs($this->member)->get(route('vehicles.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('vehicles/Index')->has('vehicles', 1)->where('canCreate', false));
        $this->actingAs($this->member)->get(route('vehicles.show', $vehicle))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('vehicles/Show')
                ->where('permissions.update', false)
                ->where('permissions.archive', false)
                ->where('permissions.auditLoadout', false));
        $this->actingAs($this->member)->get(route('vehicles.create'))->assertForbidden();
        $this->actingAs($this->member)->post(route('vehicles.store'), $this->vehiclePayload())->assertForbidden();
        $this->actingAs($this->member)->get(route('vehicles.edit', $vehicle))->assertForbidden();
        $this->actingAs($this->member)->put(route('vehicles.update', $vehicle), $this->vehiclePayload())->assertForbidden();
        $this->actingAs($this->member)->delete(route('vehicles.destroy', $vehicle))->assertForbidden();

        $this->revokeMaterialPermission($this->member, VehiclePolicy::VIEW);
        $this->actingAs($this->member)->get(route('vehicles.index'))->assertForbidden();
        $this->actingAs($this->member)->get(route('vehicles.show', $vehicle))->assertForbidden();
    }

    public function test_vehicles_of_another_station_are_not_found(): void
    {
        $vehicle = Vehicle::factory()->for($this->createStation())->withLoadout()->create();

        $this->actingAs($this->manager)->get(route('vehicles.show', $vehicle))->assertNotFound();
        $this->actingAs($this->manager)->get(route('vehicles.edit', $vehicle))->assertNotFound();
        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload())->assertNotFound();
        $this->actingAs($this->manager)->delete(route('vehicles.destroy', $vehicle))->assertNotFound();
        $this->actingAs($this->manager)->post(route('vehicles.restore', $vehicle))->assertNotFound();
        $this->actingAs($this->manager)->get(route('vehicles.index'))
            ->assertInertia(fn (Assert $page) => $page->has('vehicles', 0));
    }

    public function test_updating_the_loadout_releases_removed_items_and_fits_new_ones(): void
    {
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload([
            'fitted_equipment_item_ids' => [
                ($kept = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->warehouse->id]))->id,
                ($removed = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->warehouse->id]))->id,
            ],
        ]))->assertSessionHasNoErrors();
        $vehicle = Vehicle::query()->sole();
        $added = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->warehouse->id]);

        $this->actingAs($this->manager)->get(route('vehicles.edit', $vehicle))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('vehicles/Form')
                ->where('vehicle.plate', 'VD 999 111')
                ->where('vehicle.fitted_equipment_item_ids', fn ($ids) => collect($ids)->sort()->values()->all() === collect([$kept->id, $removed->id])->sort()->values()->all())
                ->where('freeLocations', []));

        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload([
            'name' => 'Car régie renommé',
            'odometer_km' => 90000,
            'fitted_equipment_item_ids' => [$kept->id, $added->id],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('vehicles.show', $vehicle));

        $vehicle->refresh();
        $this->assertEqualsCanonicalizing(
            [$vehicle->equipment_item_id, $kept->id, $added->id],
            $vehicle->kit?->equipmentItems()->pluck('equipment_items.id')->all(),
        );
        $this->assertSame([], $removed->fresh()?->kits()->pluck('kits.id')->all());
        $this->assertSame($vehicle->location_id, $added->fresh()?->current_location_id);
        $this->assertSame('Car régie renommé', $vehicle->equipmentItem->name);
        $this->assertSame(90000, $vehicle->odometer_km);
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::VehicleUpdated)->exists());
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::KitMembershipChanged)->exists());

        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload(['odometer_km' => 1000]))
            ->assertSessionHasErrors(['odometer_km' => 'Le kilométrage ne peut pas être inférieur au dernier relevé (90000 km).']);
        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload(['fitted_equipment_item_ids' => [$vehicle->equipment_item_id]]))
            ->assertSessionHasErrors(['fitted_equipment_item_ids' => 'Le véhicule lui-même fait toujours partie de sa dotation fixe.']);
    }

    public function test_archiving_is_refused_while_gear_is_out_or_still_booked(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(2)->create();
        $fitted = $vehicle->kit?->equipmentItems->firstWhere('id', '!=', $vehicle->equipment_item_id);
        $this->assertInstanceOf(EquipmentItem::class, $fitted);
        $fitted->update(['custody_status' => 'checked_out']);

        $this->actingAs($this->manager)->delete(route('vehicles.destroy', $vehicle))
            ->assertSessionHasErrors(['vehicle' => "Ce véhicule ne peut pas être archivé tant que du matériel est sorti ou attend son inspection : {$fitted->asset_tag}."]);

        $fitted->update(['custody_status' => 'available']);
        $booking = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Match de samedi',
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'starts_at' => Carbon::parse('2026-12-12 08:00', 'Europe/Zurich')->utc(),
            'ends_at' => Carbon::parse('2026-12-12 20:00', 'Europe/Zurich')->utc(),
        ]);
        $booking->items()->create(['equipment_item_id' => $vehicle->equipment_item_id, 'source_kit_id' => $vehicle->kit_id]);

        $this->actingAs($this->manager)->delete(route('vehicles.destroy', $vehicle))
            ->assertSessionHasErrors(['vehicle' => 'Ce véhicule est encore attendu par des réservations : « Match de samedi » (12.12.2026). Annulez-les ou retirez-en le véhicule avant de l’archiver.']);

        $this->assertNull($vehicle->fresh()?->archived_at);
    }

    public function test_archiving_releases_the_loadout_and_restoring_brings_it_back(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(2)->create();
        $memberIds = $vehicle->kit?->equipmentItems()->pluck('equipment_items.id')->all() ?? [];

        $this->actingAs($this->member)->post(route('vehicles.restore', $vehicle))->assertForbidden();
        $this->actingAs($this->manager)->delete(route('vehicles.destroy', $vehicle))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('vehicles.show', $vehicle));

        $vehicle->refresh();
        $this->assertNotNull($vehicle->archived_at);
        $this->assertNotNull($vehicle->kit?->archived_at);
        $this->assertSame(0, $vehicle->kit?->equipmentItems()->count());
        $this->actingAs($this->manager)->get(route('vehicles.index'))
            ->assertInertia(fn (Assert $page) => $page->has('vehicles', 0)->where('archivedCount', 1));
        $this->actingAs($this->manager)->get(route('vehicles.index', ['archived' => 1]))
            ->assertInertia(fn (Assert $page) => $page->has('vehicles', 1)->where('vehicles.0.archived_at', fn ($value) => $value !== null));
        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload())->assertForbidden();

        $this->actingAs($this->manager)->post(route('vehicles.restore', $vehicle))->assertSessionHasNoErrors();

        $vehicle->refresh();
        $this->assertNull($vehicle->archived_at);
        $this->assertNull($vehicle->kit?->archived_at);
        $this->assertEqualsCanonicalizing($memberIds, $vehicle->kit?->equipmentItems()->pluck('equipment_items.id')->all());
        $this->assertSame(2, LedgerEntry::query()->where('event_type', LedgerEventType::VehicleUpdated)->count());
    }

    public function test_the_fleet_board_shows_status_reservations_and_next_maintenance(): void
    {
        $free = Vehicle::factory()->for($this->station)->withLoadout()->create(['plate' => 'VD 1']);
        $booked = Vehicle::factory()->for($this->station)->withLoadout()->create(['plate' => 'VD 2']);
        $out = Vehicle::factory()->for($this->station)->withLoadout()->create(['plate' => 'VD 3']);
        $out->equipmentItem->update(['custody_status' => 'checked_out']);
        MaintenancePlan::factory()->for($this->station)->forItem($free->equipmentItem)->create(['name' => 'Service 30 000 km', 'next_due_on' => '2027-01-15', 'is_active' => true]);
        $running = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Tournage confidentiel',
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(5),
        ]);
        $running->items()->create(['equipment_item_id' => $booked->equipment_item_id, 'source_kit_id' => $booked->kit_id]);
        $upcoming = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Mon reportage',
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(3),
        ]);
        $upcoming->items()->create(['equipment_item_id' => $booked->equipment_item_id, 'source_kit_id' => $booked->kit_id]);

        $this->actingAs($this->member)->get(route('vehicles.index'))->assertOk()
            ->assertInertia(function (Assert $page) use ($free, $booked, $out): void {
                $vehicles = collect($page->toArray()['props']['vehicles'])->keyBy('id');

                $this->assertSame('available', $vehicles[$free->id]['status']);
                $this->assertSame('Service 30 000 km', $vehicles[$free->id]['next_maintenance']['name']);
                $this->assertSame('2027-01-15', $vehicles[$free->id]['next_maintenance']['next_due_on']);
                $this->assertSame(3, $vehicles[$free->id]['fitted_count']);
                $this->assertSame('reserved', $vehicles[$booked->id]['status']);
                $this->assertSame('Réservé', $vehicles[$booked->id]['current_reservation']['title']);
                $this->assertNull($vehicles[$booked->id]['current_reservation']['responsible_user']);
                $this->assertSame('Mon reportage', $vehicles[$booked->id]['next_reservation']['title']);
                $this->assertSame('checked_out', $vehicles[$out->id]['status']);
            });
    }

    public function test_the_fleet_board_only_names_the_production_for_people_allowed_to_see_productions(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create();
        $production = Production::factory()->for($this->station)->create(['name' => 'Tour de Romandie']);
        $booking = Reservation::factory()->for($this->station)->approved()->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'production_id' => $production->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);
        $booking->items()->create(['equipment_item_id' => $vehicle->equipment_item_id, 'source_kit_id' => $vehicle->kit_id]);

        $this->actingAs($this->member)->get(route('vehicles.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicles.0.next_reservation.title', 'Réservé')
                ->where('vehicles.0.next_reservation.production.name', 'Tour de Romandie'));

        $this->revokeMaterialPermission($this->member, ProductionPolicy::VIEW);

        $this->actingAs($this->member)->get(route('vehicles.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicles.0.next_reservation.title', 'Réservé')
                ->where('vehicles.0.next_reservation.production', null));
        $this->actingAs($this->member)->get(route('vehicles.show', $vehicle))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('planning.0.production', null));
    }

    public function test_a_fitted_item_retired_since_stays_editable_and_can_be_removed_from_the_loadout(): void
    {
        $this->actingAs($this->manager)->post(route('vehicles.store'), $this->vehiclePayload([
            'fitted_equipment_item_ids' => [
                ($kept = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'A-KEPT']))->id,
                ($worn = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'B-WORN']))->id,
            ],
        ]))->assertSessionHasNoErrors();
        $vehicle = Vehicle::query()->sole();
        $worn->update(['lifecycle_status' => 'retired']);
        $otherRetired = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'C-OLD', 'lifecycle_status' => 'retired']);

        $this->actingAs($this->manager)->get(route('vehicles.edit', $vehicle))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicle.kit_id', $vehicle->kit_id)
                ->where('equipment', fn ($equipment) => collect($equipment)->pluck('retired', 'asset_tag')->all() === ['A-KEPT' => false, 'B-WORN' => true]));

        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload([
            'fitted_equipment_item_ids' => [$kept->id, $worn->id],
        ]))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload([
            'fitted_equipment_item_ids' => [$kept->id, $worn->id, $otherRetired->id],
        ]))->assertSessionHasErrors(['fitted_equipment_item_ids' => 'Le matériel C-OLD est retiré du service.']);

        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $this->vehiclePayload([
            'fitted_equipment_item_ids' => [$kept->id],
        ]))->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(
            [$vehicle->equipment_item_id, $kept->id],
            $vehicle->fresh()?->kit?->equipmentItems()->pluck('equipment_items.id')->all(),
        );
    }

    public function test_the_vehicle_page_shows_loadout_load_planning_maintenance_and_odometer(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(2)->create(['odometer_km' => 50000]);
        $extra = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LUM-09', 'custody_status' => 'checked_out']);
        $trip = Reservation::factory()->for($this->station)->checkedOut()->create([
            'title' => 'Reportage montagne',
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'vehicle_id' => $vehicle->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
        ]);
        $chassisLine = $trip->items()->create(['equipment_item_id' => $vehicle->equipment_item_id, 'source_kit_id' => $vehicle->kit_id, 'status' => 'issued']);
        $trip->items()->create(['equipment_item_id' => $extra->id, 'status' => 'issued']);
        ConditionReport::query()->create([
            'station_id' => $this->station->id,
            'reservation_id' => $trip->id,
            'reservation_item_id' => $chassisLine->id,
            'equipment_item_id' => $vehicle->equipment_item_id,
            'actor_user_id' => $this->member->id,
            'phase' => 'checkout',
            'condition' => 'good',
            'notes' => 'Départ',
            'odometer_km' => 50120,
            'reported_at' => now()->subDay(),
        ]);
        MaintenancePlan::factory()->for($this->station)->forItem($vehicle->equipmentItem)->create(['name' => 'Expertise', 'next_due_on' => '2026-12-01', 'is_active' => true]);
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $vehicle->equipment_item_id,
            'status' => 'open',
            'type' => 'maintenance',
            'description' => 'Pneu avant usé',
        ]);

        $this->actingAs($this->manager)->get(route('vehicles.show', $vehicle))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('vehicles/Show')
                ->where('vehicle.plate', $vehicle->plate)
                ->where('vehicle.status', 'reserved')
                ->has('fittedItems', 2)
                ->where('fittedItems.0.in_van', true)
                ->has('currentLoad', 1)
                ->where('currentLoad.0.asset_tag', 'LUM-09')
                ->where('currentLoad.0.reservation.title', 'Reportage montagne')
                ->has('planning', 1)
                ->where('planning.0.books_vehicle', true)
                ->where('maintenance.plans.0.name', 'Expertise')
                ->where('maintenance.plans.0.is_overdue', true)
                ->where('maintenance.issues.0.description', 'Pneu avant usé')
                ->where('odometerReadings.0.odometer_km', 50120)
                ->where('odometerReadings.0.reservation.title', 'Reportage montagne')
                ->where('links.maintenance', '/maintenance')
                ->where('permissions.update', true)
                ->where('permissions.auditLoadout', true)
                ->where('permissions.viewLedger', true)
                ->where('qrCode', fn ($value) => str_starts_with((string) $value, 'data:image/')));

        $this->actingAs($this->member)->get(route('vehicles.show', $vehicle))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentLoad.0.reservation.title', 'Reportage montagne')
                ->where('links.maintenance', null)
                ->where('permissions.viewLedger', false));
        $this->actingAs($this->member)->get(route('maintenance.index'))->assertForbidden();
    }

    public function test_the_management_dashboard_shows_the_fleet_card_to_managers_only(): void
    {
        $free = Vehicle::factory()->for($this->station)->withLoadout()->create(['plate' => 'VD 10']);
        $out = Vehicle::factory()->for($this->station)->withLoadout()->create(['plate' => 'VD 11']);
        $out->equipmentItem->update(['custody_status' => 'checked_out']);
        Vehicle::factory()->for($this->station)->withLoadout()->archived()->create(['plate' => 'VD 12']);

        $this->actingAs($this->manager)->get(route('dashboard'))->assertOk()
            ->assertInertia(function (Assert $page) use ($free, $out): void {
                $board = $page->toArray()['props']['vehiclesBoard'];
                $vehicles = collect($board['vehicles'])->keyBy('id');

                $this->assertSame(2, $board['total']);
                $this->assertSame(['VD 10', 'VD 11'], $vehicles->pluck('plate')->sort()->values()->all());
                $this->assertSame('available', $vehicles[$free->id]['status']);
                $this->assertSame('checked_out', $vehicles[$out->id]['status']);
            });

        $this->actingAs($this->member)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('vehiclesBoard', null));
    }

    public function test_the_vehicle_page_opens_the_reservation_form_with_the_van_preselected(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create();
        $archived = Vehicle::factory()->for($this->station)->withLoadout()->archived()->create();

        $this->actingAs($this->member)->get(route('reservations.create', ['vehicle' => $vehicle->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->where('defaults.vehicle_id', $vehicle->id)
                ->where('vehicles', fn ($vehicles) => collect($vehicles)->pluck('id')->all() === [$vehicle->id]));

        $this->actingAs($this->member)->get(route('reservations.create', ['vehicle' => $archived->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('defaults.vehicle_id', null));
    }

    public function test_the_loadout_kit_of_a_van_is_only_recomposed_and_restored_through_its_vehicle(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(2)->create(['plate' => 'VD 7']);
        /** @var Kit $kit */
        $kit = $vehicle->fresh()?->kit;
        $memberIds = $kit->equipmentItems()->pluck('equipment_items.id')->all();
        $fittedIds = array_values(array_diff($memberIds, [$vehicle->equipment_item_id]));
        $loose = EquipmentItem::factory()->for($this->station)->create();
        $kitPayload = fn (array $ids): array => ['asset_tag' => $kit->asset_tag, 'name' => $kit->name, 'home_location_id' => $kit->home_location_id, 'equipment_item_ids' => $ids];

        $this->actingAs($this->manager)->put(route('kits.update', $kit), $kitPayload($fittedIds))
            ->assertSessionHasErrors(['equipment_item_ids' => 'La composition de la dotation fixe d’un véhicule se modifie depuis la fiche du véhicule.']);
        $this->put(route('kits.update', $kit), $kitPayload([...$memberIds, $loose->id]))
            ->assertSessionHasErrors(['equipment_item_ids' => 'La composition de la dotation fixe d’un véhicule se modifie depuis la fiche du véhicule.']);
        $this->assertEqualsCanonicalizing($memberIds, $kit->equipmentItems()->pluck('equipment_items.id')->all());

        try {
            app(SaveKit::class)->handle($this->station, $this->manager, $kitPayload($fittedIds), $kit);
            $this->fail('A loadout without its chassis must be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['equipment_item_ids' => ['Le véhicule VD 7 fait toujours partie de sa dotation fixe.']], $exception->errors());
        }

        $this->delete(route('vehicles.destroy', $vehicle))->assertSessionHasNoErrors();
        $this->post(route('kits.restore', $kit))
            ->assertSessionHasErrors(['kit' => 'Ce kit est la dotation fixe d’un véhicule archivé : restaurez le véhicule pour le reprendre.']);
        $this->assertNotNull($kit->fresh()?->archived_at);

        $this->post(route('vehicles.restore', $vehicle))->assertSessionHasNoErrors();
        $this->assertNull($kit->fresh()?->archived_at);
        $this->assertEqualsCanonicalizing($memberIds, $kit->equipmentItems()->pluck('equipment_items.id')->all());
    }

    public function test_the_tag_and_home_of_a_van_loadout_only_change_through_the_vehicle(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(1)->create(['plate' => 'VD 8']);
        /** @var Kit $kit */
        $kit = $vehicle->fresh()?->kit;
        $kit->update(['asset_tag' => 'VAN-08-DOT']);
        $memberIds = $kit->equipmentItems()->pluck('equipment_items.id')->all();
        $kitPayload = fn (array $overrides = []): array => [
            'asset_tag' => 'VAN-08-DOT',
            'name' => 'Dotation renommée',
            'home_location_id' => $vehicle->location_id,
            'equipment_item_ids' => $memberIds,
            ...$overrides,
        ];

        $this->actingAs($this->manager)->get(route('kits.show', $kit))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('kit.vehicle.plate', 'VD 8')->where('kit.home_location.id', $vehicle->location_id));

        $this->put(route('kits.update', $kit), $kitPayload(['asset_tag' => 'KIT-LIBRE']))
            ->assertSessionHasErrors(['asset_tag' => 'L’identifiant de la dotation fixe suit celui du véhicule : modifiez-le depuis la fiche du véhicule.']);
        $this->put(route('kits.update', $kit), $kitPayload(['home_location_id' => $this->warehouse->id]))
            ->assertSessionHasErrors(['home_location_id' => 'La dotation fixe d’un véhicule reste rangée dans son espace de chargement.']);
        $this->put(route('kits.update', $kit), $kitPayload(['home_location_id' => '']))
            ->assertSessionHasErrors('home_location_id');
        $this->assertSame('VAN-08-DOT', $kit->fresh()?->asset_tag);
        $this->assertSame($vehicle->location_id, $kit->fresh()?->home_location_id);

        try {
            app(SaveKit::class)->handle($this->station, $this->manager, $kitPayload(['asset_tag' => 'KIT-LIBRE', 'home_location_id' => $this->warehouse->id]), $kit);
            $this->fail('The tag and home of a loadout must be refused outside the vehicle form.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'asset_tag' => ['L’identifiant de la dotation fixe suit celui du véhicule : modifiez-le depuis la fiche du véhicule.'],
                'home_location_id' => ['La dotation fixe d’un véhicule reste rangée dans son espace de chargement.'],
            ], $exception->errors());
        }

        // The other details are still edited from the kit form.
        $this->put(route('kits.update', $kit), $kitPayload())->assertSessionHasNoErrors();
        $this->assertSame('Dotation renommée', $kit->fresh()?->name);

        // The vehicle form keeps the loadout tag in line with the chassis tag.
        $this->put(route('vehicles.update', $vehicle), $this->vehiclePayload([
            'plate' => 'VD 8',
            'asset_tag' => 'VAN-80',
            'odometer_km' => $vehicle->odometer_km,
            'fitted_equipment_item_ids' => array_values(array_diff($memberIds, [$vehicle->equipment_item_id])),
        ]))->assertSessionHasNoErrors();
        $this->assertSame('VAN-80-DOT', $kit->fresh()?->asset_tag);
        $this->assertSame($vehicle->location_id, $kit->fresh()?->home_location_id);

        // Once the van is archived, its loadout offers no restore of its own.
        $this->delete(route('vehicles.destroy', $vehicle))->assertSessionHasNoErrors();
        $this->get(route('kits.show', $kit))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('permissions.restore', false));

        $loose = Kit::factory()->for($this->station)->create(['archived_at' => now()]);
        $this->get(route('kits.show', $loose))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('permissions.restore', true));
    }

    public function test_an_item_still_promised_to_a_reservation_cannot_be_fitted_in_a_van(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(1)->create();
        $vehicle->load(['equipmentItem', 'kit']);
        $fittedIds = array_values(array_diff($vehicle->kit?->equipmentItems()->pluck('equipment_items.id')->all() ?? [], [$vehicle->equipment_item_id]));
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-9', 'current_location_id' => $this->warehouse->id]);
        $booking = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Match de samedi',
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'starts_at' => Carbon::parse('2026-12-12 08:00', 'Europe/Zurich')->utc(),
            'ends_at' => Carbon::parse('2026-12-12 20:00', 'Europe/Zurich')->utc(),
        ]);
        $line = $booking->items()->create(['equipment_item_id' => $camera->id]);
        $payload = $this->vehiclePayload([
            'plate' => $vehicle->plate,
            'asset_tag' => $vehicle->equipmentItem->asset_tag,
            'name' => $vehicle->equipmentItem->name,
            'odometer_km' => $vehicle->odometer_km,
            'fitted_equipment_item_ids' => [...$fittedIds, $camera->id],
        ]);
        $message = 'Le matériel CAM-9 est encore attendu par la réservation « Match de samedi » (12.12.2026) : retirez-le de cette réservation ou attendez son retour avant de l’installer dans le véhicule.';

        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $payload)
            ->assertSessionHasErrors(['fitted_equipment_item_ids' => $message]);
        $this->assertSame([], $camera->fresh()?->kits()->pluck('kits.id')->all());
        $this->assertSame($this->warehouse->id, $camera->fresh()?->current_location_id);

        // Out on that booking, it still cannot be fitted.
        $booking->update(['status' => 'checked_out']);
        $line->update(['status' => 'issued', 'issued_at' => now()]);
        $this->put(route('vehicles.update', $vehicle), $payload)->assertSessionHasErrors(['fitted_equipment_item_ids' => $message]);

        // Once it is back, it can be fitted.
        $line->update(['status' => 'returned', 'returned_at' => now()]);
        $booking->update(['status' => 'completed', 'completed_at' => now()]);
        $this->put(route('vehicles.update', $vehicle), $payload)->assertSessionHasNoErrors();
        $this->assertContains($camera->id, $vehicle->kit?->equipmentItems()->pluck('equipment_items.id')->all() ?? []);
    }

    public function test_a_manager_corrects_a_wrong_odometer_reading_with_a_reason(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create(['odometer_km' => 523400]);
        $vehicle->load('equipmentItem');
        $payload = fn (array $overrides = []): array => $this->vehiclePayload([
            'plate' => $vehicle->plate,
            'asset_tag' => $vehicle->equipmentItem->asset_tag,
            'name' => $vehicle->equipmentItem->name,
            'odometer_km' => 52340,
            ...$overrides,
        ]);

        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $payload())
            ->assertSessionHasErrors(['odometer_km' => 'Le kilométrage ne peut pas être inférieur au dernier relevé (523400 km).']);
        $this->assertSame(523400, $vehicle->fresh()?->odometer_km);

        $this->put(route('vehicles.update', $vehicle), $payload(['odometer_correction_reason' => str_repeat('x', 501)]))
            ->assertSessionHasErrors('odometer_correction_reason');

        $this->put(route('vehicles.update', $vehicle), $payload(['odometer_correction_reason' => 'Faute de frappe au retour du 3 décembre']))
            ->assertSessionHasNoErrors();

        $this->assertSame(52340, $vehicle->fresh()?->odometer_km);
        $entry = LedgerEntry::query()->where('event_type', LedgerEventType::VehicleUpdated)->latest('sequence')->firstOrFail();
        $this->assertSame(['before' => 523400, 'after' => 52340, 'reason' => 'Faute de frappe au retour du 3 décembre'], $entry->payload['odometer_correction']);
        $this->assertSame(523400, $entry->items->sole()->before_state['odometer_km']);
        $this->assertSame(52340, $entry->items->sole()->after_state['odometer_km']);

        // A plain update without a correction records no correction.
        $this->put(route('vehicles.update', $vehicle), $payload(['odometer_km' => 52600]))->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('odometer_correction', LedgerEntry::query()->where('event_type', LedgerEventType::VehicleUpdated)->latest('sequence')->firstOrFail()->payload);
    }

    public function test_an_odometer_correction_brings_the_mileage_plans_rolled_from_the_wrong_reading_back(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create(['odometer_km' => 523400]);
        $vehicle->load('equipmentItem');
        $chassis = $vehicle->equipmentItem;
        $rolledFromTypo = MaintenancePlan::factory()->forItem($chassis)->create(['name' => 'Service', 'interval_months' => null, 'next_due_on' => null, 'interval_km' => 20000, 'next_due_km' => 543400]);
        $alreadyBelow = MaintenancePlan::factory()->forItem($chassis)->create(['name' => 'Pneus', 'interval_km' => 30000, 'next_due_km' => 60000]);
        $paused = MaintenancePlan::factory()->forItem($chassis)->create(['interval_km' => 20000, 'next_due_km' => 543400, 'is_active' => false]);
        $dateOnly = MaintenancePlan::factory()->forItem($chassis)->create(['next_due_on' => '2027-03-01']);
        $otherItem = MaintenancePlan::factory()->forItem(EquipmentItem::factory()->for($this->station)->create())->create(['interval_km' => 20000, 'next_due_km' => 543400]);
        $payload = fn (array $overrides = []): array => $this->vehiclePayload([
            'plate' => $vehicle->plate,
            'asset_tag' => $chassis->asset_tag,
            'name' => $chassis->name,
            ...$overrides,
        ]);

        // Raising the odometer never touches the plans.
        $this->actingAs($this->manager)->put(route('vehicles.update', $vehicle), $payload(['odometer_km' => 523500]))->assertSessionHasNoErrors();
        $this->assertSame(543400, $rolledFromTypo->fresh()?->next_due_km);

        $this->put(route('vehicles.update', $vehicle), $payload(['odometer_km' => 52340, 'odometer_correction_reason' => 'Faute de frappe']))
            ->assertSessionHasNoErrors();

        $this->assertSame(72340, $rolledFromTypo->fresh()?->next_due_km);
        $this->assertSame(60000, $alreadyBelow->fresh()?->next_due_km);
        $this->assertSame(543400, $paused->fresh()?->next_due_km);
        $this->assertNull($dateOnly->fresh()?->next_due_km);
        $this->assertSame('2027-03-01', $dateOnly->fresh()?->next_due_on?->toDateString());
        $this->assertSame(543400, $otherItem->fresh()?->next_due_km);

        $entry = LedgerEntry::query()->where('event_type', LedgerEventType::VehicleUpdated)->latest('sequence')->firstOrFail();
        $this->assertSame([
            'before' => 523500,
            'after' => 52340,
            'reason' => 'Faute de frappe',
            'maintenance_plans' => [
                ['id' => $rolledFromTypo->id, 'name' => 'Service', 'next_due_km_before' => 543400, 'next_due_km_after' => 72340],
            ],
        ], $entry->payload['odometer_correction']);
    }

    public function test_the_fleet_board_shows_an_overdue_mileage_service_before_a_later_dated_plan(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout()->create(['odometer_km' => 81000]);
        $vehicle->load('equipmentItem');
        MaintenancePlan::factory()->for($this->station)->forItem($vehicle->equipmentItem)->create(['name' => 'Expertise', 'next_due_on' => '2028-03-01', 'interval_km' => null, 'next_due_km' => null]);
        MaintenancePlan::factory()->for($this->station)->forItem($vehicle->equipmentItem)->byMileage(20000, 100000)->create(['name' => 'Pneus']);
        MaintenancePlan::factory()->for($this->station)->forItem($vehicle->equipmentItem)->byMileage(20000, 80000)->create(['name' => 'Vidange']);

        $nextMaintenance = fn (): array => $this->actingAs($this->manager)->get(route('vehicles.index'))->assertOk()
            ->inertiaProps('vehicles.0.next_maintenance');

        $this->assertSame(['Vidange', null, 80000], [$nextMaintenance()['name'], $nextMaintenance()['next_due_on'], $nextMaintenance()['next_due_km']]);

        // Once the oil change is done, the dated plan comes first again, before the far mileage plan.
        MaintenancePlan::query()->where('name', 'Vidange')->update(['next_due_km' => 101000]);
        MaintenancePlan::query()->where('name', 'Expertise')->update(['next_due_on' => '2026-12-20']);
        $this->assertSame('Expertise', $nextMaintenance()['name']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function vehiclePayload(array $overrides = []): array
    {
        return [
            'plate' => 'VD 999 111',
            'seats' => 3,
            'license_category' => 'B',
            'fuel_type' => 'diesel',
            'odometer_km' => 1000,
            'asset_tag' => 'VAN-02',
            'name' => 'Fourgon ENG',
            'fitted_equipment_item_ids' => [],
            ...$overrides,
        ];
    }
}
