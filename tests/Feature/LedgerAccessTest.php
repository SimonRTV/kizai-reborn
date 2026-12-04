<?php

namespace Tests\Feature;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Station;
use App\Policies\LedgerEntryPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class LedgerAccessTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
    }

    public function test_members_cannot_open_ledger_surfaces_even_with_the_ledger_permission(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $entry = $this->entry();

        $this->assertTrue($member->can(LedgerEntryPolicy::VIEW));

        $this->actingAs($member)->get(route('ledger.index'))->assertForbidden();
        $this->get(route('ledger.export'))->assertForbidden();
        $this->get(route('equipment.ledger.export', $equipment))->assertForbidden();
        $this->post(route('ledger.corrections.store', $entry), ['reason' => 'Erreur'])->assertForbidden();
    }

    public function test_managers_without_the_ledger_view_permission_are_forbidden(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($manager, LedgerEntryPolicy::VIEW);

        $this->actingAs($manager)->get(route('ledger.index'))->assertForbidden();
        $this->get(route('ledger.export'))->assertForbidden();
    }

    public function test_managers_without_the_export_permission_can_read_but_not_export(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($manager, LedgerEntryPolicy::EXPORT);

        $this->actingAs($manager)->get(route('ledger.index'))->assertOk();
        $this->get(route('ledger.export'))->assertForbidden();
        $this->get(route('equipment.ledger.export', $equipment))->assertForbidden();
    }

    public function test_managers_without_the_correct_permission_cannot_add_corrections(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $entry = $this->entry();
        $this->revokeMaterialPermission($manager, LedgerEntryPolicy::CORRECT);

        $this->actingAs($manager)
            ->post(route('ledger.corrections.store', $entry), ['reason' => 'Erreur de saisie'])
            ->assertForbidden();
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_other_station_ledger_records_are_not_found(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $foreignStation = $this->createStation();
        $foreignEntry = app(RecordLedgerEntry::class)->handle($foreignStation, null, LedgerEventType::EquipmentCreated, 'Autre station');
        $foreignEquipment = EquipmentItem::factory()->for($foreignStation)->create();

        $this->actingAs($manager)
            ->post(route('ledger.corrections.store', $foreignEntry), ['reason' => 'Erreur'])
            ->assertNotFound();
        $this->get(route('equipment.ledger.export', $foreignEquipment))->assertNotFound();
    }

    public function test_a_correction_cannot_itself_be_corrected(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $entry = $this->entry();

        $this->actingAs($manager)
            ->post(route('ledger.corrections.store', $entry), ['reason' => 'Première correction'])
            ->assertSessionHasNoErrors();
        $correction = LedgerEntry::query()->where('event_type', LedgerEventType::Correction)->sole();

        $this->post(route('ledger.corrections.store', $correction), ['reason' => 'Correction de la correction'])
            ->assertSessionHasErrors(['reason' => 'Une correction du registre ne peut pas être corrigée à son tour.']);
        $this->post(route('ledger.corrections.store', $entry), [])
            ->assertSessionHasErrors('reason');

        $this->assertSame(2, LedgerEntry::query()->count());
    }

    private function entry(): LedgerEntry
    {
        return app(RecordLedgerEntry::class)->handle($this->station, null, LedgerEventType::EquipmentCreated, 'Matériel créé');
    }
}
