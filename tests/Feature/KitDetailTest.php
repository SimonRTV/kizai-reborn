<?php

namespace Tests\Feature;

use App\Actions\Equipment\QrCodeGenerator;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\KitPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Head\HeadManager;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class KitDetailTest extends TestCase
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

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $this->manager = $this->createStationMember($this->station, 'manager');
    }

    public function test_the_kit_page_shows_its_content_location_qr_code_and_reservations(): void
    {
        $location = Location::factory()->for($this->station)->create(['name' => 'Cage principale']);
        $camera = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001', 'name' => 'Caméra', 'current_location_id' => $location->id,
            'purchase_price_cents' => 900000, 'supplier' => 'Visuals SA',
        ]);
        $tripod = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'TRI-001', 'name' => 'Trépied']);
        $kit = Kit::factory()->for($this->station)->create([
            'asset_tag' => 'KIT-ENG', 'name' => 'Kit ENG', 'home_location_id' => $location->id,
            'description' => 'Valise de reportage', 'is_indivisible' => true,
        ]);
        $kit->equipmentItems()->attach([$tripod->id, $camera->id]);
        $upcoming = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Match de samedi', 'requested_by_id' => $this->manager->id, 'responsible_user_id' => $this->manager->id,
            'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(3),
        ]);
        $upcoming->items()->create(['equipment_item_id' => $camera->id, 'source_kit_id' => $kit->id, 'source_kit_name' => $kit->name]);
        $past = Reservation::factory()->for($this->station)->completed()->create(['starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(4)]);
        $past->items()->create(['equipment_item_id' => $camera->id, 'source_kit_id' => $kit->id, 'source_kit_name' => $kit->name, 'status' => 'returned']);
        $withoutKit = Reservation::factory()->for($this->station)->approved()->create();
        $withoutKit->items()->create(['equipment_item_id' => $camera->id]);

        Model::preventLazyLoading();

        try {
            $this->actingAs($this->manager)->get(route('kits.show', $kit))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('kits/Show')
                    ->where('kit.asset_tag', 'KIT-ENG')
                    ->where('kit.name', 'Kit ENG')
                    ->where('kit.is_indivisible', true)
                    ->where('kit.home_location.name', 'Cage principale')
                    ->where('kit.vehicle', null)
                    ->has('kit.equipment_items', 2)
                    ->where('kit.equipment_items.0.asset_tag', 'CAM-001')
                    ->where('kit.equipment_items.0.current_location.name', 'Cage principale')
                    ->where('kit.equipment_items.0.custody_status', 'available')
                    ->where('kit.equipment_items.1.lifecycle_status', 'maintenance')
                    ->missing('kit.equipment_items.0.purchase_price_cents')
                    ->missing('kit.equipment_items.0.supplier')
                    ->where('timezone', 'Europe/Zurich')
                    ->where('qrCode', app(QrCodeGenerator::class)->dataUri(route('scan.kits.show', $kit)))
                    ->where('vehicleUrl', null)
                    ->has('upcomingReservations', 1)
                    ->where('upcomingReservations.0.id', $upcoming->id)
                    ->where('upcomingReservations.0.title', 'Match de samedi')
                    ->where('upcomingReservations.0.status', 'approved')
                    ->where('upcomingReservations.0.can_view_details', true)
                    ->where('upcomingReservations.0.responsible_user.name', $this->manager->name)
                    ->where('permissions', ['update' => true, 'restore' => false, 'printLabels' => true])
                    ->has('equipment', 2)
                    ->where('equipment.0', [
                        'id' => $camera->id, 'asset_tag' => 'CAM-001', 'name' => 'Caméra', 'thumbnail_url' => null,
                        'kit' => ['id' => $kit->id, 'name' => 'Kit ENG'],
                    ])
                    ->has('locations', 1)
                    ->has('checkoutCart'));
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_members_see_the_kit_without_management_data_or_other_peoples_reservations(): void
    {
        $member = $this->createStationMember($this->station);
        $item = EquipmentItem::factory()->for($this->station)->create(['replacement_value_cents' => 500000]);
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($item);
        $reservation = Reservation::factory()->for($this->station)->approved()->create(['title' => 'Tournage confidentiel']);
        $reservation->items()->create(['equipment_item_id' => $item->id, 'source_kit_id' => $kit->id, 'source_kit_name' => $kit->name]);

        $this->actingAs($member)->get(route('kits.show', $kit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('kits/Show')
                ->where('permissions', ['update' => false, 'restore' => false, 'printLabels' => false])
                ->where('equipment', [])
                ->where('locations', [])
                ->missing('kit.equipment_items.0.replacement_value_cents')
                ->where('upcomingReservations.0.title', 'Réservé')
                ->where('upcomingReservations.0.can_view_details', false)
                ->where('upcomingReservations.0.responsible_user', null)
                ->etc());
    }

    public function test_the_kit_page_is_station_scoped_and_requires_the_view_permission(): void
    {
        $kit = Kit::factory()->for($this->station)->create();
        $foreign = Kit::factory()->for($this->createStation())->create();
        $member = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($member, KitPolicy::VIEW);

        $this->actingAs($this->manager)->get(route('kits.show', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->get('/kits/not-a-ulid')->assertNotFound();
        $this->actingAs($member)->get(route('kits.show', $kit))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('kits.show', $kit))->assertRedirect(route('dashboard'));
    }

    public function test_a_vehicle_loadout_kit_links_to_its_vehicle_when_the_vehicle_page_exists(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(2)->create(['plate' => 'VD 123 456']);
        $kit = $vehicle->refresh()->kit;
        $this->assertInstanceOf(Kit::class, $kit);

        $this->actingAs($this->manager)->get(route('kits.show', $kit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kit.is_indivisible', true)
                ->where('kit.vehicle.plate', 'VD 123 456')
                ->where('vehicleUrl', Route::has('vehicles.show') ? route('vehicles.show', $vehicle, absolute: false) : null)
                ->etc());

        if (! Route::has('vehicles.show')) {
            Route::get('vehicles/{vehicle}', fn () => null)->name('vehicles.show');
            Route::getRoutes()->refreshNameLookups();

            $this->get(route('kits.show', $kit))
                ->assertInertia(fn (Assert $page) => $page->where('vehicleUrl', '/vehicles/'.$vehicle->id)->etc());
        }
    }

    public function test_archived_kits_stay_viewable_and_offer_the_restore_action(): void
    {
        $kit = Kit::factory()->for($this->station)->create(['archived_at' => now()]);

        $this->actingAs($this->manager)->get(route('kits.show', $kit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.update', false)
                ->where('permissions.restore', true)
                ->where('equipment', [])
                ->etc());

        $this->actingAs($this->createStationMember($this->station))->get(route('kits.show', $kit))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.restore', false)->etc());
    }

    public function test_the_kit_page_has_a_server_owned_title_french_copy_and_links(): void
    {
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit lumière']);
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));
        $head = implode("\n", $this->actingAs($this->manager)
            ->get(route('kits.show', $kit), [Header::INERTIA => 'true', Header::VERSION => $version ?? ''])
            ->assertOk()
            ->json('props.'.HeadManager::INERTIA_PROP));

        $this->assertStringContainsString('>Kit lumière - ', $head);

        $show = (string) file_get_contents(resource_path('js/pages/kits/Show.vue'));
        $index = (string) file_get_contents(resource_path('js/pages/kits/Index.vue'));
        $equipmentIndex = (string) file_get_contents(resource_path('js/pages/equipment/Index.vue'));
        $equipmentShow = (string) file_get_contents(resource_path('js/pages/equipment/Show.vue'));

        foreach (['Éléments du kit', 'Kit indivisible', 'Emplacement habituel', 'Réservations en cours et à venir', 'Dotation fixe du véhicule', 'equipmentShow(item.id)', ':src="qrCode"', '<KitFormDialog', 'Restaurer le'] as $needle) {
            $this->assertStringContainsString($needle, $show);
        }

        $this->assertStringNotContainsString('<Head', $show);
        $this->assertStringContainsString('KitController.show(kit.id)', $index);
        $this->assertStringContainsString('Indivisible', $index);
        $this->assertStringContainsString('KitController.show(item.kits[0].id)', $equipmentIndex);
        $this->assertStringContainsString('KitController.show(equipmentItem.kits[0].id)', $equipmentShow);
    }
}
