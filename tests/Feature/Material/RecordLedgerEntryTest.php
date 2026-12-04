<?php

namespace Tests\Feature\Material;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\LedgerEventType;
use App\Models\ConditionReport;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class RecordLedgerEntryTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->station = $this->createStation();
    }

    public function test_sequences_are_gapless_per_station_under_repeated_writes(): void
    {
        $other = $this->createStation();
        $recorder = app(RecordLedgerEntry::class);

        foreach (range(1, 5) as $index) {
            $recorder->handle($this->station, null, LedgerEventType::EquipmentUpdated, "Entrée {$index}");
            $recorder->handle($other, null, LedgerEventType::EquipmentUpdated, "Autre {$index}");
        }
        $recorder->handle($this->station, null, LedgerEventType::EquipmentUpdated, 'Entrée 6');

        $this->assertSame([1, 2, 3, 4, 5, 6], LedgerEntry::query()->where('station_id', $this->station->id)->orderBy('sequence')->pluck('sequence')->all());
        $this->assertSame([1, 2, 3, 4, 5], LedgerEntry::query()->where('station_id', $other->id)->orderBy('sequence')->pluck('sequence')->all());
        $this->assertSame(6, $this->station->fresh()?->ledger_sequence);
        $this->assertSame(5, $other->fresh()?->ledger_sequence);
    }

    public function test_actor_identity_survives_later_rename_and_membership_removal(): void
    {
        $borrower = $this->createStationMember($this->station, withTeamRole: false, userAttributes: ['name' => 'Alice Martin', 'email' => 'alice@example.com']);

        app(RecordLedgerEntry::class)->handle($this->station, $borrower, LedgerEventType::EquipmentUpdated, 'Identity snapshot');
        $this->station->users()->detach($borrower);
        $borrower->update(['name' => 'Renamed Person', 'email' => 'renamed@example.com']);

        $entry = LedgerEntry::query()->firstOrFail();
        $this->assertSame('Alice Martin', $entry->actor_name);
        $this->assertSame('alice@example.com', $entry->actor_email);
        $this->assertSame($borrower->id, $entry->actor_user_id);
    }

    public function test_entries_without_an_actor_are_attributed_to_the_system(): void
    {
        $entry = app(RecordLedgerEntry::class)->handle($this->station, null, LedgerEventType::Correction, 'Rappel automatique');

        $this->assertSame('Système', $entry->actor_name);
        $this->assertNull($entry->actor_email);
        $this->assertNull($entry->actor_user_id);
    }

    public function test_context_keys_and_item_states_are_persisted(): void
    {
        $actor = User::factory()->create();
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();
        $reservation = Reservation::factory()->for($this->station)->create();
        $report = ConditionReport::factory()->create(['station_id' => $this->station->id, 'reservation_id' => $reservation->id, 'equipment_item_id' => $equipment->id]);
        $recorder = app(RecordLedgerEntry::class);
        $original = $recorder->handle($this->station, $actor, LedgerEventType::EquipmentCheckedOut, 'Sortie');
        $occurredAt = CarbonImmutable::parse('2026-11-03 08:15:00');

        $entry = $recorder->handle($this->station, $actor, LedgerEventType::Correction, 'Correction de la sortie', [
            ['equipment_item_id' => $equipment->id, 'before' => ['custody_status' => 'available'], 'after' => ['custody_status' => 'checked_out']],
        ], [
            'reservation_id' => $reservation->id,
            'kit_id' => $kit->id,
            'condition_report_id' => $report->id,
            'corrects_entry_id' => $original->id,
            'payload' => ['reason' => 'Erreur de saisie'],
            'occurred_at' => $occurredAt,
        ]);

        $entry = $entry->fresh(['items']);
        $this->assertNotNull($entry);
        $this->assertSame(LedgerEventType::Correction, $entry->event_type);
        $this->assertSame($reservation->id, $entry->reservation_id);
        $this->assertSame($kit->id, $entry->kit_id);
        $this->assertSame($report->id, $entry->condition_report_id);
        $this->assertSame($original->id, $entry->corrects_entry_id);
        $this->assertSame(['reason' => 'Erreur de saisie'], $entry->payload);
        $this->assertTrue($entry->occurred_at->equalTo($occurredAt));
        $this->assertCount(1, $entry->items);
        $this->assertSame($equipment->id, $entry->items[0]->equipment_item_id);
        $this->assertSame(['custody_status' => 'available'], $entry->items[0]->before_state);
        $this->assertSame(['custody_status' => 'checked_out'], $entry->items[0]->after_state);
    }

    public function test_a_failed_surrounding_transaction_rolls_back_the_sequence(): void
    {
        try {
            DB::transaction(function (): void {
                app(RecordLedgerEntry::class)->handle($this->station, null, LedgerEventType::EquipmentUpdated, 'Annulée');

                throw new RuntimeException('Rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->station->fresh()?->ledger_sequence);
        $this->assertSame(0, LedgerEntry::query()->count());

        $entry = app(RecordLedgerEntry::class)->handle($this->station, null, LedgerEventType::EquipmentUpdated, 'Première');
        $this->assertSame(1, $entry->sequence);
    }
}
