<?php

namespace Tests\Feature;

use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class KitReservationSnapshotTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_kit_reservation_composition_is_snapshotted_when_kit_membership_changes(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $first = EquipmentItem::factory()->for($station)->create();
        $second = EquipmentItem::factory()->for($station)->create();
        $kit = Kit::factory()->for($station)->create(['asset_tag' => 'KIT-ENG']);
        $kit->equipmentItems()->attach($first);

        $this->actingAs($manager)->post(route('reservations.store'), [
            'title' => 'Field interview',
            'purpose' => 'Interview package',
            'destination' => 'City Hall',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $manager->id,
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
            'kit_ids' => [$kit->id],
            'submit' => true,
        ])->assertSessionHasNoErrors();

        $reservation = Reservation::query()->where('title', 'Field interview')->sole();
        $kit->equipmentItems()->sync([$second->id]);

        $this->assertSame([$first->id], $reservation->items()->pluck('equipment_item_id')->all());
        $this->assertSame($kit->name, $reservation->items()->firstOrFail()->source_kit_name);
        $this->assertSame($kit->id, $reservation->items()->firstOrFail()->source_kit_id);
        $this->assertSame('approved', $reservation->status->value);
    }

    public function test_archived_kits_and_foreign_equipment_cannot_be_reserved(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $archived = Kit::factory()->for($station)->create(['archived_at' => now()]);
        $archived->equipmentItems()->attach(EquipmentItem::factory()->for($station)->create());
        $payload = [
            'title' => 'Field interview',
            'purpose' => 'Interview package',
            'destination' => 'City Hall',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $manager->id,
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
        ];

        $this->actingAs($manager)
            ->post(route('reservations.store'), [...$payload, 'kit_ids' => [$archived->id]])
            ->assertSessionHasErrors(['kit_ids' => 'Un ou plusieurs kits ne sont pas disponibles dans cette station.']);

        $this->post(route('reservations.store'), [...$payload, 'equipment_item_ids' => [EquipmentItem::factory()->create()->id]])
            ->assertSessionHasErrors('equipment_item_ids.0');

        $this->post(route('reservations.store'), $payload)
            ->assertSessionHasErrors(['equipment_item_ids' => 'Sélectionnez au moins un matériel ou un kit.']);

        $this->assertTrue(Reservation::query()->doesntExist());
    }
}
