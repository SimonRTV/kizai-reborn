<?php

namespace Tests\Feature;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Reservations\SaveReservation;
use App\Enums\ReservationStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class VehicleReservationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $crew;

    private User $otherCrew;

    private Location $garage;

    private Vehicle $van;

    private EquipmentItem $fitted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich', 'self_return_requires_inspection' => true]);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->crew = $this->createStationMember($this->station, canAutoApprove: true, canSelfService: true, userAttributes: ['name' => 'Équipe A']);
        $this->otherCrew = $this->createStationMember($this->station, canSelfService: true, userAttributes: ['name' => 'Équipe B']);
        $this->garage = Location::factory()->for($this->station)->create(['name' => 'Garage']);
        $this->van = Vehicle::factory()->for($this->station)->withLoadout(2)->create(['plate' => 'VD 100', 'odometer_km' => 50000]);
        $this->van->load(['kit.equipmentItems', 'equipmentItem']);
        $this->van->equipmentItem->update(['asset_tag' => 'VAN-01']);
        $fitted = $this->van->kit?->equipmentItems->firstWhere('id', '!=', $this->van->equipment_item_id);
        $this->assertInstanceOf(EquipmentItem::class, $fitted);
        $this->fitted = $fitted;
        $this->fitted->update(['asset_tag' => 'CAM-VAN']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_availability_hides_fitted_items_and_lists_vans_with_their_availability(): void
    {
        $loose = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-FREE']);
        $busyVan = Vehicle::factory()->for($this->station)->withLoadout(1)->create(['plate' => 'VD 200']);
        $production = Production::factory()->for($this->station)->create();
        $booking = $this->reservation($this->otherCrew, 'approved', ['production_id' => $production->id]);
        $booking->items()->create(['equipment_item_id' => $busyVan->equipment_item_id, 'source_kit_id' => $busyVan->kit_id]);

        $response = $this->actingAs($this->crew)
            ->getJson(route('reservations.availability', [
                'starts_at' => '2026-12-12 08:00',
                'ends_at' => '2026-12-12 18:00',
                'equipment_item_ids' => [$this->fitted->id],
                'production_id' => $production->id,
            ]))
            ->assertOk();

        $equipmentIds = array_column($response->json('equipment'), 'id');
        $this->assertContains($loose->id, $equipmentIds);
        $this->assertNotContains($this->fitted->id, $equipmentIds);
        $this->assertNotContains($this->van->equipment_item_id, $equipmentIds);
        $this->assertNotContains($this->van->kit_id, array_column($response->json('kits'), 'id'));
        $response->assertJsonPath('unavailable_equipment.0.id', $this->fitted->id)
            ->assertJsonPath('unavailable_equipment.0.reason', 'Fait partie de la dotation du véhicule VD 100 — réservez le véhicule.');

        $vehicles = collect($response->json('vehicles'))->keyBy('plate');
        $this->assertTrue($vehicles['VD 100']['available']);
        $this->assertSame($this->van->kit_id, $vehicles['VD 100']['kit_id']);
        $this->assertSame(3, $vehicles['VD 100']['equipment_count']);
        $this->assertFalse($vehicles['VD 200']['available']);
        $this->assertSame('Déjà réservé pour cette période.', $vehicles['VD 200']['reason']);
        $this->assertTrue($vehicles['VD 200']['booked_by_production']);

        // A fitted item in maintenance no longer keeps the van at the depot: the van leaves without it.
        $this->fitted->update(['lifecycle_status' => 'maintenance']);
        $vehicles = collect($this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00']))
            ->json('vehicles'))->keyBy('plate');
        $this->assertTrue($vehicles['VD 100']['available']);
        $this->assertNull($vehicles['VD 100']['reason']);
        $this->assertSame("Dotation incomplète : CAM-VAN {$this->fitted->name} en maintenance — le véhicule partira sans.", $vehicles['VD 100']['warning']);
    }

    public function test_booking_the_van_books_its_whole_loadout_and_links_the_reservation(): void
    {
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame($this->van->id, $reservation->vehicle_id);
        $this->assertSame(ReservationStatus::Approved, $reservation->status);
        $this->assertEqualsCanonicalizing(
            $this->van->kit?->equipmentItems->modelKeys(),
            $reservation->items()->pluck('equipment_item_id')->all(),
        );
        $this->assertSame([$this->van->kit_id], $reservation->items()->distinct()->pluck('source_kit_id')->all());
        $this->assertSame($this->van->id, LedgerEntry::query()->where('event_type', 'reservation.created')->sole()->payload['vehicle_id']);

        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.vehicle.plate', 'VD 100')
                ->where('permissions.viewVehicle', true));
        $this->actingAs($this->crew)->get(route('reservations.index', ['view' => 'list']))
            ->assertInertia(fn (Assert $page) => $page->where('reservations.data.0.vehicle.plate', 'VD 100'));
    }

    public function test_two_crews_cannot_both_get_the_same_van(): void
    {
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->otherCrew)
            ->post(route('reservations.store'), $this->payload([
                'title' => 'Deuxième équipe',
                'responsible_user_id' => $this->otherCrew->id,
                'starts_at' => '2026-12-12 12:00',
                'ends_at' => '2026-12-12 22:00',
                'kit_ids' => [$this->van->kit_id],
            ]))
            ->assertSessionHasNoErrors();

        $second = Reservation::query()->where('title', 'Deuxième équipe')->sole();
        $this->assertSame(ReservationStatus::Requested, $second->status);

        $this->actingAs($this->manager)->post(route('reservations.approve', $second))->assertSessionHasErrors();
        $this->assertSame(ReservationStatus::Requested, $second->fresh()?->status);
    }

    public function test_fitted_items_cannot_be_booked_on_their_own_nor_left_out_of_their_kit(): void
    {
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$this->fitted->id]]))
            ->assertSessionHasErrors([
                'equipment_item_ids' => 'Le matériel CAM-VAN ne peut pas être réservé seul. Fait partie de la dotation du véhicule VD 100 — réservez le véhicule.',
            ]);

        $this->expectException(ValidationException::class);

        try {
            app(SaveReservation::class)->handle($this->station, $this->manager, [
                ...$this->payload(['kit_ids' => [$this->van->kit_id]]),
                'excluded_equipment_item_ids' => [$this->fitted->id],
            ]);
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['kit_ids' => ["Le kit « {$this->van->kit?->name} » est indivisible : il ne peut pas être réservé sans une partie de son contenu."]],
                $exception->errors(),
            );

            throw $exception;
        } finally {
            $this->assertSame(0, Reservation::query()->count());
        }
    }

    public function test_flight_cased_indivisible_kits_follow_the_same_rule(): void
    {
        $case = Kit::factory()->for($this->station)->indivisible()->create(['name' => 'Valise drone']);
        $drone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'DRN-01']);
        $case->equipmentItems()->attach($drone);

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$drone->id]]))
            ->assertSessionHasErrors([
                'equipment_item_ids' => 'Le matériel DRN-01 ne peut pas être réservé seul. Fait partie du kit indivisible « Valise drone » — réservez le kit complet.',
            ]);
        $response = $this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00']));
        $this->assertNotContains($drone->id, array_column($response->json('equipment'), 'id'));
        $this->assertContains($case->id, array_column($response->json('kits'), 'id'));
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$case->id]]))
            ->assertSessionHasNoErrors();

        $this->assertNull(Reservation::query()->sole()->vehicle_id);
    }

    public function test_a_reservation_already_booking_a_member_alone_stays_editable(): void
    {
        // Booked alone before its kit became indivisible again (older data, or a restored indivisible kit).
        $case = Kit::factory()->for($this->station)->indivisible()->create(['name' => 'Valise drone']);
        $drone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'DRN-01']);
        $battery = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'BAT-01']);
        $case->equipmentItems()->attach([$drone->id, $battery->id]);
        $reservation = $this->reservation($this->crew, 'requested');
        $reservation->items()->create(['equipment_item_id' => $drone->id]);
        $loose = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-01']);

        $this->actingAs($this->crew)
            ->put(route('reservations.update', $reservation), $this->payload([
                'title' => 'Match de dimanche',
                'equipment_item_ids' => [$drone->id, $loose->id],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Match de dimanche', $reservation->fresh()?->title);
        $this->assertEqualsCanonicalizing([$drone->id, $loose->id], $reservation->items()->pluck('equipment_item_id')->all());

        // A new member picked on its own still has to come with its kit (the edit was approved at once).
        $this->actingAs($this->manager)
            ->put(route('reservations.update', $reservation), $this->payload([
                'equipment_item_ids' => [$drone->id, $loose->id, $battery->id],
            ]))
            ->assertSessionHasErrors([
                'equipment_item_ids' => 'Le matériel BAT-01 ne peut pas être réservé seul. Fait partie du kit indivisible « Valise drone » — réservez le kit complet.',
            ]);

        // Another reservation cannot take the same shortcut.
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$drone->id]]))
            ->assertSessionHasErrors('equipment_item_ids');
    }

    public function test_a_member_booked_through_its_indivisible_kit_cannot_be_kept_alone_on_edit(): void
    {
        $case = Kit::factory()->for($this->station)->indivisible()->create(['name' => 'Valise drone']);
        $drone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'DRN-01']);
        $battery = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'BAT-01']);
        $case->equipmentItems()->attach([$drone->id, $battery->id]);
        $reservation = $this->reservation($this->crew, 'requested');
        $reservation->items()->create(['equipment_item_id' => $drone->id, 'source_kit_id' => $case->id]);
        $reservation->items()->create(['equipment_item_id' => $battery->id, 'source_kit_id' => $case->id]);

        // Dropping the kit while keeping one of its members as an individual pick splits the indivisible kit.
        $this->actingAs($this->crew)
            ->put(route('reservations.update', $reservation), $this->payload([
                'equipment_item_ids' => [$drone->id],
            ]))
            ->assertSessionHasErrors([
                'equipment_item_ids' => 'Le matériel DRN-01 ne peut pas être réservé seul. Fait partie du kit indivisible « Valise drone » — réservez le kit complet.',
            ]);

        $this->assertEqualsCanonicalizing([$drone->id, $battery->id], $reservation->items()->pluck('equipment_item_id')->all());
    }

    public function test_equipment_can_travel_in_a_van_of_the_station_in_service(): void
    {
        $loose = EquipmentItem::factory()->for($this->station)->create();
        $archived = Vehicle::factory()->for($this->station)->archived()->create();
        $foreign = Vehicle::factory()->for($this->createStation())->create();

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$loose->id], 'vehicle_id' => $archived->id]))
            ->assertSessionHasErrors('vehicle_id');
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$loose->id], 'vehicle_id' => $foreign->id]))
            ->assertSessionHasErrors('vehicle_id');

        $this->actingAs($this->crew)
            ->get(route('reservations.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->has('vehicles', 1)
                ->where('vehicles.0.plate', 'VD 100')
                ->where('vehicles.0.kit_id', $this->van->kit_id));

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$loose->id], 'vehicle_id' => $this->van->id]))
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame($this->van->id, $reservation->vehicle_id);
        $this->assertSame([$loose->id], $reservation->items()->pluck('equipment_item_id')->all());

        $this->actingAs($this->manager)
            ->put(route('reservations.update', $reservation), $this->payload(['equipment_item_ids' => [$loose->id], 'vehicle_id' => '']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('reservations.show', $reservation));
        $this->assertNull($reservation->fresh()?->vehicle_id);
    }

    public function test_the_cart_scan_and_lookup_point_fitted_items_to_their_van(): void
    {
        $this->actingAs($this->crew)
            ->get(route('scan.equipment.show', $this->fitted))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('target.indivisible_kit.id', $this->van->kit_id)
                ->where('target.indivisible_kit.vehicle_plate', 'VD 100'));

        $this->actingAs($this->crew)
            ->getJson(route('checkouts.lookup', ['search' => 'CAM-VAN']))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.type', 'kit')
            ->assertJsonPath('results.0.id', $this->van->kit_id);

        $this->actingAs($this->crew)
            ->post(route('checkouts.cart.equipment.store', $this->fitted))
            ->assertRedirect(route('checkouts.create'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => "CAM-VAN fait partie de la dotation du véhicule VD 100 : le véhicule complet ({$this->van->kit?->asset_tag}) a été ajouté au panier de sortie."]);
        $this->assertSame([$this->van->kit_id], session('qr_checkout.cart.kit_ids'));
        $this->assertSame([], session('qr_checkout.cart.equipment_item_ids'));
    }

    public function test_the_chassis_of_an_archived_van_can_no_longer_be_booked_or_carted_alone(): void
    {
        $this->actingAs($this->manager)->delete(route('vehicles.destroy', $this->van))->assertSessionHasNoErrors();
        $chassisId = $this->van->equipment_item_id;

        $response = $this->actingAs($this->crew)
            ->getJson(route('reservations.availability', [
                'starts_at' => '2026-12-12 08:00',
                'ends_at' => '2026-12-12 18:00',
                'equipment_item_ids' => [$chassisId, $this->fitted->id],
            ]))
            ->assertOk();

        $equipmentIds = array_column($response->json('equipment'), 'id');
        $this->assertNotContains($chassisId, $equipmentIds);
        $this->assertContains($this->fitted->id, $equipmentIds);
        $this->assertSame([], $response->json('vehicles'));
        $this->assertSame('Véhicule VD 100 archivé.', collect($response->json('unavailable_equipment'))->firstWhere('id', $chassisId)['reason']);

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$chassisId]]))
            ->assertSessionHasErrors(['equipment_item_ids' => 'Le matériel VAN-01 ne peut pas être réservé pour cette période : véhicule VD 100 archivé.']);
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['equipment_item_ids' => [$this->fitted->id]]))
            ->assertSessionHasNoErrors();

        $item = collect(app(CheckoutCart::class)->snapshot(
            $this->station,
            ['station_id' => $this->station->id, 'equipment_item_ids' => [$chassisId], 'kit_ids' => []],
            now()->addDay(),
        )['items'])->sole();
        $this->assertFalse($item['available']);
        $this->assertSame('Le véhicule VD 100 est archivé.', $item['unavailable_reason']);

        $this->actingAs($this->manager)->post(route('vehicles.restore', $this->van))->assertSessionHasNoErrors();
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['title' => 'Après restauration', 'starts_at' => '2026-12-20 08:00', 'ends_at' => '2026-12-20 18:00', 'kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
    }

    public function test_the_cart_snapshot_keeps_indivisible_kits_whole(): void
    {
        $cart = app(CheckoutCart::class);
        $endsAt = now()->addDay();
        $direct = collect($cart->snapshot($this->station, ['station_id' => $this->station->id, 'equipment_item_ids' => [$this->fitted->id], 'kit_ids' => []], $endsAt)['items'])->sole();

        $this->assertFalse($direct['available']);
        $this->assertSame('Fait partie de la dotation du véhicule VD 100 — réservez le véhicule.', $direct['unavailable_reason']);

        // A fitted item still out with another crew keeps the whole van at the depot.
        $this->fitted->update(['custody_status' => 'checked_out']);
        $snapshot = $cart->snapshot($this->station, ['station_id' => $this->station->id, 'equipment_item_ids' => [], 'kit_ids' => [$this->van->kit_id]], $endsAt);

        $this->assertSame(0, $snapshot['available_count']);
        $chassis = collect($snapshot['items'])->firstWhere('id', $this->van->equipment_item_id);
        $this->assertSame('Kit indivisible incomplet : CAM-VAN est indisponible.', $chassis['unavailable_reason']);
        $this->assertSame([$this->van->kit_id], $cart->incompleteIndivisibleKitIds($snapshot, $this->station));
    }

    public function test_an_incomplete_van_is_left_out_of_a_qr_checkout(): void
    {
        $loose = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->garage->id]);
        // Still out with another crew (a fitted item in maintenance would only be left at the depot).
        $this->fitted->update(['custody_status' => 'checked_out']);
        $cart = ['station_id' => $this->station->id, 'equipment_item_ids' => [$loose->id], 'kit_ids' => [$this->van->kit_id]];
        $endsAt = now($this->station->timezone)->addDay()->format('Y-m-d H:i:s');
        $snapshot = app(CheckoutCart::class)->snapshot($this->station, $cart, Carbon::parse($endsAt, $this->station->timezone)->utc());

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), [
                'purpose' => 'Reportage',
                'destination' => 'Studio',
                'ends_at' => $endsAt,
                'responsible_user_id' => $this->crew->id,
                'manifest_fingerprint' => $snapshot['fingerprint'],
                'items' => [$loose->id => [
                    'equipment_item_id' => $loose->id,
                    'condition' => $loose->condition->value,
                    'condition_confirmed' => true,
                    'notes' => '',
                    'damage_acknowledged' => false,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame([$loose->id], $reservation->items()->pluck('equipment_item_id')->all());
        $this->assertNull($reservation->vehicle_id);
    }

    public function test_odometer_readings_are_optional_checked_and_update_the_van(): void
    {
        $reservation = $this->reservation($this->crew, 'approved', ['vehicle_id' => $this->van->id]);
        $chassisLine = $reservation->items()->create(['equipment_item_id' => $this->van->equipment_item_id, 'source_kit_id' => $this->van->kit_id]);
        $fittedLine = $reservation->items()->create(['equipment_item_id' => $this->fitted->id, 'source_kit_id' => $this->van->kit_id]);
        $lines = fn (array $chassis = [], array $fitted = []): array => ['items' => [
            ['reservation_item_id' => $chassisLine->id, 'condition' => 'good', 'notes' => 'OK', 'location_id' => $this->garage->id, ...$chassis],
            ['reservation_item_id' => $fittedLine->id, 'condition' => 'good', 'notes' => 'OK', 'location_id' => $this->garage->id, ...$fitted],
        ]];

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $lines(['odometer_km' => 49000]))
            ->assertSessionHasErrors(["items.{$chassisLine->id}.odometer_km" => 'Le kilométrage doit être supérieur ou égal au dernier relevé du véhicule VD 100 (50 000 km).']);
        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $lines(['odometer_km' => 'beaucoup']))
            ->assertSessionHasErrors('items.0.odometer_km');
        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $lines(['odometer_km' => 50100], ['odometer_km' => 12]))
            ->assertSessionHasNoErrors();

        $this->assertSame(50100, $this->van->fresh()?->odometer_km);
        $this->assertSame(50100, ConditionReport::query()->where('reservation_item_id', $chassisLine->id)->sole()->odometer_km);
        $this->assertNull(ConditionReport::query()->where('reservation_item_id', $fittedLine->id)->sole()->odometer_km);

        // The crew reports the return; the station inspects returns, so the van keeps its odometer for now.
        $this->actingAs($this->crew)->post(route('reservations.returns.store', $reservation), $lines(['odometer_km' => 50480]))
            ->assertSessionHasNoErrors();
        $this->assertSame(50100, $this->van->fresh()?->odometer_km);

        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.items.0.equipment_item.vehicle.plate', 'VD 100')
                ->where('reservation.condition_reports', fn ($reports) => collect($reports)->pluck('odometer_km')->filter()->sort()->values()->all() === [50100, 50480]));

        // Accepting without a new reading keeps the reported one.
        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
            'items' => [
                ['reservation_item_id' => $chassisLine->id, 'condition' => 'good', 'notes' => 'Inspecté', 'location_id' => $this->garage->id],
                ['reservation_item_id' => $fittedLine->id, 'condition' => 'good', 'notes' => 'Inspecté', 'location_id' => $this->garage->id],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(50480, $this->van->fresh()?->odometer_km);
    }

    public function test_a_van_is_handed_over_with_its_whole_loadout(): void
    {
        $reservation = $this->reservation($this->crew, 'approved', ['vehicle_id' => $this->van->id]);
        $lines = collect($this->van->kit?->equipmentItems)
            ->mapWithKeys(fn (EquipmentItem $item): array => [$item->id => $reservation->items()->create(['equipment_item_id' => $item->id, 'source_kit_id' => $this->van->kit_id])]);
        $chassisLine = $lines[$this->van->equipment_item_id];
        $fittedLine = $lines[$this->fitted->id];
        $otherLine = $lines->first(fn ($line): bool => ! in_array($line->id, [$chassisLine->id, $fittedLine->id], true));
        $otherTag = EquipmentItem::query()->findOrFail($otherLine->equipment_item_id)->asset_tag;
        $leftOut = collect(['CAM-VAN', $otherTag])->sort()->implode(', ');
        $handover = fn (array $lineIds, array $conditions = []): array => ['items' => array_map(fn (int $id): array => [
            'reservation_item_id' => $id,
            'condition' => $conditions[$id] ?? 'good',
            'notes' => 'OK',
        ], $lineIds)];

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $handover([$chassisLine->id]))
            ->assertSessionHasErrors(['items' => "La dotation du véhicule VD 100 se remet en entier : enregistrez aussi l’état de {$leftOut} (déclarez inutilisable ou manquant ce qui ne part pas)."]);
        $this->assertSame(['reserved'], $reservation->items()->distinct()->pluck('status')->map(fn ($status) => $status->value)->all());
        $this->assertSame(ReservationStatus::Approved, $reservation->fresh()?->status);

        // A fitted item that cannot leave is declared with the rest of the loadout and stays behind.
        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $handover(
            [$chassisLine->id, $fittedLine->id, $otherLine->id],
            [$fittedLine->id => 'missing'],
        ))->assertSessionHasNoErrors();

        $this->assertSame('issued', $chassisLine->fresh()?->status->value);
        $this->assertSame('issued', $otherLine->fresh()?->status->value);
        $this->assertSame('not_issued', $fittedLine->fresh()?->status->value);
        $this->assertSame(ReservationStatus::CheckedOut, $reservation->fresh()?->status);
    }

    public function test_a_van_comes_back_and_is_inspected_with_its_whole_loadout(): void
    {
        $reservation = $this->reservation($this->crew, 'checked_out', ['vehicle_id' => $this->van->id]);
        $lines = collect($this->van->kit?->equipmentItems)
            ->mapWithKeys(fn (EquipmentItem $item): array => [$item->id => $reservation->items()->create([
                'equipment_item_id' => $item->id,
                'source_kit_id' => $this->van->kit_id,
                'status' => 'issued',
                'issued_at' => now(),
            ])]);
        EquipmentItem::query()->whereIn('id', $lines->keys())->update(['custody_status' => 'checked_out']);
        $loose = EquipmentItem::factory()->for($this->station)->create(['custody_status' => 'checked_out']);
        $looseLine = $reservation->items()->create(['equipment_item_id' => $loose->id, 'status' => 'issued', 'issued_at' => now()]);
        $chassisLine = $lines[$this->van->equipment_item_id];
        $fittedLine = $lines[$this->fitted->id];
        $otherLine = $lines->first(fn ($line): bool => ! in_array($line->id, [$chassisLine->id, $fittedLine->id], true));
        $otherTag = EquipmentItem::query()->findOrFail($otherLine->equipment_item_id)->asset_tag;
        $leftOut = collect(['CAM-VAN', $otherTag])->sort()->implode(', ');
        $condition = fn (int $id): string => EquipmentItem::query()->findOrFail($reservation->items()->findOrFail($id)->equipment_item_id)->condition->value;
        $lineData = fn (array $lineIds, array $conditions = []): array => ['items' => array_map(fn (int $id): array => [
            'reservation_item_id' => $id,
            'condition' => $conditions[$id] ?? $condition($id),
            'notes' => 'Retour',
            'location_id' => ($conditions[$id] ?? null) === 'missing' ? null : $this->garage->id,
        ], $lineIds)];

        // The loose equipment of the booking still comes back on its own.
        $this->actingAs($this->crew)->post(route('reservations.returns.store', $reservation), $lineData([$looseLine->id]))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->crew)->post(route('reservations.returns.store', $reservation), $lineData([$chassisLine->id, $fittedLine->id]))
            ->assertSessionHasErrors(['items' => "La dotation du véhicule VD 100 se retourne en entier : enregistrez aussi l’état de {$otherTag} (déclarez manquant ce qui n’est pas revenu)."]);
        $this->assertSame('issued', $chassisLine->fresh()?->status->value);

        // A fitted item that did not come back is reported missing inside the same return.
        $this->actingAs($this->crew)->post(route('reservations.returns.store', $reservation), $lineData(
            [$chassisLine->id, $fittedLine->id, $otherLine->id],
            [$fittedLine->id => 'missing'],
        ))->assertSessionHasNoErrors();
        $this->assertSame(['return_reported'], $reservation->items()->whereKey($lines->pluck('id'))->distinct()->pluck('status')->map(fn ($status) => $status->value)->all());

        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), $lineData([$chassisLine->id]))
            ->assertSessionHasErrors(['items' => "Le retour de la dotation du véhicule VD 100 s’inspecte en entier : enregistrez aussi l’état de {$leftOut} (confirmez manquant ce qui n’est pas revenu)."]);
        $this->assertSame('return_reported', $chassisLine->fresh()?->status->value);

        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), $lineData(
            [$looseLine->id, $chassisLine->id, $fittedLine->id, $otherLine->id],
            [$fittedLine->id => 'missing'],
        ))->assertSessionHasNoErrors();

        $this->assertSame('returned', $chassisLine->fresh()?->status->value);
        $this->assertSame('returned', $otherLine->fresh()?->status->value);
        $this->assertSame('missing', $fittedLine->fresh()?->status->value);
    }

    public function test_loose_equipment_of_a_van_booking_can_still_be_handed_over_line_by_line(): void
    {
        $reservation = $this->reservation($this->crew, 'approved', ['vehicle_id' => $this->van->id]);
        $loose = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->garage->id]);
        $looseLine = $reservation->items()->create(['equipment_item_id' => $loose->id]);
        $reservation->items()->create(['equipment_item_id' => $this->van->equipment_item_id, 'source_kit_id' => $this->van->kit_id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), ['items' => [
            ['reservation_item_id' => $looseLine->id, 'condition' => $loose->condition->value, 'notes' => 'OK'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame('issued', $looseLine->fresh()?->status->value);
    }

    public function test_an_immediate_return_with_a_reading_updates_the_van(): void
    {
        $reservation = $this->reservation($this->manager, 'checked_out', ['vehicle_id' => $this->van->id]);
        $line = $reservation->items()->create(['equipment_item_id' => $this->van->equipment_item_id, 'status' => 'issued', 'issued_at' => now()]);
        $this->van->equipmentItem->update(['custody_status' => 'checked_out']);

        $this->actingAs($this->manager)->post(route('reservations.returns.store', $reservation), ['items' => [
            ['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Retour', 'location_id' => $this->garage->id, 'odometer_km' => 49999],
        ]])->assertSessionHasErrors(["items.{$line->id}.odometer_km"]);

        $this->actingAs($this->manager)->post(route('reservations.returns.store', $reservation), ['items' => [
            ['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Retour', 'location_id' => $this->garage->id, 'odometer_km' => 50210],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(50210, $this->van->fresh()?->odometer_km);
    }

    public function test_the_packing_page_doubles_as_the_van_loading_checklist(): void
    {
        $reservation = $this->reservation($this->manager, 'approved', ['vehicle_id' => $this->van->id, 'title' => 'Match']);
        $reservation->items()->create(['equipment_item_id' => $this->fitted->id, 'source_kit_id' => $this->van->kit_id]);

        $this->actingAs($this->manager)->get(route('reservations.packing.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Packing')
                ->where('reservation.vehicle.plate', 'VD 100')
                ->where('reservation.items.0.source_kit.id', $this->van->kit_id));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Match de samedi',
            'purpose' => 'Captation',
            'destination' => 'Stade',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $this->crew->id,
            'starts_at' => '2026-12-12 08:00',
            'ends_at' => '2026-12-12 18:00',
            'submit' => true,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(User $responsible, string $status, array $attributes = []): Reservation
    {
        /** @var CarbonInterface $startsAt */
        $startsAt = Carbon::parse('2026-12-12 08:00', 'Europe/Zurich')->utc();

        return Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $responsible->id,
            'responsible_user_id' => $responsible->id,
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(10),
            ...$attributes,
        ]);
    }
}
