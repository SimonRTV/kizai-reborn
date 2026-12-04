<?php

namespace Tests\Feature;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentLedgerTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->location = Location::factory()->for($this->station)->create(['name' => 'Main cage']);
    }

    public function test_ledger_corrections_append_a_new_entry_and_leave_the_original_untouched(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']);
        $created = $this->record($equipment, LedgerEventType::EquipmentCreated, 'Matériel CAM-001 créé', null, ['condition' => 'good']);
        $this->record($equipment, LedgerEventType::EquipmentUpdated, 'Matériel CAM-001 modifié', ['condition' => 'good'], ['condition' => 'worn']);

        $entries = LedgerEntry::query()->orderBy('sequence')->get();
        $this->assertSame([1, 2], $entries->pluck('sequence')->all());
        $originalSummary = $created->summary;

        try {
            $created->update(['summary' => 'rewritten']);
            $this->fail('Ledger entries must be immutable.');
        } catch (LogicException) {
        }

        $this->actingAs($this->manager)
            ->post(route('ledger.corrections.store', $created), ['reason' => 'Asset tag was transcribed from the intake sheet.'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Correction ajoutée au registre.']);

        $correction = LedgerEntry::query()->where('event_type', LedgerEventType::Correction)->firstOrFail();
        $this->assertSame(3, $correction->sequence);
        $this->assertSame($created->id, $correction->corrects_entry_id);
        $this->assertSame('Correction de l’écriture de registre nº 1', $correction->summary);
        $this->assertSame(['reason' => 'Asset tag was transcribed from the intake sheet.'], $correction->payload);
        $this->assertSame([$equipment->id], $correction->items->pluck('equipment_item_id')->all());
        $this->assertSame($originalSummary, $created->fresh()?->summary);
    }

    public function test_the_ledger_timeline_lists_and_filters_entries_in_the_station_timezone(): void
    {
        $this->station->update(['timezone' => 'Europe/Zurich']);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-TL']);
        $this->record($equipment, LedgerEventType::EquipmentCreated, 'Matériel CAM-TL créé', null, ['condition' => 'good'], '2026-03-01 23:30:00');
        $this->record($equipment, LedgerEventType::EquipmentUpdated, 'Matériel CAM-TL modifié', ['condition' => 'good'], ['condition' => 'worn'], '2026-03-03 10:00:00');
        $foreign = $this->createStation();
        app(RecordLedgerEntry::class)->handle($foreign, null, LedgerEventType::EquipmentCreated, 'Autre station');

        $this->actingAs($this->manager)
            ->get(route('ledger.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ledger/Index')
                ->has('entries.data', 2)
                ->where('entries.data.0.sequence', 2)
                ->where('entries.data.0.items.0.equipment_item.asset_tag', 'CAM-TL')
                ->where('entries.total', 2)
                ->has('eventTypes', count(LedgerEventType::cases()))
                ->where('eventTypes.0', ['value' => 'equipment.created', 'label' => 'Création du matériel'])
                ->where('canCorrect', true)
                ->where('canExport', true));

        $this->get(route('ledger.index', ['from' => '2026-03-02', 'to' => '2026-03-02']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.sequence', 1)
                ->where('filters', ['from' => '2026-03-02', 'to' => '2026-03-02']));

        $this->get(route('ledger.index', ['event_type' => 'equipment.updated', 'search' => 'modifié']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 1)->where('entries.data.0.sequence', 2));
    }

    public function test_the_ledger_timeline_query_count_does_not_grow_with_the_number_of_entries(): void
    {
        $kit = Kit::factory()->for($this->station)->create();
        $recordEntries = function (int $count) use ($kit): void {
            foreach (range(1, $count) as $index) {
                $equipment = EquipmentItem::factory()->for($this->station)->create();
                app(RecordLedgerEntry::class)->handle($this->station, $this->manager, LedgerEventType::KitUpdated, "Entrée {$index}", [
                    ['equipment_item_id' => $equipment->id, 'before' => null, 'after' => ['condition' => 'good']],
                ], ['kit_id' => $kit->id]);
            }
        };

        $recordEntries(2);
        $this->actingAs($this->manager);
        $this->get(route('ledger.index'))->assertOk();
        DB::enableQueryLog();
        $this->get(route('ledger.index'))->assertOk();
        $fewEntriesQueries = count(DB::getQueryLog());

        $recordEntries(6);
        DB::flushQueryLog();
        $this->get(route('ledger.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 8));

        $this->assertSame($fewEntriesQueries, count(DB::getQueryLog()));
    }

    public function test_invalid_ledger_filters_are_rejected_without_a_server_error(): void
    {
        $this->actingAs($this->manager)
            ->get(route('ledger.index', ['from' => 'not-a-date', 'event_type' => 'unknown']))
            ->assertRedirect(route('ledger.index'))
            ->assertSessionHasErrors(['from', 'event_type']);

        $this->get(route('ledger.export', ['from' => '2026-03-05', 'to' => '2026-03-01']))
            ->assertRedirect(route('ledger.index'))
            ->assertSessionHasErrors('to');
    }

    public function test_station_and_equipment_csv_exports_preserve_ledger_sequence_order(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-201']);
        $second = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-202']);
        $this->record($first, LedgerEventType::EquipmentCreated, 'Matériel CAM-201 créé', null, ['condition' => 'good']);
        $this->record($second, LedgerEventType::EquipmentCreated, 'Matériel CAM-202 créé', null, ['condition' => 'good']);
        app(RecordLedgerEntry::class)->handle($this->station, $this->manager, LedgerEventType::EquipmentCheckedOut, 'Matériel remis pour Tournage', [
            ['equipment_item_id' => $first->id, 'before' => ['custody_status' => 'available'], 'after' => ['custody_status' => 'checked_out']],
            ['equipment_item_id' => $second->id, 'before' => ['custody_status' => 'available'], 'after' => ['custody_status' => 'checked_out']],
        ]);

        $stationExport = $this->actingAs($this->manager)->get(route('ledger.export', [
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ]));
        $stationExport->assertOk()->assertDownload("{$this->station->slug}-equipment-ledger.csv");
        $rows = $this->csvRows($stationExport->streamedContent());

        $this->assertSame(['Séquence', 'Date', 'Événement', 'Auteur', 'Résumé', 'Matériel', 'Avant', 'Après', 'Correction de'], $rows[0]);
        $this->assertSame(['1', '2', '3', '3'], array_column(array_slice($rows, 1), 0));
        $this->assertSame(['CAM-201', 'CAM-202', 'CAM-201', 'CAM-202'], array_column(array_slice($rows, 1), 5));
        $this->assertSame('{"custody_status":"checked_out"}', $rows[3][7]);

        $equipmentExport = $this->get(route('equipment.ledger.export', $first));
        $equipmentExport->assertOk()->assertDownload('CAM-201-ledger.csv');
        $content = $equipmentExport->streamedContent();

        $this->assertStringContainsString('CAM-201', $content);
        $this->assertStringNotContainsString('CAM-202', $content);
        $this->assertCount(3, $this->csvRows($content));
    }

    public function test_ledger_csv_neutralizes_spreadsheet_formulas_from_user_controlled_fields(): void
    {
        $this->manager->update(['name' => '=2+3']);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => '+SUM(1,1)']);
        $this->record($equipment, LedgerEventType::EquipmentCreated, '@Matériel créé', null, ['condition' => 'good']);

        $response = $this->actingAs($this->manager)->get(route('ledger.export'));
        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $entry = $this->csvRows($content)[1];

        $this->assertStringStartsWith("'=2+3", $entry[3]);
        $this->assertSame("'@Matériel créé", $entry[4]);
        $this->assertSame("'+SUM(1,1)", $entry[5]);
    }

    public function test_ledger_screens_render_audit_data_with_the_shared_styled_comparison_component(): void
    {
        $ledgerPage = (string) file_get_contents(resource_path('js/pages/ledger/Index.vue'));
        $equipmentPanel = (string) file_get_contents(resource_path('js/components/ledger/EquipmentLedgerPanel.vue'));
        $timelineEntry = (string) file_get_contents(resource_path('js/components/ledger/LedgerTimelineEntry.vue'));
        $renderer = (string) file_get_contents(resource_path('js/components/material/LedgerStateDetails.vue'));

        foreach ([$ledgerPage, $equipmentPanel] as $screen) {
            $this->assertStringContainsString('<LedgerTimelineEntry', $screen);
            $this->assertStringNotContainsString('JSON.stringify', $screen);
        }

        $this->assertStringContainsString('<LedgerStateDetails', $timelineEntry);
        $this->assertStringNotContainsString('JSON.stringify', $timelineEntry);
        $this->assertStringContainsString('Comparaison des états', $renderer);
        $this->assertStringContainsString('Détails de l’événement', $renderer);
        $this->assertStringContainsString('LedgerValue', $renderer);
    }

    public function test_ledger_values_are_formatted_in_the_station_timezone(): void
    {
        $value = (string) file_get_contents(resource_path('js/components/material/LedgerValue.vue'));
        $renderer = (string) file_get_contents(resource_path('js/components/material/LedgerStateDetails.vue'));
        $timelineEntry = (string) file_get_contents(resource_path('js/components/ledger/LedgerTimelineEntry.vue'));

        $this->assertStringContainsString('timeZone: props.timezone', $value);
        $this->assertSame(substr_count($value, '<LedgerValue'), substr_count($value, ':timezone="timezone"'));
        $this->assertSame(substr_count($renderer, '<LedgerValue'), substr_count($renderer, ':timezone="timezone"'));
        $this->assertSame(substr_count($timelineEntry, '<LedgerStateDetails'), substr_count($timelineEntry, ':timezone="timezone"'));
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function record(EquipmentItem $equipment, LedgerEventType $type, string $summary, ?array $before, ?array $after, ?string $occurredAt = null): LedgerEntry
    {
        return app(RecordLedgerEntry::class)->handle(
            $this->station,
            $this->manager,
            $type,
            $summary,
            [['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $after]],
            $occurredAt === null ? [] : ['occurred_at' => $occurredAt],
        );
    }

    /**
     * @return list<list<string|null>>
     */
    private function csvRows(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        return collect(preg_split('/\r\n|\r|\n/', trim($content)) ?: [])
            ->map(fn (string $row): array => str_getcsv($row, ',', '"', ''))
            ->values()
            ->all();
    }
}
