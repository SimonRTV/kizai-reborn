<?php

namespace Tests\Feature;

use App\Models\CsvImport;
use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentCategoryPolicy;
use App\Policies\EquipmentItemPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentImportTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    /** @var list<string> */
    private array $knownBatchIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $this->manager = $this->createStationMember($this->station, 'manager');
    }

    public function test_managers_open_the_equipment_import_and_download_its_template(): void
    {
        $this->actingAs($this->manager)->get($this->url('create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('imports/Import')
                ->where('resource', 'equipment')
                ->where('label', 'Matériel')
                ->where('returnUrl', route('equipment.index'))
                ->where('templateUrl', route('equipment.import-template'))
                ->where('canUpdate', true)
                ->where('fields.0', ['key' => 'asset_tag', 'label' => 'Identifiant', 'required' => true])
                ->where('fields.1', ['key' => 'name', 'label' => 'Nom', 'required' => true])
                ->has('fields', 15));

        $template = $this->get(route('equipment.import-template'))
            ->assertDownload('modele-import-materiel.csv')
            ->streamedContent();

        $this->assertStringContainsString('Identifiant,Nom,Catégorie,Emplacement,Fabricant,Modèle', $template);
        $this->assertStringContainsString('Prix d’achat', $template);
        $this->assertStringContainsString('CAM-001', $template);

        // The template itself can be loaded back: every column is recognised by its header.
        $batch = $this->upload($template, ',');
        $this->assertNotContains(null, $batch->mapping);
    }

    public function test_an_import_creates_equipment_with_categories_locations_and_ledger_entries(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $csv = "Identifiant;Nom;Catégorie;Emplacement;Fabricant;Modèle;Numéro de série;Date d’acquisition;État;Description;Prix d’achat;Valeur de remplacement;Fin de garantie;Fournisseur;Référence de facture\n"
            ."CAM-001;Caméra FX9;caméras;Dépôt;Sony;FX9;SN-1;15.03.2024;Usé mais utilisable;Boîtier nu;9'500.50;10500;2027-03-15;Visuals SA;F-42\n"
            ."MIC-001;Micro HF;Audio;Dépôt;;;;;;;;;;;\n";

        $batch = $this->actingAs($this->manager)->upload($csv);
        $this->preview($batch, $batch->mapping);

        $this->assertSame(['create' => 2, 'update' => 0, 'skip' => 0, 'error' => 0], $batch->preview['counts']);
        $this->assertSame(['CAM-001', 'Caméra FX9', 'Caméras', 'Dépôt (nouveau)', 'Usé mais utilisable'], $batch->preview['rows'][0]['cells']);
        $this->assertSame(['MIC-001', 'Micro HF', 'Audio (nouvelle)', 'Dépôt (nouveau)', 'Bon'], $batch->preview['rows'][1]['cells']);
        $this->assertDatabaseCount('equipment_items', 0);
        $this->assertDatabaseMissing('locations', ['name' => 'Dépôt']);

        $this->confirm($batch)->assertRedirect()->assertSessionHasNoErrors();

        $camera = EquipmentItem::query()->where('asset_tag', 'CAM-001')->sole();
        $location = Location::query()->where('station_id', $this->station->id)->where('name', 'Dépôt')->sole();
        $audio = EquipmentCategory::query()->where('station_id', $this->station->id)->where('name', 'Audio')->sole();

        $this->assertSame($this->station->id, $camera->station_id);
        $this->assertSame('Caméra FX9', $camera->name);
        $this->assertSame($category->id, $camera->equipment_category_id);
        $this->assertSame($location->id, $camera->current_location_id);
        $this->assertSame('storage', $location->type->value);
        $this->assertSame('Sony', $camera->manufacturer);
        $this->assertSame('SN-1', $camera->serial_number);
        $this->assertSame('2024-03-15', $camera->acquired_on?->toDateString());
        $this->assertSame('worn', $camera->condition->value);
        $this->assertSame('active', $camera->lifecycle_status->value);
        $this->assertSame('available', $camera->custody_status->value);
        $this->assertSame(950050, $camera->purchase_price_cents);
        $this->assertSame(1050000, $camera->replacement_value_cents);
        $this->assertSame('2027-03-15', $camera->warranty_until?->toDateString());
        $this->assertSame('Visuals SA', $camera->supplier);
        $this->assertSame('F-42', $camera->invoice_reference);

        $microphone = EquipmentItem::query()->where('asset_tag', 'MIC-001')->sole();
        $this->assertSame($audio->id, $microphone->equipment_category_id);
        $this->assertSame('good', $microphone->condition->value);
        $this->assertNull($microphone->manufacturer);
        $this->assertNull($microphone->purchase_price_cents);

        $entries = LedgerEntry::query()->orderBy('sequence')->get();
        $this->assertSame(['equipment.created', 'equipment.created'], $entries->map(fn (LedgerEntry $entry): string => $entry->event_type->value)->all());
        $this->assertSame($this->manager->name, $entries[0]->actor_name);
        $this->assertSame('CAM-001', $entries[0]->items->sole()->after_state['asset_tag']);
        $this->assertSame(950050, $entries[0]->items->sole()->after_state['purchase_price_cents']);

        // Confirming twice imports nothing more.
        $this->confirm($batch)->assertRedirect();
        $this->assertDatabaseCount('equipment_items', 2);
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_existing_asset_tags_are_skipped_or_updated_and_unmapped_columns_are_kept(): void
    {
        $location = Location::factory()->for($this->station)->create(['name' => 'Régie']);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001', 'name' => 'Ancien nom', 'manufacturer' => 'Sony', 'serial_number' => 'SN-KEEP',
            'current_location_id' => $location->id, 'purchase_price_cents' => 120000, 'condition' => 'worn',
        ]);
        $csv = "asset_tag;name;manufacturer\nCAM-001;Nouveau nom;\n";

        $batch = $this->actingAs($this->manager)->upload($csv);
        $this->preview($batch, $batch->mapping);
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 1, 'error' => 0], $batch->preview['counts']);
        $this->confirm($batch)->assertRedirect();
        $this->assertSame('Ancien nom', $equipment->refresh()->name);
        $this->assertSame(0, LedgerEntry::query()->count());

        $batch = $this->upload($csv);
        $this->preview($batch, $batch->mapping, 'update');
        $this->assertSame(['create' => 0, 'update' => 1, 'skip' => 0, 'error' => 0], $batch->preview['counts']);
        $this->confirm($batch)->assertRedirect()->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertSame('Nouveau nom', $equipment->name);
        $this->assertNull($equipment->manufacturer, 'An empty mapped cell clears the value.');
        $this->assertSame('SN-KEEP', $equipment->serial_number);
        $this->assertSame($location->id, $equipment->current_location_id);
        $this->assertSame(120000, $equipment->purchase_price_cents);
        $this->assertSame('worn', $equipment->condition->value);

        $entry = LedgerEntry::query()->sole();
        $this->assertSame('equipment.updated', $entry->event_type->value);
        $this->assertSame('Ancien nom', $entry->items->sole()->before_state['name']);
        $this->assertSame('Nouveau nom', $entry->items->sole()->after_state['name']);
    }

    public function test_asset_tags_match_existing_equipment_and_other_rows_regardless_of_case(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001', 'name' => 'Ancien nom']);
        $csv = "asset_tag;name\ncam-001;Nouveau nom\nTRI-001;Trépied\ntri-001;Trépied en double\n";

        $batch = $this->actingAs($this->manager)->upload($csv);
        $this->preview($batch, $batch->mapping, 'update');

        $rows = collect($batch->preview['rows'])->keyBy('number');
        $this->assertSame(['create' => 1, 'update' => 1, 'skip' => 0, 'error' => 1], $batch->preview['counts']);
        $this->assertSame([], $rows[2]['errors']);
        $this->assertStringContainsString('Identifiant répété dans le fichier (ligne 3)', implode(' ', $rows[4]['errors']));

        $batch = $this->upload("asset_tag;name\ncam-001;Nouveau nom\n");
        $this->preview($batch, $batch->mapping, 'update');
        $this->confirm($batch)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, EquipmentItem::query()->count());
        $this->assertSame('Nouveau nom', $equipment->refresh()->name);
        $this->assertSame('CAM-001', $equipment->asset_tag, 'The stored spelling of the tag is kept.');
    }

    public function test_rows_with_errors_are_reported_in_french_and_block_the_whole_import(): void
    {
        Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-001']);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'OLD-001', 'condition' => 'good']);
        $csv = "Identifiant;Nom;État;Date d’acquisition;Prix d’achat\n"
            ."OK-001;Trépied;Bon;2024-01-01;100\n"
            .";Sans identifiant;Bon;;\n"
            ."KIT-001;Collision;Bon;;\n"
            ."BAD-001;Mauvais état;Explosé;;\n"
            ."BAD-002;Mauvaise date;Bon;31/02/2024;\n"
            ."BAD-003;Mauvais prix;Bon;;cher\n"
            ."BAD-004;Futur;Bon;2999-01-01;\n"
            ."OLD-001;Cassé;Inutilisable;;\n"
            ."OK-001;Doublon;Bon;;\n";

        $batch = $this->actingAs($this->manager)->upload($csv);
        $this->preview($batch, $batch->mapping, 'update');

        $rows = collect($batch->preview['rows'])->keyBy('number');
        $this->assertSame(1, $batch->preview['counts']['create']);
        $this->assertSame(8, $batch->preview['counts']['error']);
        $this->assertSame([], $rows[2]['errors']);
        $this->assertStringContainsString('identifiant', implode(' ', $rows[3]['errors']));
        $this->assertContains('Cet identifiant est déjà utilisé par un kit de la station.', $rows[4]['errors']);
        $this->assertContains('État invalide : utilisez Bon, Usé mais utilisable ou Endommagé mais utilisable.', $rows[5]['errors']);
        $this->assertContains('Date d’acquisition invalide : utilisez AAAA-MM-JJ ou JJ.MM.AAAA.', $rows[6]['errors']);
        $this->assertStringContainsString('prix d’achat', implode(' ', $rows[7]['errors']));
        $this->assertStringContainsString('date d’acquisition', implode(' ', $rows[8]['errors']));
        $this->assertContains('Choisissez un état utilisable. Un matériel inutilisable ou manquant se déclare en signalant un problème.', $rows[9]['errors']);
        $this->assertStringContainsString('Identifiant répété dans le fichier', implode(' ', $rows[10]['errors']));

        $this->confirm($batch)->assertSessionHasErrors('preview_token');
        $this->assertDatabaseMissing('equipment_items', ['asset_tag' => 'OK-001']);
        $this->assertSame(0, LedgerEntry::query()->count());

        $this->get($this->url('errors', $batch))->assertDownload('erreurs-import-equipment.csv');
    }

    public function test_an_import_never_touches_another_station(): void
    {
        $otherStation = $this->createStation();
        $foreign = EquipmentItem::factory()->for($otherStation)->create(['asset_tag' => 'CAM-001', 'name' => 'Matériel voisin']);
        EquipmentCategory::factory()->for($otherStation)->create(['name' => 'Caméras']);

        $batch = $this->actingAs($this->manager)->upload("Identifiant;Nom;Catégorie\nCAM-001;Caméra locale;Caméras\n");
        $this->preview($batch, $batch->mapping, 'update');
        $this->assertSame(['create' => 1, 'update' => 0, 'skip' => 0, 'error' => 0], $batch->preview['counts']);
        $this->confirm($batch)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Matériel voisin', $foreign->refresh()->name);
        $local = EquipmentItem::query()->where('station_id', $this->station->id)->where('asset_tag', 'CAM-001')->sole();
        $this->assertSame('Caméra locale', $local->name);
        $this->assertSame($this->station->id, $local->category?->station_id);
        $this->assertSame(1, EquipmentCategory::query()->where('station_id', $otherStation->id)->count());
        $this->assertSame(0, LedgerEntry::query()->where('station_id', $otherStation->id)->count());

        // The batch of a colleague stays private, even to a manager of another station.
        $otherManager = $this->createStationMember($otherStation, 'manager');
        $this->actingAs($otherManager)->get($this->url('show', $batch))->assertNotFound();
    }

    public function test_unknown_categories_are_refused_when_the_actor_may_not_create_them(): void
    {
        $this->revokeMaterialPermission($this->manager, EquipmentCategoryPolicy::MANAGE);

        $batch = $this->actingAs($this->manager)->upload("Identifiant;Nom;Catégorie\nCAM-001;Caméra;Inconnue\n");
        $this->preview($batch, $batch->mapping);

        $this->assertSame(1, $batch->preview['counts']['error']);
        $this->assertSame(
            ['Catégorie inconnue : « Inconnue ». Créez-la d’abord dans les paramètres de la station.'],
            $batch->preview['rows'][0]['errors'],
        );
        $this->assertDatabaseMissing('equipment_categories', ['name' => 'Inconnue']);
    }

    public function test_members_and_managers_without_the_manage_permission_cannot_import(): void
    {
        $member = $this->createStationMember($this->station);

        $this->actingAs($member)->get($this->url('create'))->assertForbidden();
        $this->actingAs($member)->get(route('equipment.import-template'))->assertForbidden();
        $this->actingAs($member)
            ->post($this->url('store'), ['file' => UploadedFile::fake()->createWithContent('materiel.csv', "Identifiant;Nom\nA;B\n"), 'delimiter' => ';'])
            ->assertForbidden();

        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::MANAGE);
        $this->actingAs($this->manager)->get($this->url('create'))->assertForbidden();

        $stationLess = User::factory()->create();
        $stationLess->givePermissionTo(EquipmentItemPolicy::PERMISSIONS);
        $this->actingAs($stationLess)->get($this->url('create'))->assertForbidden();

        $this->assertDatabaseCount('csv_imports', 0);
    }

    public function test_the_catalogue_page_links_to_the_import_for_managers(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/equipment/Index.vue'));

        $this->assertStringContainsString("importCreate('equipment')", $page);
        $this->assertStringContainsString('Importer (CSV)', $page);
        $this->assertStringNotContainsString('importTemplate', $page);
        $this->assertStringContainsString('Exporter (CSV)', $page);
        $this->assertStringContainsString('Télécharger le modèle de fichier', (string) file_get_contents(resource_path('js/pages/imports/Import.vue')));
    }

    private function url(string $action, ?CsvImport $batch = null): string
    {
        return route('csv-imports.'.$action, ['resource' => 'equipment', ...($batch === null ? [] : ['csvImport' => $batch])]);
    }

    private function upload(string $csv, string $delimiter = ';'): CsvImport
    {
        $this->post($this->url('store'), ['file' => UploadedFile::fake()->createWithContent('materiel.csv', $csv), 'delimiter' => $delimiter])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $batch = CsvImport::query()->whereNotIn('id', $this->knownBatchIds)->sole();
        $this->knownBatchIds[] = $batch->id;

        return $batch;
    }

    /**
     * @param  array<string, int|null>  $mapping
     */
    private function preview(CsvImport $batch, array $mapping, string $mode = 'skip'): void
    {
        $this->patch($this->url('preview', $batch), ['mapping' => $mapping, 'duplicate_mode' => $mode])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $batch->refresh();
    }

    private function confirm(CsvImport $batch): TestResponse
    {
        return $this->post($this->url('commit', $batch), ['preview_token' => $batch->refresh()->preview_token]);
    }
}
