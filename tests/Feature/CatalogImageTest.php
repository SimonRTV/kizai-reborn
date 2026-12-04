<?php

namespace Tests\Feature;

use App\Actions\Equipment\SaveEquipmentItem;
use App\Actions\Media\DeleteMedia;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Media;
use App\Models\Station;
use App\Models\User;
use App\Policies\MediaPolicy;
use App\Policies\RolePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class CatalogImageTest extends TestCase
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

    public function test_equipment_images_are_stored_privately_and_exposed_on_catalog_screens(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-IMAGE',
            'name' => 'Camera with image',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('camera.jpg', 1200, 800),
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->with('attachments')->sole();
        $media = $equipment->attachments->sole();

        $this->assertSame('private', $media->visibility);
        $this->assertSame(['catalogue'], $media->tags);
        $this->assertSame('Camera with image', $media->title);
        $this->assertSame('media', $media->disk);
        Storage::disk('media')->assertExists($media->path);
        $this->assertNotNull($equipment->image_url);
        $this->assertStringStartsWith(route('equipment.image', $equipment, absolute: false).'?v=', $equipment->image_url);
        $this->assertStringContainsString('size=thumb', (string) $equipment->thumbnail_url);

        $this->get(route('equipment.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('equipment.data.0.image_url', $equipment->image_url)
                ->etc());

        $this->get($equipment->image_url)
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeader('cache-control', 'immutable, max-age=31536000, private');

        $this->get($equipment->thumbnail_url)
            ->assertOk()
            ->assertHeader('cache-control', 'immutable, max-age=31536000, private');

        // Without the cache-buster the response is never stored: only versioned URLs are immutable.
        $this->get(route('equipment.image', $equipment))
            ->assertOk()
            ->assertHeader('cache-control', 'no-store, private');

        // A version that does not name the current image (stale page, forged link) is never cached either.
        $this->get(route('equipment.image', ['equipment_item' => $equipment, 'v' => 'stale']))
            ->assertOk()
            ->assertHeader('cache-control', 'no-store, private');
    }

    public function test_replacing_and_removing_an_equipment_image_cleans_up_the_previous_file(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-REPLACE',
            'name' => 'Camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('old.jpg', 800, 600),
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->sole();
        $oldMedia = $equipment->attachments()->sole();

        $this->post(route('equipment.update', $equipment), [
            '_method' => 'put',
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'condition' => $equipment->condition->value,
            'image' => UploadedFile::fake()->image('replacement.webp', 800, 800),
        ])->assertSessionHasNoErrors();

        $replacement = $equipment->attachments()->sole();

        $this->assertNotSame($oldMedia->id, $replacement->id);
        $this->assertNull(Media::query()->find($oldMedia->id));
        Storage::disk('media')->assertMissing($oldMedia->path);
        Storage::disk('media')->assertExists($replacement->path);
        $this->assertSame('image/webp', $replacement->mime_type);

        $this->post(route('equipment.update', $equipment), [
            '_method' => 'put',
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'condition' => $equipment->condition->value,
            'remove_image' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($equipment->attachments()->exists());
        $this->assertNull($equipment->fresh()?->image_url);
        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_kit_images_appear_in_kit_lists_and_can_be_removed(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-IMAGE',
            'name' => 'Image kit',
            'equipment_item_ids' => [$equipment->id],
            'image' => UploadedFile::fake()->image('kit.png', 1200, 800),
        ])->assertSessionHasNoErrors();

        $kit = Kit::query()->sole();
        $media = $kit->attachments()->sole();
        Storage::disk('media')->assertExists($media->path);

        $this->get(route('kits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kits.0.image_url', $kit->image_url)
                ->etc());
        $this->assertStringStartsWith(route('kits.image', $kit, absolute: false).'?v=', (string) $kit->image_url);

        $this->get((string) $kit->image_url)
            ->assertOk()
            ->assertHeader('content-type', 'image/png');

        $this->post(route('kits.update', $kit), [
            '_method' => 'put',
            'asset_tag' => $kit->asset_tag,
            'name' => $kit->name,
            'equipment_item_ids' => [$equipment->id],
            'remove_image' => '1',
        ])->assertSessionHasNoErrors();

        Storage::disk('media')->assertMissing($media->path);
        $this->assertFalse($kit->attachments()->exists());
        $this->assertNull($kit->fresh()?->image_url);
    }

    /**
     * Depends on P4 (`checkouts.lookup`).
     */
    public function test_kit_images_appear_in_checkout_search_results(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)->post(route('kits.store'), [
            'asset_tag' => 'KIT-IMAGE',
            'name' => 'Image kit',
            'equipment_item_ids' => [$equipment->id],
            'image' => UploadedFile::fake()->image('kit.png', 1200, 800),
        ])->assertSessionHasNoErrors();

        $kit = Kit::query()->sole();

        $this->getJson(route('checkouts.lookup', ['search' => 'KIT-IMAGE']))
            ->assertOk()
            ->assertJsonPath('results.0.image_url', $kit->image_url);
    }

    public function test_catalog_uploads_reject_unsupported_image_formats(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-SVG',
            'name' => 'Unsafe image',
            'condition' => 'good',
            'image' => UploadedFile::fake()->create('camera.svg', 20, 'image/svg+xml'),
        ])->assertSessionHasErrors('image');

        $this->assertFalse(EquipmentItem::query()->exists());
        $this->assertSame([], Storage::disk('media')->allFiles());
        $this->assertSame(0, Media::query()->count());
    }

    public function test_catalog_uploads_reject_images_over_twelve_million_pixels(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-HUGE',
            'name' => 'Huge image',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('huge.jpg', 4100, 3000),
        ])->assertSessionHasErrors(['image' => 'L’image doit contenir au maximum 12 millions de pixels.']);

        $this->assertFalse(EquipmentItem::query()->exists());
    }

    public function test_a_rolled_back_save_leaves_no_stored_image(): void
    {
        try {
            DB::transaction(function (): void {
                app(SaveEquipmentItem::class)->handle($this->station, $this->manager, [
                    'asset_tag' => 'CAM-ROLLBACK',
                    'name' => 'Rolled back camera',
                    'condition' => 'good',
                    'image' => UploadedFile::fake()->image('camera.jpg', 640, 480),
                ]);

                throw new RuntimeException('Simulated failure after the save.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure after the save.', $exception->getMessage());
        }

        $this->assertFalse(EquipmentItem::query()->exists());
        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_catalog_images_are_visible_to_station_members_without_media_permissions(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-SHARED',
            'name' => 'Shared camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('camera.jpg', 640, 480),
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->sole();
        $media = $equipment->attachments()->sole();
        $member = $this->createStationMember($this->station);

        $this->actingAs($member)->get((string) $equipment->image_url)->assertOk();
        $this->actingAs($member)->get(route('media-files.thumbnail', $media))->assertNotFound();
    }

    public function test_catalog_images_are_hidden_from_users_of_another_station(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-PRIVATE',
            'name' => 'Private camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('camera.jpg', 640, 480),
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->sole();
        $otherUser = $this->createStationMember($this->createStation());

        $this->actingAs($otherUser)
            ->get(route('equipment.image', $equipment))
            ->assertNotFound();
    }

    public function test_items_without_an_image_have_no_image_url_and_return_404(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->assertNull($equipment->image_url);
        $this->actingAs($this->manager)->get(route('equipment.image', $equipment))->assertNotFound();
    }

    public function test_attached_catalog_images_cannot_be_deleted_from_the_media_library(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-LOCKED',
            'name' => 'Locked camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('camera.jpg', 640, 480),
        ])->assertSessionHasNoErrors();

        $media = EquipmentItem::query()->sole()->attachments()->sole();

        $this->expectException(ValidationException::class);

        app(DeleteMedia::class)->handle($media);
    }

    public function test_a_failed_clean_up_of_the_replaced_image_does_not_fail_the_committed_save(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-CLEANUP',
            'name' => 'Camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('old.jpg', 640, 480),
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->sole();
        $oldMedia = $equipment->attachments()->sole();

        $this->mock(DeleteMedia::class)
            ->shouldReceive('handle')
            ->once()
            ->andThrow(new RuntimeException('Unable to delete the files.'));

        $this->post(route('equipment.update', $equipment), [
            '_method' => 'put',
            'asset_tag' => $equipment->asset_tag,
            'name' => 'Renamed camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('new.jpg', 640, 480),
        ])->assertRedirect(route('equipment.show', $equipment))->assertSessionHasNoErrors();

        $this->assertSame('Renamed camera', $equipment->fresh()?->name);
        $this->assertNotSame($oldMedia->id, $equipment->attachments()->sole()->id);
    }

    public function test_catalog_images_cannot_be_changed_through_the_media_library_outside_their_station(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-LIBRARY',
            'name' => 'Camera',
            'condition' => 'good',
            'image' => UploadedFile::fake()->image('camera.jpg', 640, 480),
        ])->assertSessionHasNoErrors();
        $media = EquipmentItem::query()->sole()->attachments()->sole();

        $administrator = User::factory()->create();
        $administrator->assignRole(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web'));

        $this->actingAs($administrator)
            ->get(route('media.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('media.data.0.id', $media->id)
                ->where('media.data.0.can.update', false)
                ->where('media.data.0.can.delete', false));
        $this->put(route('media.update', $media), ['title' => 'Piratée', 'visibility' => 'public'])->assertForbidden();
        $this->post(route('media.replace', $media), ['file' => UploadedFile::fake()->image('other.jpg', 640, 480)])->assertForbidden();
        $this->patch(route('media.bulk'), ['ids' => [$media->id], 'action' => 'public'])->assertForbidden();
        $this->patch(route('media.bulk'), ['ids' => [$media->id], 'action' => 'move', 'folder_id' => null])->assertForbidden();

        $this->manager->givePermissionTo(MediaPolicy::PERMISSIONS);
        $otherStation = $this->createStation();
        $this->attachToStation($this->manager, $otherStation, 'manager');
        $this->manager->forceFill(['current_station_id' => $otherStation->id])->save();

        $this->actingAs($this->manager->fresh())
            ->put(route('media.update', $media), ['title' => 'Ailleurs', 'visibility' => 'public'])
            ->assertForbidden();

        $this->manager->forceFill(['current_station_id' => $this->station->id])->save();
        $this->actingAs($this->manager->fresh())
            ->put(route('media.update', $media), ['title' => 'Caméra principale', 'visibility' => 'private'])
            ->assertSessionHasNoErrors();

        $media->refresh();
        $this->assertSame('Caméra principale', $media->title);
        $this->assertSame('private', $media->visibility);
    }
}
