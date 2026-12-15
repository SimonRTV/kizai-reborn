<?php

namespace Tests\Feature;

use App\Actions\Kits\ArchiveKit;
use App\Actions\Kits\RestoreKit;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\KitPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Head\HeadManager;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class KitManagementTest extends TestCase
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

    public function test_creating_a_kit_records_creation_and_membership_ledger_entries(): void
    {
        $location = Location::factory()->for($this->station)->create();
        [$first, $second] = EquipmentItem::factory()->for($this->station)->count(2)->create()->all();

        $this->actingAs($this->manager)
            ->from(route('kits.index'))
            ->post(route('kits.store'), [
                'asset_tag' => 'KIT-ENG',
                'name' => 'Kit caméra ENG',
                'description' => '',
                'home_location_id' => $location->id,
                'equipment_item_ids' => [$first->id, $second->id],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kits.index'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Kit créé.']);

        $kit = Kit::query()->sole();
        $entries = LedgerEntry::query()->with('items')->orderBy('sequence')->get();

        $this->assertSame($location->id, $kit->home_location_id);
        $this->assertNull($kit->description);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $kit->equipmentItems()->pluck('equipment_items.id')->all());
        $this->assertSame(['kit.created', 'kit.membership_changed'], $entries->map(fn (LedgerEntry $entry): string => $entry->event_type->value)->all());
        $this->assertSame('Kit créé : Kit caméra ENG', $entries[0]->summary);
        $this->assertSame($kit->id, $entries[0]->kit_id);
        $this->assertSame('KIT-ENG', $entries[0]->payload['asset_tag']);
        $this->assertArrayNotHasKey('image_path', $entries[0]->payload);
        $this->assertSame('Composition du kit modifiée : Kit caméra ENG', $entries[1]->summary);
        $this->assertCount(2, $entries[1]->items);
        $this->assertTrue($entries[1]->items->every(fn ($item): bool => $item->before_state === ['kit_id' => null] && $item->after_state === ['kit_id' => $kit->id]));
    }

    public function test_updating_a_kit_records_membership_changes_only_when_members_change(): void
    {
        [$first, $second, $third] = EquipmentItem::factory()->for($this->station)->count(3)->create()->all();
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-AUD', 'name' => 'Kit audio']);
        $kit->equipmentItems()->attach([$first->id, $second->id]);

        $this->actingAs($this->manager)->put(route('kits.update', $kit), [
            'asset_tag' => 'KIT-AUD',
            'name' => 'Kit audio d’interview',
            'equipment_item_ids' => [$second->id, $first->id],
        ])->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Kit mis à jour.']);

        $this->assertSame(['kit.updated'], LedgerEntry::query()->orderBy('sequence')->get()->map(fn (LedgerEntry $entry): string => $entry->event_type->value)->all());
        $this->assertSame('Kit mis à jour : Kit audio d’interview', LedgerEntry::query()->sole()->summary);

        $this->put(route('kits.update', $kit), [
            'asset_tag' => 'KIT-AUD',
            'name' => 'Kit audio d’interview',
            'equipment_item_ids' => [$second->id, $third->id],
        ])->assertSessionHasNoErrors();

        $membership = LedgerEntry::query()->where('event_type', 'kit.membership_changed')->sole();
        $states = $membership->items->mapWithKeys(fn ($item): array => [$item->equipment_item_id => [$item->before_state, $item->after_state]]);

        $this->assertSame([['kit_id' => $kit->id], ['kit_id' => null]], $states[$first->id]);
        $this->assertSame([['kit_id' => $kit->id], ['kit_id' => $kit->id]], $states[$second->id]);
        $this->assertSame([['kit_id' => null], ['kit_id' => $kit->id]], $states[$third->id]);
        $this->assertEqualsCanonicalizing([$second->id, $third->id], $kit->equipmentItems()->pluck('equipment_items.id')->all());
    }

    public function test_an_equipment_item_can_belong_to_only_one_active_kit(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($equipment);

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-DUP',
            'name' => 'Duplicate',
            'equipment_item_ids' => [$equipment->id],
        ])->assertSessionHasErrors(['equipment_item_ids' => 'Un matériel ne peut appartenir qu’à un seul kit actif.']);

        $this->assertSame(1, Kit::query()->count());

        $this->expectException(QueryException::class);
        DB::table('kit_items')->insert([
            'kit_id' => Kit::factory()->for($this->station)->create()->id,
            'equipment_item_id' => $equipment->id,
        ]);
    }

    public function test_kit_validation_requires_members_from_the_station(): void
    {
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-X',
            'name' => 'Kit',
            'equipment_item_ids' => [],
        ])->assertSessionHasErrors('equipment_item_ids');

        $this->post(route('kits.store'), [
            'asset_tag' => 'KIT-X',
            'name' => 'Kit',
            'equipment_item_ids' => [$foreign->id],
        ])->assertSessionHasErrors('equipment_item_ids.0');

        $this->assertFalse(Kit::query()->exists());

        $dialog = (string) file_get_contents(resource_path('js/components/kits/KitFormDialog.vue'));
        $this->assertStringContainsString("key.startsWith('equipment_item_ids.')", $dialog);
        $this->assertStringContainsString('<InputError :message="membersError(errors)" />', $dialog);
    }

    public function test_archiving_a_kit_frees_its_members_and_keeps_the_history(): void
    {
        [$first, $second] = EquipmentItem::factory()->for($this->station)->count(2)->create()->all();
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit d’éclairage']);
        $kit->equipmentItems()->attach([$first->id, $second->id]);

        $this->actingAs($this->manager)
            ->from(route('kits.index'))
            ->delete(route('kits.destroy', $kit))
            ->assertRedirect(route('kits.index'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Kit archivé.']);

        $entry = LedgerEntry::query()->sole();

        $this->assertNotNull($kit->fresh()?->archived_at);
        $this->assertFalse($kit->equipmentItems()->exists());
        $this->assertSame('kit.updated', $entry->event_type->value);
        $this->assertSame('Kit archivé : Kit d’éclairage', $entry->summary);
        $this->assertSame($kit->id, $entry->kit_id);
        $this->assertCount(2, $entry->items);
        $this->assertTrue($entry->items->every(fn ($item): bool => $item->before_state === ['kit_id' => $kit->id] && $item->after_state === ['kit_id' => null]));

        $this->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page->component('kits/Index')->has('kits', 0)->etc());

        $this->post(route('kits.store'), [
            'asset_tag' => 'KIT-NEW',
            'name' => 'Nouveau kit',
            'equipment_item_ids' => [$first->id],
        ])->assertSessionHasNoErrors();
    }

    public function test_archived_kits_cannot_be_archived_again_or_edited(): void
    {
        $member = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit archivé']);
        $kit->equipmentItems()->attach($member->id);

        $this->actingAs($this->manager)->delete(route('kits.destroy', $kit))->assertSessionHasNoErrors();
        $archivedAt = $kit->fresh()?->archived_at;

        $this->delete(route('kits.destroy', $kit))->assertForbidden();
        $this->put(route('kits.update', $kit), [
            'asset_tag' => $kit->asset_tag,
            'name' => 'Renommé',
            'equipment_item_ids' => [$member->id],
        ])->assertForbidden();

        $this->assertEquals($archivedAt, $kit->fresh()?->archived_at);
        $this->assertSame('Kit archivé', $kit->fresh()?->name);
        $this->assertFalse($kit->equipmentItems()->exists());
        $this->assertSame(1, LedgerEntry::query()->count());
        $this->assertFalse($this->manager->can('update', $kit->fresh()));

        $this->expectException(ValidationException::class);
        app(ArchiveKit::class)->handle($kit, $this->manager);
    }

    public function test_members_see_kits_but_cannot_manage_them(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($equipment);

        $this->actingAs($member)->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('kits/Index')
                ->has('kits', 1)
                ->where('kits.0.equipment_items.0.id', $equipment->id)
                ->where('canManage', false)
                ->has('checkoutCart')
                ->etc());

        $this->actingAs($member)->post(route('kits.store'), [
            'asset_tag' => 'KIT-M', 'name' => 'Member kit', 'equipment_item_ids' => [$equipment->id],
        ])->assertForbidden();
        $this->actingAs($member)->put(route('kits.update', $kit), [
            'asset_tag' => 'KIT-M', 'name' => 'Member kit', 'equipment_item_ids' => [$equipment->id],
        ])->assertForbidden();
        $this->actingAs($member)->delete(route('kits.destroy', $kit))->assertForbidden();

        $this->assertNull($kit->fresh()?->archived_at);
    }

    public function test_kits_can_be_searched_by_tag_name_description_and_member(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-100', 'name' => 'Sony FX9']);
        $recorder = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'AUD-200', 'name' => 'Enregistreur Zoom']);
        $video = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-VID', 'name' => 'Valise reportage', 'description' => 'Tournage en extérieur']);
        $video->equipmentItems()->attach($camera);
        $audio = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-AUD', 'name' => 'Valise interview', 'description' => null]);
        $audio->equipmentItems()->attach($recorder);
        Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-OLD', 'name' => 'Valise reportage archivée', 'archived_at' => now()]);
        Kit::factory()->for($this->createStation())->create(['asset_tag' => 'KIT-VID-FOREIGN', 'name' => 'Valise reportage']);

        $this->actingAs($this->manager);

        $expectations = [
            'kit-vid' => [$video->id],
            'interview' => [$audio->id],
            'extérieur' => [$video->id],
            'CAM-100' => [$video->id],
            'zoom' => [$audio->id],
            'valise' => [$audio->id, $video->id],
            'introuvable' => [],
        ];

        foreach ($expectations as $search => $kitIds) {
            $this->get(route('kits.index', ['search' => $search]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('kits/Index')
                    ->where('kits', fn ($kits): bool => collect($kits)->pluck('id')->all() === $kitIds)
                    ->where('filters.search', $search)
                    ->has('equipment', 2)
                    ->etc());
        }

        $this->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page->has('kits', 2)->where('filters', ['search' => null, 'archived' => false])->etc());
    }

    public function test_the_kit_search_is_validated_and_normalized(): void
    {
        Kit::factory()->for($this->station)->create(['name' => 'Kit audio']);

        $this->actingAs($this->manager)
            ->from(route('kits.index'))
            ->get(route('kits.index', ['search' => str_repeat('a', 256)]))
            ->assertRedirect(route('kits.index'))
            ->assertSessionHasErrors('search');
        $this->get(route('kits.index', ['search' => ['audio']]))
            ->assertSessionHasErrors('search');

        $this->get(route('kits.index', ['search' => '  audio  ']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('kits', 1)->where('filters', ['search' => 'audio', 'archived' => false])->etc());
        $this->get(route('kits.index', ['search' => '   ']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('kits', 1)->where('filters', ['search' => null, 'archived' => false])->etc());
    }

    public function test_the_kit_list_requires_the_view_permission(): void
    {
        $member = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($member, KitPolicy::VIEW);

        $this->actingAs($member)->get(route('kits.index'))->assertForbidden();
        $this->actingAs($member)->get(route('kits.index', ['search' => 'kit']))->assertForbidden();
    }

    public function test_the_kit_page_searches_while_typing_and_reloads_only_the_kit_list(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/kits/Index.vue'));

        foreach ([
            'useInstantItemSearch(',
            '() => filters.search',
            '@submit.prevent="applyFilters"',
            "only: ['kits', 'filters']",
            'Rechercher un kit',
            'Identifiant, nom, contenu…',
            'Aucun kit ne correspond à cette recherche.',
        ] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
    }

    public function test_a_manager_without_the_kit_permission_cannot_manage_kits(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($this->manager, KitPolicy::MANAGE);

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-P', 'name' => 'Kit', 'equipment_item_ids' => [$equipment->id],
        ])->assertForbidden();
        $this->actingAs($this->manager)->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->etc());
    }

    public function test_cross_station_kits_are_hidden(): void
    {
        $foreign = Kit::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)->put(route('kits.update', $foreign), [])->assertNotFound();
        $this->actingAs($this->manager)->delete(route('kits.destroy', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->get(route('kits.image', $foreign))->assertNotFound();
    }

    public function test_kit_pages_use_french_copy_and_a_server_owned_title(): void
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));
        $head = implode("\n", $this->actingAs($this->manager)
            ->get(route('kits.index'), [Header::INERTIA => 'true', Header::VERSION => $version ?? ''])
            ->assertOk()
            ->json('props.'.HeadManager::INERTIA_PROP));

        $this->assertStringContainsString('>Kits - ', $head);

        $page = (string) file_get_contents(resource_path('js/pages/kits/Index.vue'))
            .(string) file_get_contents(resource_path('js/components/kits/KitFormDialog.vue'));

        foreach (['Kits de matériel', 'Créer un kit suivi', 'Identifiant du kit', 'Nom du kit', 'Emplacement habituel', 'Éléments du kit', 'Créer le kit', 'Modifier le kit', 'Enregistrer le kit', 'Archiver ce kit ?', 'Archiver le kit', '<CartToggleButton'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }

        $this->assertDoesNotMatchRegularExpression('/tracked items|Create kit|Save kit|Archive kit/i', $page);
    }

    public function test_retired_kit_members_stay_listed_on_the_kit_so_they_can_be_removed(): void
    {
        $active = EquipmentItem::factory()->for($this->station)->create();
        $retired = EquipmentItem::factory()->for($this->station)->create([
            'lifecycle_status' => 'retired',
            'retired_at' => now(),
        ]);
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach([$active->id, $retired->id]);

        $this->actingAs($this->manager)->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('equipment', 1)
                ->where('equipment.0.id', $active->id)
                ->has('kits.0.equipment_items', 2)
                ->etc());

        $dialog = (string) file_get_contents(resource_path('js/components/kits/KitFormDialog.vue'));
        $this->assertStringContainsString('equipmentOptions.value.filter(', $dialog);
        $this->assertStringContainsString('!listedIds.has(item.id)', $dialog);

        $this->put(route('kits.update', $kit), [
            'asset_tag' => $kit->asset_tag,
            'name' => $kit->name,
            'equipment_item_ids' => [$active->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$active->id], $kit->equipmentItems()->pluck('equipment_items.id')->all());
    }

    public function test_the_indivisible_flag_is_saved_and_recorded_in_the_ledger(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-IND',
            'name' => 'Kit régie',
            'is_indivisible' => '1',
            'equipment_item_ids' => [$equipment->id],
        ])->assertSessionHasNoErrors();

        $kit = Kit::query()->sole();

        $this->assertTrue($kit->is_indivisible);
        $this->assertTrue(LedgerEntry::query()->where('event_type', 'kit.created')->sole()->payload['is_indivisible']);

        $this->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page->where('kits.0.is_indivisible', true)->etc());

        // A request that does not carry the flag leaves it untouched.
        $this->put(route('kits.update', $kit), [
            'asset_tag' => 'KIT-IND',
            'name' => 'Kit régie mobile',
            'equipment_item_ids' => [$equipment->id],
        ])->assertSessionHasNoErrors();
        $this->assertTrue($kit->fresh()?->is_indivisible);

        $this->put(route('kits.update', $kit), [
            'asset_tag' => 'KIT-IND',
            'name' => 'Kit régie mobile',
            'is_indivisible' => '0',
            'equipment_item_ids' => [$equipment->id],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($kit->fresh()?->is_indivisible);
        $this->assertFalse(LedgerEntry::query()->where('event_type', 'kit.updated')->latest('sequence')->firstOrFail()->payload['is_indivisible']);

        $this->put(route('kits.update', $kit), [
            'asset_tag' => 'KIT-IND',
            'name' => 'Kit régie mobile',
            'is_indivisible' => 'peut-être',
            'equipment_item_ids' => [$equipment->id],
        ])->assertSessionHasErrors('is_indivisible');
    }

    public function test_the_fitted_loadout_of_a_vehicle_always_stays_indivisible(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(1)->create();
        /** @var Kit $kit */
        $kit = $vehicle->fresh()?->kit;
        $memberIds = $kit->equipmentItems()->pluck('equipment_items.id')->all();

        $this->actingAs($this->manager)->put(route('kits.update', $kit), [
            'asset_tag' => $kit->asset_tag,
            'name' => 'Dotation renommée',
            'home_location_id' => $kit->home_location_id,
            'is_indivisible' => '0',
            'equipment_item_ids' => $memberIds,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($kit->fresh()?->is_indivisible);
        $this->assertSame('Dotation renommée', $kit->fresh()?->name);

        $this->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kits.0.id', $kit->id)
                ->where('kits.0.vehicle.plate', $vehicle->plate)
                ->etc());

        $dialog = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('js/components/kits/KitFormDialog.vue')));
        $index = (string) file_get_contents(resource_path('js/pages/kits/Index.vue'));

        $this->assertStringContainsString('Kit indivisible — son contenu ne peut pas être réservé séparément', $dialog);
        $this->assertStringContainsString('v-if="isVehicleLoadout"', $dialog);
        $this->assertStringContainsString('name="is_indivisible"', $dialog);
        $this->assertStringContainsString('Ce kit est la dotation fixe d’un véhicule : il reste indivisible, et son identifiant comme son emplacement suivent le véhicule', $dialog);
        $this->assertStringContainsString(':readonly="isVehicleLoadout"', $dialog);
        $this->assertStringContainsString('Indivisible', $index);
        $this->assertStringContainsString('v-if="kit.is_indivisible"', $index);
    }

    public function test_the_loadout_kit_of_an_active_vehicle_cannot_be_archived_separately(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(1)->create();
        /** @var Kit $kit */
        $kit = $vehicle->fresh()?->kit;

        $this->actingAs($this->manager)
            ->delete(route('kits.destroy', $kit))
            ->assertSessionHasErrors(['kit' => 'Ce kit est la dotation fixe d’un véhicule : il ne peut pas être archivé séparément.']);

        $this->assertNull($kit->fresh()?->archived_at);
        $this->assertSame(2, $kit->equipmentItems()->count());
        $this->assertSame(0, LedgerEntry::query()->count());

        $vehicle->update(['archived_at' => now()]);

        $this->delete(route('kits.destroy', $kit))->assertSessionHasNoErrors();
        $this->assertNotNull($kit->fresh()?->archived_at);
    }

    public function test_archived_kits_are_listed_behind_the_archived_filter(): void
    {
        $active = Kit::factory()->for($this->station)->create(['name' => 'Kit actif']);
        $archived = Kit::factory()->for($this->station)->archived()->create(['name' => 'Kit rangé']);
        Kit::factory()->for($this->createStation())->archived()->create();

        $this->actingAs($this->manager)->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('kits', 1)
                ->where('kits.0.id', $active->id)
                ->where('archivedCount', 1)
                ->where('filters', ['search' => null, 'archived' => false])
                ->etc());

        $this->get(route('kits.index', ['archived' => 1]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('kits', 1)
                ->where('kits.0.id', $archived->id)
                ->where('kits.0.archived_at', fn (mixed $value): bool => is_string($value))
                ->where('archivedCount', 1)
                ->where('filters', ['search' => null, 'archived' => true])
                ->etc());

        $this->get(route('kits.index', ['archived' => 1, 'search' => 'actif']))
            ->assertInertia(fn (Assert $page) => $page->has('kits', 0)->etc());

        $this->from(route('kits.index'))
            ->get(route('kits.index', ['archived' => 'bientôt']))
            ->assertSessionHasErrors('archived');

        $index = (string) file_get_contents(resource_path('js/pages/kits/Index.vue'));
        $this->assertStringContainsString('Archivés ({{ archivedCount }})', $index);
        $this->assertStringContainsString('Restaurer le kit', $index);
    }

    public function test_restoring_a_kit_brings_back_the_members_that_are_still_free(): void
    {
        [$free, $retiredLater, $movedLater] = EquipmentItem::factory()->for($this->station)->count(3)->create()->all();
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit plateau']);
        $kit->equipmentItems()->attach([$free->id, $retiredLater->id, $movedLater->id]);

        $this->actingAs($this->manager)->delete(route('kits.destroy', $kit))->assertSessionHasNoErrors();

        $retiredLater->update(['lifecycle_status' => 'retired', 'retired_at' => now()]);
        $otherKit = Kit::factory()->for($this->station)->create();
        $otherKit->equipmentItems()->attach($movedLater->id);

        $this->post(route('kits.restore', $kit))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kits.show', $kit))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Kit restauré avec 1 élément.']);

        $entry = LedgerEntry::query()->with('items')->latest('sequence')->firstOrFail();

        $this->assertNull($kit->fresh()?->archived_at);
        $this->assertSame([$free->id], $kit->equipmentItems()->pluck('equipment_items.id')->all());
        $this->assertSame([$movedLater->id], $otherKit->equipmentItems()->pluck('equipment_items.id')->all());
        $this->assertSame('kit.updated', $entry->event_type->value);
        $this->assertSame('Kit restauré : Kit plateau', $entry->summary);
        $this->assertSame($kit->id, $entry->kit_id);
        $this->assertCount(1, $entry->items);
        $this->assertSame($free->id, $entry->items[0]->equipment_item_id);
        $this->assertSame(['kit_id' => null], $entry->items[0]->before_state);
        $this->assertSame(['kit_id' => $kit->id], $entry->items[0]->after_state);

        // Restored kits are editable again and can no longer be restored.
        $this->post(route('kits.restore', $kit))->assertForbidden();
        $this->put(route('kits.update', $kit), [
            'asset_tag' => $kit->asset_tag,
            'name' => 'Kit plateau complet',
            'equipment_item_ids' => [$free->id],
        ])->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        app(RestoreKit::class)->handle($kit, $this->manager);
    }

    public function test_a_kit_archived_without_free_members_is_restored_empty(): void
    {
        $member = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($member->id);

        $this->actingAs($this->manager)->delete(route('kits.destroy', $kit))->assertSessionHasNoErrors();
        $member->update(['lifecycle_status' => 'retired', 'retired_at' => now()]);

        $this->post(route('kits.restore', $kit))
            ->assertRedirect(route('kits.show', $kit))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Kit restauré sans élément : complétez sa composition.']);

        $this->assertNull($kit->fresh()?->archived_at);
        $this->assertFalse($kit->equipmentItems()->exists());
    }

    public function test_restoring_a_kit_is_reserved_to_the_managers_of_its_station(): void
    {
        $member = $this->createStationMember($this->station);
        $kit = Kit::factory()->for($this->station)->archived()->create();
        $foreign = Kit::factory()->for($this->createStation())->archived()->create();

        $this->actingAs($member)->post(route('kits.restore', $kit))->assertForbidden();
        $this->actingAs($this->manager)->post(route('kits.restore', $foreign))->assertNotFound();

        $this->revokeMaterialPermission($this->manager, KitPolicy::MANAGE);
        $this->actingAs($this->manager)->post(route('kits.restore', $kit))->assertForbidden();

        $this->assertNotNull($kit->fresh()?->archived_at);
        $this->assertNotNull($foreign->fresh()?->archived_at);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_kit_tags_are_unique_across_the_kits_and_the_equipment_of_the_station(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']);
        $member = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-001']);
        EquipmentItem::factory()->for($this->createStation())->create(['asset_tag' => 'AUTRE-001']);
        Kit::factory()->for($this->station)->archived()->create(['asset_tag' => 'KIT-OLD']);
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-A']);
        $kit->equipmentItems()->attach($member->id);

        $payload = fn (string $tag): array => ['asset_tag' => $tag, 'name' => 'Kit', 'equipment_item_ids' => [$equipment->id]];

        $this->actingAs($this->manager)->post(route('kits.store'), $payload('CAM-001'))
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par un matériel de la station.']);
        $this->post(route('kits.store'), $payload('KIT-OLD'))
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par un kit de la station, peut-être archivé (filtre « Archivés »).']);
        $this->put(route('kits.update', $kit), ['asset_tag' => 'MIC-001', 'name' => 'Kit', 'equipment_item_ids' => [$member->id]])
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par un matériel de la station.']);

        $this->assertSame(2, Kit::query()->where('station_id', $this->station->id)->count());
        $this->assertSame('KIT-A', $kit->fresh()?->asset_tag);

        // The tag of another station is free, and a kit keeps its own tag on update.
        $this->post(route('kits.store'), $payload('AUTRE-001'))->assertSessionHasNoErrors();
        $this->put(route('kits.update', $kit), ['asset_tag' => 'KIT-A', 'name' => 'Kit', 'equipment_item_ids' => [$member->id]])
            ->assertSessionHasNoErrors();
    }

    public function test_the_kit_form_inventory_is_slim_and_only_sent_to_managers(): void
    {
        $member = $this->createStationMember($this->station);
        $location = Location::factory()->for($this->station)->create(['name' => 'Magasin']);
        Location::factory()->for($this->station)->create(['name' => 'Ancien dépôt', 'is_active' => false]);
        $inKit = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'A-001',
            'name' => 'Caméra',
            'replacement_value_cents' => 450000,
            'supplier' => 'Fournisseur SA',
        ]);
        $free = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'B-001', 'name' => 'Trépied']);
        EquipmentItem::factory()->for($this->createStation())->create();
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit caméra']);
        $kit->equipmentItems()->attach($inKit->id);

        $this->actingAs($this->manager)->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', true)
                ->where('equipment', [
                    ['id' => $inKit->id, 'asset_tag' => 'A-001', 'name' => 'Caméra', 'thumbnail_url' => null, 'kit' => ['id' => $kit->id, 'name' => 'Kit caméra']],
                    ['id' => $free->id, 'asset_tag' => 'B-001', 'name' => 'Trépied', 'thumbnail_url' => null, 'kit' => null],
                ])
                ->where('locations', [['id' => $location->id, 'name' => 'Magasin', 'is_active' => true]])
                ->missing('kits.0.equipment_items.0.replacement_value_cents')
                ->missing('kits.0.equipment_items.0.supplier')
                ->etc());

        $this->actingAs($member)->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('equipment', [])
                ->where('locations', [])
                ->has('kits', 1)
                ->etc());
    }

    public function test_a_deactivated_home_location_stays_selectable_for_its_kits(): void
    {
        $active = Location::factory()->for($this->station)->create(['name' => 'Magasin']);
        $formerHome = Location::factory()->for($this->station)->create(['name' => 'Ancien dépôt', 'is_active' => false]);
        Location::factory()->for($this->station)->create(['name' => 'Cave fermée', 'is_active' => false]);
        $otherStation = $this->createStation();
        $foreignHome = Location::factory()->for($otherStation)->create(['name' => 'Dépôt voisin', 'is_active' => false]);
        Kit::factory()->for($otherStation)->create(['home_location_id' => $foreignHome->id]);
        $kit = Kit::factory()->for($this->station)->create(['home_location_id' => $formerHome->id]);
        $kit->equipmentItems()->attach(EquipmentItem::factory()->for($this->station)->create());
        $expected = [
            ['id' => $formerHome->id, 'name' => 'Ancien dépôt', 'is_active' => false],
            ['id' => $active->id, 'name' => 'Magasin', 'is_active' => true],
        ];

        $this->actingAs($this->manager)->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locations', $expected)->etc());
        $this->get(route('kits.show', $kit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locations', $expected)->etc());

        $this->assertStringContainsString('(inactif)', (string) file_get_contents(resource_path('js/components/kits/KitFormDialog.vue')));
    }

    public function test_equipment_booked_outside_the_kit_cannot_be_locked_into_an_indivisible_kit(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $microphone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'HF-03']);
        $receiver = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'HF-RX']);
        $reservation = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Tournage Temps présent',
            'starts_at' => '2026-12-10 08:00:00',
            'ends_at' => '2026-12-11 18:00:00',
        ]);
        $line = ReservationItem::factory()->for($reservation)->for($microphone)->create();
        // Closed or past reservations are never edited again: they do not block.
        foreach ([Reservation::factory()->for($this->station)->completed()->create(), Reservation::factory()->for($this->station)->create(['status' => 'cancelled'])] as $closed) {
            ReservationItem::factory()->for($closed)->for($receiver)->create();
        }
        $expected = 'Le matériel HF-03 est réservé hors de ce kit dans « Tournage Temps présent » (10.12.2026) : retirez-le de cette réservation avant de l’intégrer à un kit indivisible.';

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-HF',
            'name' => 'Kit HF plateau',
            'is_indivisible' => '1',
            'equipment_item_ids' => [$microphone->id, $receiver->id],
        ])->assertSessionHasErrors(['equipment_item_ids' => $expected]);
        $this->assertSame(0, Kit::query()->count());

        // A divisible kit may hold it, but it cannot become indivisible while the reservation books the mic alone.
        $this->post(route('kits.store'), [
            'asset_tag' => 'KIT-HF',
            'name' => 'Kit HF plateau',
            'is_indivisible' => '0',
            'equipment_item_ids' => [$microphone->id, $receiver->id],
        ])->assertSessionHasNoErrors();
        $kit = Kit::query()->sole();
        $payload = ['asset_tag' => 'KIT-HF', 'name' => 'Kit HF plateau', 'is_indivisible' => '1', 'equipment_item_ids' => [$microphone->id, $receiver->id]];

        $this->put(route('kits.update', $kit), $payload)->assertSessionHasErrors(['equipment_item_ids' => $expected]);
        $this->assertFalse($kit->fresh()?->is_indivisible);

        // Booked through the kit itself, the mic no longer blocks.
        $line->update(['source_kit_id' => $kit->id, 'source_kit_name' => $kit->name]);
        $this->put(route('kits.update', $kit), $payload)->assertSessionHasNoErrors();
        $this->assertTrue($kit->fresh()?->is_indivisible);

        // Adding a member booked on its own to an indivisible kit is refused as well.
        $intercom = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'COM-01']);
        ReservationItem::factory()->for(Reservation::factory()->for($this->station)->draft()->create(['title' => 'Repérage']))->for($intercom)->create();

        $this->put(route('kits.update', $kit), [...$payload, 'equipment_item_ids' => [$microphone->id, $receiver->id, $intercom->id]])
            ->assertSessionHasErrors('equipment_item_ids');
        $this->assertSame(2, $kit->equipmentItems()->count());
    }

    public function test_kit_pages_only_offer_an_indivisible_kit_complete_and_restore_loadouts_with_their_van(): void
    {
        $index = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('js/pages/kits/Index.vue')));
        $show = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('js/pages/kits/Show.vue')));

        $this->assertStringContainsString('return kit.is_indivisible || kit.vehicle ? kit.equipment_items.length > 0 && kit.equipment_items.every(isMemberAvailable) : kit.equipment_items.some(isMemberAvailable);', $index);
        // A van's fitted items left at the depot (computed by the server) do not keep the van from the cart.
        $this->assertStringContainsString('leftOutIds.has(item.id) || (item.lifecycle_status === \'active\' && item.custody_status === \'available\')', $index);
        $this->assertStringContainsString('availableCount.value + leftOutFittedItems.value.length === props.kit.equipment_items.length', $show);
        $this->assertStringContainsString(':available="isCartable"', $show);
        $this->assertStringContainsString('v-if="canManage && !kit.vehicle" type="button" variant="outline" size="sm" class="min-w-0 flex-1" :disabled="restoringKitId === kit.id"', $index);
        $this->assertStringContainsString('elle revient en restaurant le véhicule.', $index);
        $this->assertStringContainsString('v-if="permissions.restore && !kit.vehicle"', $show);
    }

    public function test_kit_tags_are_unique_regardless_of_case(): void
    {
        $member = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']);
        Kit::factory()->for($this->station)->archived()->create(['asset_tag' => 'KIT-ENG']);
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'Kit-Son']);
        $kit->equipmentItems()->attach($member->id);
        $other = EquipmentItem::factory()->for($this->station)->create();
        $this->actingAs($this->manager);

        $this->post(route('kits.store'), ['asset_tag' => 'kit-eng', 'name' => 'Kit', 'equipment_item_ids' => [$other->id]])
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par le kit KIT-ENG de la station, peut-être archivé (majuscules et minuscules ne sont pas distinguées).']);
        $this->post(route('kits.store'), ['asset_tag' => 'cam-001', 'name' => 'Kit', 'equipment_item_ids' => [$other->id]])
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par un matériel de la station.']);

        // A kit may change the case of its own tag.
        $this->put(route('kits.update', $kit), ['asset_tag' => 'KIT-SON', 'name' => 'Kit son', 'equipment_item_ids' => [$member->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('KIT-SON', $kit->fresh()?->asset_tag);
    }
}
