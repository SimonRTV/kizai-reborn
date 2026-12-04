<?php

namespace Tests\Feature;

use App\Actions\Equipment\QrCodeGenerator;
use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentItemPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class QrLabelTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
    }

    public function test_qr_label_printing_is_manager_only_station_scoped_stable_and_limited_to_200_selections(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-QR']);
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-QR']);
        $kit->equipmentItems()->attach(EquipmentItem::factory()->for($this->station)->count(2)->create());
        $foreignEquipment = EquipmentItem::factory()->create();

        $this->actingAs($member)->get(route('qr-labels.index'))->assertForbidden();
        $this->actingAs($member)->get(route('qr-labels.print', ['equipment_item_ids' => [$equipment->id]]))->assertForbidden();

        $this->actingAs($this->manager)
            ->get(route('qr-labels.print', [
                'equipment_item_ids' => [$equipment->id],
                'kit_ids' => [$kit->id],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('qr-labels/Print')
                ->where('station.id', $this->station->id)
                ->has('labels', 2)
                ->where('labels.0.type', 'Matériel')
                ->where('labels.0.url', route('scan.equipment.show', $equipment))
                ->where('labels.0.qr_code', app(QrCodeGenerator::class)->dataUri(route('scan.equipment.show', $equipment)))
                ->where('labels.0.detail', 'Élément suivi individuellement')
                ->where('labels.1.type', 'Kit')
                ->where('labels.1.url', route('scan.kits.show', $kit))
                ->where('labels.1.detail', '2 éléments suivis')
                ->where('labels.0.qr_code', fn (string $value): bool => str_starts_with($value, 'data:image/svg+xml;base64,')));

        $tooManyEquipmentIds = collect(range(1, 201))->map(fn (): string => strtolower((string) Str::ulid()))->all();

        $this->get(route('qr-labels.print', ['equipment_item_ids' => $tooManyEquipmentIds]))
            ->assertSessionHasErrors(['equipment_item_ids', 'labels']);

        $this->get(route('qr-labels.print', ['equipment_item_ids' => [$foreignEquipment->id]]))
            ->assertSessionHasErrors('equipment_item_ids.0');

        $this->get(route('qr-labels.print'))
            ->assertSessionHasErrors(['labels' => 'Sélectionnez au moins une étiquette à imprimer.']);
    }

    public function test_the_label_index_lists_active_equipment_and_kits_of_the_station(): void
    {
        $active = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-A']);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-R', 'lifecycle_status' => 'retired']);
        EquipmentItem::factory()->for($this->createStation())->create(['asset_tag' => 'CAM-F']);
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-A']);
        $kit->equipmentItems()->attach($active);
        Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-OLD', 'archived_at' => now()]);

        $this->actingAs($this->manager)->get(route('qr-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('qr-labels/Index')
                ->has('equipment', 1)
                ->where('equipment.0', ['id' => $active->id, 'asset_tag' => 'CAM-A', 'name' => $active->name])
                ->has('kits', 1)
                ->where('kits.0.asset_tag', 'KIT-A')
                ->where('kits.0.equipment_items_count', 1));
    }

    public function test_retired_equipment_and_archived_kits_cannot_be_printed(): void
    {
        $retired = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired']);
        $archived = Kit::factory()->for($this->station)->create(['archived_at' => now()]);

        $this->actingAs($this->manager)
            ->get(route('qr-labels.print', ['equipment_item_ids' => [$retired->id], 'kit_ids' => [$archived->id]]))
            ->assertSessionHasErrors(['equipment_item_ids.0', 'kit_ids.0']);
    }

    public function test_a_manager_without_the_print_permission_cannot_print_labels(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::PRINT_LABELS);

        $this->actingAs($this->manager)->get(route('qr-labels.index'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('qr-labels.print', ['equipment_item_ids' => [$equipment->id]]))->assertForbidden();
    }

    public function test_the_selection_page_submits_hidden_selections_and_the_print_page_is_printable(): void
    {
        $index = (string) file_get_contents(resource_path('js/pages/qr-labels/Index.vue'));
        $print = (string) file_get_contents(resource_path('js/pages/qr-labels/Print.vue'));

        $this->assertStringContainsString('type="hidden"', $index);
        $this->assertStringContainsString('name="equipment_item_ids[]"', $index);
        $this->assertStringContainsString('name="kit_ids[]"', $index);
        $this->assertStringContainsString('éléments suivis', $index);
        $this->assertStringContainsString('Ouvrir la feuille d’impression', $index);
        $this->assertStringContainsString('@page', $print);
        $this->assertStringContainsString('window.print()', $print);
        $this->assertStringContainsString('page-break-inside: avoid', $print);
    }

    public function test_a_refused_print_request_returns_to_the_selection_page_with_its_errors(): void
    {
        $retired = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired']);

        $this->actingAs($this->manager)
            ->from(route('qr-labels.index'))
            ->get(route('qr-labels.print', ['equipment_item_ids' => [$retired->id]]))
            ->assertRedirect(route('qr-labels.index'));

        $this->get(route('qr-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('qr-labels/Index')
                ->where('errors', fn (mixed $errors): bool => collect($errors)->has('equipment_item_ids.0'))
                ->etc());

        $index = (string) file_get_contents(resource_path('js/pages/qr-labels/Index.vue'));
        $this->assertStringContainsString('Impression impossible', $index);
        $this->assertStringContainsString("key.startsWith('equipment_item_ids')", $index);
        $this->assertStringContainsString("key === 'labels'", $index);
    }

    public function test_a_large_selection_is_printed_with_a_post_request(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->count(200)->create();
        $kit = Kit::factory()->for($this->station)->create();

        $this->actingAs($member)
            ->post(route('qr-labels.print'), ['equipment_item_ids' => [$equipment[0]->id]])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->post(route('qr-labels.print'), ['equipment_item_ids' => $equipment->modelKeys()])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('qr-labels/Print')
                ->has('labels', 200));

        $this->from(route('qr-labels.index'))
            ->post(route('qr-labels.print'), ['equipment_item_ids' => $equipment->modelKeys(), 'kit_ids' => [$kit->id]])
            ->assertRedirect(route('qr-labels.index'))
            ->assertSessionHasErrors(['labels' => 'Un lot d’impression peut contenir au maximum 200 étiquettes.']);

        $this->post(route('qr-labels.print'))
            ->assertSessionHasErrors(['labels' => 'Sélectionnez au moins une étiquette à imprimer.']);

        $index = (string) file_get_contents(resource_path('js/pages/qr-labels/Index.vue'));
        $this->assertStringContainsString('QrLabelController.print.form.post()', $index);
    }

    public function test_every_active_item_of_a_location_or_a_category_can_be_printed_at_once(): void
    {
        $studio = Location::factory()->for($this->station)->create(['name' => 'Studio']);
        $depot = Location::factory()->for($this->station)->create(['name' => 'Dépôt']);
        $cameras = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'A-CAM', 'current_location_id' => $studio->id, 'equipment_category_id' => $cameras->id,
        ]);
        $studioLight = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'B-LUM', 'current_location_id' => $studio->id]);
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'C-CAM', 'current_location_id' => $depot->id, 'equipment_category_id' => $cameras->id,
        ]);
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'D-OLD', 'current_location_id' => $studio->id, 'equipment_category_id' => $cameras->id, 'lifecycle_status' => 'retired',
        ]);
        $elsewhere = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'E-MIC']);

        $tags = fn (array $payload): array => collect($this->actingAs($this->manager)
            ->post(route('qr-labels.print'), $payload)
            ->assertOk()
            ->inertiaProps('labels'))->pluck('asset_tag')->all();

        $this->assertSame(['A-CAM', 'B-LUM'], $tags(['location_id' => $studio->id]));
        $this->assertSame(['A-CAM', 'C-CAM'], $tags(['category_id' => $cameras->id]));
        $this->assertSame(['A-CAM'], $tags(['location_id' => $studio->id, 'category_id' => $cameras->id]));
        // A group adds to the explicit selection without duplicating labels.
        $this->assertSame(['A-CAM', 'B-LUM', 'E-MIC'], $tags([
            'location_id' => $studio->id,
            'equipment_item_ids' => [$elsewhere->id, $studioLight->id],
        ]));
        $this->assertSame(['A-CAM', 'C-CAM'], collect($this->actingAs($this->manager)
            ->get(route('qr-labels.print', ['category_id' => $cameras->id]))
            ->assertOk()
            ->inertiaProps('labels'))->pluck('asset_tag')->all());
    }

    public function test_group_label_selections_are_station_scoped_and_limited(): void
    {
        $empty = Location::factory()->for($this->station)->create();
        $crowded = Location::factory()->for($this->station)->create();
        $foreignLocation = Location::factory()->for($this->createStation())->create();
        $foreignCategory = EquipmentCategory::factory()->for($this->createStation())->create();
        EquipmentItem::factory()->for($this->station)->count(201)->create(['current_location_id' => $crowded->id]);

        $this->actingAs($this->manager)
            ->post(route('qr-labels.print'), ['location_id' => $foreignLocation->id, 'category_id' => $foreignCategory->id])
            ->assertSessionHasErrors(['location_id', 'category_id']);

        $this->post(route('qr-labels.print'), ['location_id' => $empty->id])
            ->assertSessionHasErrors(['labels' => 'Aucun matériel actif ne correspond à cet emplacement ou à cette catégorie.']);

        $this->post(route('qr-labels.print'), ['location_id' => $crowded->id])
            ->assertSessionHasErrors(['labels' => 'Un lot d’impression peut contenir au maximum 200 étiquettes.']);
    }

    public function test_the_label_index_offers_the_locations_and_categories_holding_active_equipment(): void
    {
        $studio = Location::factory()->for($this->station)->create(['name' => 'Studio']);
        Location::factory()->for($this->station)->create(['name' => 'Vide']);
        Location::factory()->for($this->createStation())->create(['name' => 'Ailleurs']);
        $cameras = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $retiredOnly = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Anciennes']);
        EquipmentItem::factory()->for($this->station)->count(2)->create(['current_location_id' => $studio->id, 'equipment_category_id' => $cameras->id]);
        EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $studio->id, 'equipment_category_id' => $retiredOnly->id, 'lifecycle_status' => 'retired',
        ]);

        $this->actingAs($this->manager)->get(route('qr-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('locations', [['id' => $studio->id, 'name' => 'Studio', 'equipment_count' => 2]])
                ->where('categories', [['id' => $cameras->id, 'name' => 'Caméras', 'equipment_count' => 2]])
                ->where('maximumLabels', 200)
                ->etc());

        $index = (string) file_get_contents(resource_path('js/pages/qr-labels/Index.vue'));
        $this->assertStringContainsString('Tout l’emplacement', $index);
        $this->assertStringContainsString('Toute la catégorie', $index);
        $this->assertStringContainsString('name="location_id"', $index);
        $this->assertStringContainsString('name="category_id"', $index);
    }
}
