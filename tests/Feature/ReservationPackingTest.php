<?php

namespace Tests\Feature;

use App\Actions\Reservations\PrepareReservationItems;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationPackingTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'status' => 'approved',
        ]);
    }

    public function test_an_authorized_handoff_can_prepare_reserved_equipment_by_asset_tag(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-PACK-01']);
        $reservationItem = $this->reservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)
            ->get(route('reservations.packing.show', $this->reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Packing')
                ->where('reservation.id', $this->reservation->id)
                ->has('reservation.items', 1)
                ->where('timezone', $this->station->timezone));

        $this->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => ' CAM-PACK-01 '])
            ->assertOk()
            ->assertJsonPath('prepared_count', 1)
            ->assertJsonPath('remaining_count', 0)
            ->assertJsonPath('items.0.id', $reservationItem->id)
            ->assertJsonPath('items.0.prepared_by.id', $this->manager->id);

        $this->assertSame($this->manager->id, $reservationItem->fresh()?->prepared_by_id);
        $this->assertNotNull($reservationItem->fresh()?->prepared_at);
        $this->assertSame(1, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationPreparationUpdated)->count());

        $this->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => 'CAM-PACK-01'])
            ->assertOk();
        $this->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => ''])
            ->assertJsonValidationErrors(['code' => 'Le champ code scanné est obligatoire.']);

        $this->assertSame(1, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationPreparationUpdated)->count());
    }

    public function test_a_kit_scan_prepares_its_full_reservation_snapshot_and_reset_is_ledgered(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create();
        $second = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-PACK']);
        $kit->equipmentItems()->attach([$first->id, $second->id]);
        $this->reservation->items()->createMany([
            ['equipment_item_id' => $first->id, 'source_kit_id' => $kit->id, 'source_kit_name' => $kit->name],
            ['equipment_item_id' => $second->id, 'source_kit_id' => $kit->id, 'source_kit_name' => $kit->name],
        ]);

        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $this->reservation), [
                'code' => route('scan.kits.show', $kit),
            ])
            ->assertOk()
            ->assertJsonPath('prepared_count', 2);

        $this->assertSame(2, $this->reservation->items()->whereNotNull('prepared_at')->count());

        $this->delete(route('reservations.packing.destroy', $this->reservation))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $this->reservation->items()->whereNotNull('prepared_at')->count());
        $this->assertSame(2, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationPreparationUpdated)->count());

        $this->delete(route('reservations.packing.destroy', $this->reservation))
            ->assertSessionHasErrors(['reservation' => 'Aucun élément préparé à réinitialiser.']);
    }

    public function test_packing_rejects_unexpected_equipment_and_unauthorized_station_members(): void
    {
        $expected = EquipmentItem::factory()->for($this->station)->create();
        $unexpected = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'UNEXPECTED']);
        $this->reservation->items()->create(['equipment_item_id' => $expected->id]);

        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => $unexpected->asset_tag])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'code' => "UNEXPECTED · {$unexpected->name} ne correspond pas entièrement au matériel restant à préparer.",
            ]);

        $this->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => 'NOPE'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'Le code « NOPE » ne correspond à aucun matériel ou kit actif de cette station.']);

        $member = $this->createStationMember($this->station);

        $this->actingAs($member)
            ->get(route('reservations.packing.show', $this->reservation))
            ->assertForbidden();
        $this->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => $expected->asset_tag])
            ->assertForbidden();
    }

    public function test_equipment_that_is_no_longer_available_cannot_be_prepared(): void
    {
        $stillOut = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'CAM-OUT']);
        $onTheBench = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'CAM-BENCH']);
        $outLine = $this->reservation->items()->create(['equipment_item_id' => $stillOut->id]);
        $this->reservation->items()->create(['equipment_item_id' => $onTheBench->id]);

        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => 'CAM-OUT'])
            ->assertJsonValidationErrors(['code' => 'Le matériel CAM-OUT est déjà sorti : enregistrez d’abord son retour.']);
        $this->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => 'CAM-BENCH'])
            ->assertJsonValidationErrors(['code' => 'Le matériel CAM-BENCH est en maintenance : il doit être remis en service avant de sortir.']);

        $this->assertNull($outLine->fresh()?->prepared_at);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_the_preparation_action_refuses_reservations_that_are_not_approved(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-CLOSED']);
        $this->reservation->items()->create(['equipment_item_id' => $equipment->id]);
        $this->reservation->update(['status' => 'cancelled']);

        // The route is already closed by the policy; the action keeps its own guard for other callers.
        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $this->reservation), ['code' => 'CAM-CLOSED'])
            ->assertForbidden();

        try {
            app(PrepareReservationItems::class)->handle($this->reservation, $this->manager, 'CAM-CLOSED');
            $this->fail('A cancelled reservation must not be prepared.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['reservation' => ['Seules les réservations approuvées peuvent être préparées.']],
                $exception->errors(),
            );
        }
    }

    public function test_only_approved_reservations_can_be_packed_and_foreign_ones_are_not_found(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $requested = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'status' => 'requested',
        ]);
        $requested->items()->create(['equipment_item_id' => $equipment->id]);
        $foreign = Reservation::factory()->create(['status' => 'approved']);

        $this->actingAs($this->manager)
            ->get(route('reservations.packing.show', $requested))
            ->assertForbidden();
        $this->get(route('reservations.packing.show', $foreign))->assertNotFound();
        $this->postJson(route('reservations.packing.scans.store', $foreign), ['code' => 'X'])->assertNotFound();
    }
}
