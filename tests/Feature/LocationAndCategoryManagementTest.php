<?php

namespace Tests\Feature;

use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class LocationAndCategoryManagementTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function managingRoles(): array
    {
        return [
            'owner' => ['owner'],
            'manager' => ['manager'],
        ];
    }

    #[DataProvider('managingRoles')]
    public function test_managers_create_and_update_locations(string $role): void
    {
        $station = $this->createStation();
        $user = $this->createStationMember($station, $role);

        $this->actingAs($user)
            ->post(route('locations.store'), [
                'name' => 'Régie mobile',
                'type' => 'vehicle',
                'address' => 'Route du Lac 1',
                'notes' => 'Badge au desk technique.',
                'is_active' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Emplacement créé.']);

        $location = $station->locations()->where('name', 'Régie mobile')->sole();
        $this->assertSame('vehicle', $location->type->value);
        $this->assertSame('Route du Lac 1', $location->address);
        $this->assertSame('Badge au desk technique.', $location->notes);

        $this->put(route('locations.update', $location), [
            'name' => 'Régie mobile 2',
            'type' => 'offsite',
            'address' => null,
            'notes' => 'Clés à la réception.',
            'is_active' => '0',
        ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Emplacement mis à jour.');

        $location->refresh();
        $this->assertSame('Régie mobile 2', $location->name);
        $this->assertSame('offsite', $location->type->value);
        $this->assertNull($location->address);
        $this->assertSame('Clés à la réception.', $location->notes);
        $this->assertFalse($location->is_active);

        $this->patch(route('locations.update', $location), [
            'name' => 'Régie mobile 2',
            'type' => 'storage',
        ])->assertSessionHasNoErrors();
    }

    #[DataProvider('managingRoles')]
    public function test_managers_create_and_update_categories(string $role): void
    {
        $station = $this->createStation();
        $user = $this->createStationMember($station, $role);

        $this->actingAs($user)
            ->post(route('equipment-categories.store'), ['name' => 'Drones', 'color' => '#176B5B', 'is_active' => '1'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Catégorie créée.']);

        $category = $station->equipmentCategories()->where('name', 'Drones')->sole();
        $this->assertSame('#176B5B', $category->color);

        $this->patch(route('equipment-categories.update', $category), ['name' => 'Drones FPV', 'color' => '#0b6165', 'is_active' => '0'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Catégorie mise à jour.');

        $category->refresh();
        $this->assertSame('Drones FPV', $category->name);
        $this->assertSame('#0b6165', $category->color);
        $this->assertFalse($category->is_active);
    }

    public function test_settings_list_locations_and_categories_alphabetically(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'owner');
        Location::factory()->for($station)->create(['name' => 'Zénith']);
        Location::factory()->for($station)->create(['name' => 'Atelier']);
        EquipmentCategory::factory()->for($station)->create(['name' => 'Son', 'color' => null]);
        EquipmentCategory::factory()->for($station)->create(['name' => 'Audio']);

        $this->actingAs($owner)
            ->get(route('station.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('stations/Settings')
                ->where('locations.0.name', 'Atelier')
                ->where('locations.1.name', 'Zénith')
                ->where('categories.0.name', 'Audio')
                ->where('categories.1.name', 'Son')
                ->where('categories.1.color', null)
                ->where('canManageLocations', true)
                ->where('canManageCategories', true));
    }

    public function test_settings_count_the_equipment_of_each_location_and_category(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $van = Location::factory()->for($station)->create(['name' => 'Car régie']);
        $empty = Location::factory()->for($station)->create(['name' => 'Dépôt vide', 'is_active' => false]);
        $cameras = EquipmentCategory::factory()->for($station)->create(['name' => 'Caméras']);
        EquipmentCategory::factory()->for($station)->create(['name' => 'Divers']);
        EquipmentItem::factory()->for($station)->count(2)->create(['equipment_category_id' => $cameras->id, 'current_location_id' => $van->id]);
        EquipmentItem::factory()->for($station)->create(['equipment_category_id' => $cameras->id, 'current_location_id' => null]);
        Kit::factory()->for($station)->count(2)->create(['home_location_id' => $van->id]);
        Kit::factory()->for($station)->create(['home_location_id' => $van->id, 'archived_at' => now()]);

        $foreignStation = $this->createStation();
        $foreignLocation = Location::factory()->for($foreignStation)->create();
        EquipmentItem::factory()->for($foreignStation)->create(['current_location_id' => $foreignLocation->id]);

        $this->actingAs($manager)
            ->get(route('station.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('locations', 2)
                ->where('locations.0.id', $van->id)
                ->where('locations.0.items_count', 2)
                ->where('locations.0.kits_count', 2)
                ->where('locations.1.id', $empty->id)
                ->where('locations.1.is_active', false)
                ->where('locations.1.items_count', 0)
                ->where('locations.1.kits_count', 0)
                ->has('categories', 2)
                ->where('categories.0.id', $cameras->id)
                ->where('categories.0.items_count', 3)
                ->where('categories.1.items_count', 0)
                ->where('canViewEquipment', true));

        $this->get(route('equipment.index', ['location' => $van->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('equipment.data', 2));
        $this->get(route('equipment.index', ['category' => $cameras->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('equipment.data', 3));

        $this->revokeMaterialPermission($manager, 'equipment.view');
        $this->actingAs($manager)->get(route('station.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('canViewEquipment', false)
            ->where('locations.0.items_count', 2));
    }

    public function test_members_cannot_manage_locations_or_categories(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station, 'member');
        $location = Location::factory()->for($station)->create();
        $category = EquipmentCategory::factory()->for($station)->create();

        $this->actingAs($member)
            ->post(route('locations.store'), ['name' => 'Interdit', 'type' => 'storage'])
            ->assertForbidden();
        $this->put(route('locations.update', $location), ['name' => 'Interdit', 'type' => 'storage'])->assertForbidden();
        $this->post(route('equipment-categories.store'), ['name' => 'Interdit'])->assertForbidden();
        $this->put(route('equipment-categories.update', $category), ['name' => 'Interdit'])->assertForbidden();

        $this->assertSame(0, Location::query()->where('name', 'Interdit')->count());
        $this->assertSame(0, EquipmentCategory::query()->where('name', 'Interdit')->count());
    }

    public function test_managers_without_the_permission_cannot_manage_locations_or_categories(): void
    {
        $manager = $this->createStationMember(role: 'manager');
        $this->revokeMaterialPermission($manager, 'locations.manage');

        $this->actingAs($manager)
            ->post(route('locations.store'), ['name' => 'Interdit', 'type' => 'storage'])
            ->assertForbidden();

        $otherManager = $this->createStationMember(role: 'manager');
        $this->revokeMaterialPermission($otherManager, 'equipment_categories.manage');

        $this->actingAs($otherManager)
            ->post(route('equipment-categories.store'), ['name' => 'Interdit'])
            ->assertForbidden();
    }

    public function test_cross_station_records_return_not_found_before_forbidden(): void
    {
        $member = $this->createStationMember(role: 'member');
        $foreignStation = $this->createStation();
        $foreignLocation = Location::factory()->for($foreignStation)->create();
        $foreignCategory = EquipmentCategory::factory()->for($foreignStation)->create();

        $this->actingAs($member)
            ->put(route('locations.update', $foreignLocation), ['name' => 'X', 'type' => 'storage'])
            ->assertNotFound();
        $this->patch(route('equipment-categories.update', $foreignCategory), ['name' => 'X'])->assertNotFound();
    }

    public function test_location_validation_messages_are_in_french(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        Location::factory()->for($station)->create(['name' => 'Local A']);
        Location::factory()->for($this->createStation())->create(['name' => 'Local B']);

        $this->actingAs($manager)
            ->post(route('locations.store'), [
                'name' => 'Local A',
                'type' => 'garage',
                'address' => str_repeat('a', 256),
                'notes' => str_repeat('n', 2001),
                'is_active' => 'peut-être',
            ])
            ->assertSessionHasErrors([
                'name' => 'La valeur du champ nom est déjà utilisée.',
                'type' => 'La valeur sélectionnée pour type est invalide.',
                'address' => 'Le texte adresse ne doit pas contenir plus de 255 caractères.',
                'notes' => 'Le texte notes ne doit pas contenir plus de 2000 caractères.',
                'is_active' => 'Le champ statut actif doit être vrai ou faux.',
            ]);

        $this->post(route('locations.store'), ['name' => 'Local B', 'type' => 'storage'])->assertSessionHasNoErrors();
        $this->post(route('locations.store'), [])->assertSessionHasErrors([
            'name' => 'Le champ nom est obligatoire.',
            'type' => 'Le champ type est obligatoire.',
        ]);
    }

    public function test_category_validation_messages_are_in_french(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        EquipmentCategory::factory()->for($station)->create(['name' => 'Audio']);
        $existing = EquipmentCategory::factory()->for($station)->create(['name' => 'Vidéo']);

        $this->actingAs($manager)
            ->post(route('equipment-categories.store'), ['name' => 'Audio', 'color' => 'rouge'])
            ->assertSessionHasErrors([
                'name' => 'La valeur du champ nom est déjà utilisée.',
                'color' => 'Le format du champ couleur est invalide.',
            ]);

        $this->put(route('equipment-categories.update', $existing), ['name' => 'Vidéo', 'color' => '#ABCDEF'])
            ->assertSessionHasNoErrors();
    }
}
