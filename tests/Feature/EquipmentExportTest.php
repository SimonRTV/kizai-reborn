<?php

namespace Tests\Feature;

use App\Models\CsvImport;
use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentItemPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentExportTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
    }

    public function test_managers_export_the_filtered_catalogue_with_value_columns(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $location = Location::factory()->for($this->station)->create(['name' => 'Dépôt']);
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001', 'name' => 'Caméra FX9', 'manufacturer' => 'Sony', 'model' => 'FX9', 'serial_number' => 'SN-1',
            'acquired_on' => '2024-03-15', 'condition' => 'worn', 'custody_status' => 'checked_out',
            'equipment_category_id' => $category->id, 'current_location_id' => $location->id,
            'purchase_price_cents' => 950050, 'replacement_value_cents' => 1050000, 'warranty_until' => '2027-03-15',
            'supplier' => 'Visuals SA', 'invoice_reference' => 'F-42',
        ]);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-001', 'name' => '=FORMULE()']);
        EquipmentItem::factory()->for($this->station)->retired()->create(['asset_tag' => 'OLD-001']);
        EquipmentItem::factory()->for($this->createStation())->create(['asset_tag' => 'FOREIGN-001']);

        $rows = $this->csvRows($this->actingAs($this->manager)->get(route('equipment.export'))
            ->assertDownload('materiel.csv')
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->streamedContent());

        $this->assertSame([
            'Identifiant', 'Nom', 'Catégorie', 'Emplacement', 'Fabricant', 'Modèle', 'Numéro de série',
            'Date d’acquisition', 'État', 'Cycle de vie', 'Garde',
            'Prix d’achat', 'Valeur de remplacement', 'Fin de garantie', 'Fournisseur', 'Référence de facture',
        ], $rows[0]);
        $this->assertSame([
            'CAM-001', 'Caméra FX9', 'Caméras', 'Dépôt', 'Sony', 'FX9', 'SN-1',
            '2024-03-15', 'Usé mais utilisable', 'Actif', 'Sorti',
            '9500.50', '10500.00', '2027-03-15', 'Visuals SA', 'F-42',
        ], $rows[1]);
        $this->assertSame('MIC-001', $rows[2][0]);
        $this->assertSame("'=FORMULE()", $rows[2][1], 'Spreadsheet formulas are escaped.');
        $this->assertCount(3, $rows, 'Retired and foreign equipment is left out by default.');

        $filtered = $this->csvRows($this->get(route('equipment.export', ['search' => 'fx9']))->streamedContent());
        $this->assertSame(['CAM-001'], array_column(array_slice($filtered, 1), 0));

        $everything = $this->csvRows($this->get(route('equipment.export', ['lifecycle' => 'all']))->streamedContent());
        $this->assertSame(['CAM-001', 'MIC-001', 'OLD-001'], array_column(array_slice($everything, 1), 0));

        $this->from(route('equipment.index'))
            ->get(route('equipment.export', ['lifecycle' => 'exploded']))
            ->assertRedirect(route('equipment.index'))
            ->assertSessionHasErrors('lifecycle');
    }

    public function test_members_export_without_any_value_column(): void
    {
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001', 'purchase_price_cents' => 950050, 'replacement_value_cents' => 1050000,
            'warranty_until' => '2027-03-15', 'supplier' => 'Visuals SA', 'invoice_reference' => 'F-42',
        ]);
        $member = $this->createStationMember($this->station);

        $content = $this->actingAs($member)->get(route('equipment.export'))->assertDownload('materiel.csv')->streamedContent();
        $rows = $this->csvRows($content);

        $this->assertCount(11, $rows[0]);
        $this->assertSame('Garde', $rows[0][10]);
        $this->assertCount(11, $rows[1]);
        $this->assertStringNotContainsString('Visuals SA', $content);
        $this->assertStringNotContainsString('F-42', $content);
        $this->assertStringNotContainsString('9500.50', $content);
        $this->assertStringNotContainsString('Prix d’achat', $content);
    }

    public function test_the_export_requires_the_view_permission_and_an_active_station_and_is_throttled(): void
    {
        $member = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($member, EquipmentItemPolicy::VIEW);

        $this->actingAs($member)->get(route('equipment.export'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('equipment.export'))->assertRedirect(route('dashboard'));

        $middleware = Route::getRoutes()->getByName('equipment.export')?->gatherMiddleware() ?? [];
        $this->assertContains('throttle:10,1', $middleware);
        $this->assertContains('throttle:10,1', Route::getRoutes()->getByName('equipment.import-template')?->gatherMiddleware() ?? []);
    }

    public function test_an_export_can_be_imported_back_without_any_change(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001', 'equipment_category_id' => $category->id, 'condition' => 'damaged_usable',
            'purchase_price_cents' => 950050, 'warranty_until' => '2027-03-15', 'description' => 'Notes conservées',
        ]);
        $before = $equipment->fresh()?->getAttributes();

        $csv = $this->actingAs($this->manager)->get(route('equipment.export'))->streamedContent();
        $this->post(route('csv-imports.store', ['resource' => 'equipment']), [
            'file' => UploadedFile::fake()->createWithContent('materiel.csv', $csv),
            'delimiter' => ',',
        ])->assertSessionHasNoErrors();
        $batch = CsvImport::query()->sole();
        $this->patch(route('csv-imports.preview', ['resource' => 'equipment', 'csvImport' => $batch]), [
            'mapping' => $batch->mapping,
            'duplicate_mode' => 'update',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['create' => 0, 'update' => 1, 'skip' => 0, 'error' => 0], $batch->refresh()->preview['counts']);

        $this->post(route('csv-imports.commit', ['resource' => 'equipment', 'csvImport' => $batch]), [
            'preview_token' => $batch->preview_token,
        ])->assertSessionHasNoErrors();

        $after = $equipment->fresh()?->getAttributes();
        unset($before['updated_at'], $after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertSame('equipment.updated', LedgerEntry::query()->sole()->event_type->value);
    }

    /**
     * @return list<list<string|null>>
     */
    private function csvRows(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $rows = [];

        foreach (preg_split('/\r\n|\n/', trim($content)) ?: [] as $line) {
            $rows[] = str_getcsv($line, ',', '"', '');
        }

        return $rows;
    }
}
