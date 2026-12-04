<?php

namespace Tests\Feature\Material;

use App\Actions\Media\ServeStationMedia;
use App\Actions\Permissions\SyncPolicyPermissions;
use App\Models\ConditionReport;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Media;
use App\Models\Page;
use App\Models\User;
use App\Policies\MediaPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class MaterialMediaIntegrationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        app(SyncPolicyPermissions::class)->handle();
    }

    private function libraryQueryCount(User $user): int
    {
        $this->actingAs($user)->get(route('media.index'))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get(route('media.index'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function librarian(): User
    {
        $role = Role::create(['name' => 'Librarian '.fake()->uuid(), 'guard_name' => 'web']);
        $role->syncPermissions(MediaPolicy::PERMISSIONS);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_media_attached_to_ulid_equipment_and_kits_round_trips(): void
    {
        $equipment = EquipmentItem::factory()->create();
        $kit = Kit::factory()->create();
        $media = Media::factory()->create();

        $equipment->attachments()->attach($media);
        $kit->attachments()->attach($media);

        $this->assertSame([$media->id], $equipment->fresh()?->attachments->pluck('id')->all());
        $this->assertSame([$media->id], $kit->fresh()?->attachments->pluck('id')->all());
        $this->assertSame([$equipment->id], $media->equipmentItems->pluck('id')->all());
        $this->assertSame([$kit->id], $media->kits->pluck('id')->all());
        $this->assertDatabaseHas('media_attachments', ['media_id' => $media->id, 'attachable_type' => EquipmentItem::class, 'attachable_id' => $equipment->id]);
    }

    public function test_integer_keyed_page_attachments_still_work(): void
    {
        $page = Page::factory()->create();
        $media = Media::factory()->create();

        $page->attachments()->attach($media);

        $this->assertSame([$media->id], $page->fresh()?->attachments->pluck('id')->all());
        $this->assertSame([$page->id], $media->pages->pluck('id')->all());
    }

    public function test_catalog_image_urls_are_null_without_image_or_route_and_relative_otherwise(): void
    {
        $equipment = EquipmentItem::factory()->create();
        $kit = Kit::factory()->create();

        $this->assertNull($equipment->image_url);
        $this->assertNull($equipment->toArray()['thumbnail_url']);

        $media = Media::factory()->create();
        $equipment->attachments()->attach($media);
        $kit->attachments()->attach($media);
        $equipment->load('attachments');
        $kit->load('attachments');
        $version = $media->updated_at?->timestamp;

        $this->assertSame("/equipment/{$equipment->id}/image?v={$version}", $equipment->image_url);
        $this->assertSame("/equipment/{$equipment->id}/image?v={$version}&size=thumb", $equipment->thumbnail_url);
        $this->assertSame("/kits/{$kit->id}/image?v={$version}", $kit->toArray()['image_url']);
        $this->assertSame("/kits/{$kit->id}/image?v={$version}&size=thumb", $kit->toArray()['thumbnail_url']);

        Route::setRoutes(new RouteCollection);

        $this->assertNull($equipment->image_url, 'No URL while the image route is not registered.');
        $this->assertNull($kit->thumbnail_url, 'No URL while the image route is not registered.');
    }

    public function test_evidence_is_hidden_from_the_library_while_catalog_images_are_listed_with_usages(): void
    {
        $librarian = $this->librarian();
        $equipment = EquipmentItem::factory()->create(['asset_tag' => 'CAM-1', 'name' => 'Caméra']);
        $catalogImage = Media::factory()->create(['uploaded_by' => $librarian->id, 'title' => 'Catalogue']);
        $evidence = Media::factory()->create(['uploaded_by' => $librarian->id, 'title' => 'Preuve', 'tags' => ['preuve']]);
        $equipment->attachments()->attach($catalogImage);
        ConditionReport::factory()->create()->attachments()->attach($evidence);

        $this->actingAs($librarian)->get(route('media.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('media.data', 1)
            ->where('media.data.0.id', $catalogImage->id)
            ->where('media.data.0.usages.0.id', $equipment->id)
            ->where('media.data.0.usages.0.title', 'CAM-1 · Caméra')
            ->where('media.data.0.usages.0.url', "/equipment/{$equipment->id}")
            ->where('stats.count', 1)
            ->where('tags', []));
    }

    public function test_evidence_media_cannot_be_updated_or_deleted_even_by_its_uploader(): void
    {
        $librarian = $this->librarian();
        $evidence = Media::factory()->create(['uploaded_by' => $librarian->id]);
        $ordinary = Media::factory()->create(['uploaded_by' => $librarian->id]);
        ConditionReport::factory()->create()->attachments()->attach($evidence);

        $this->assertTrue($evidence->isEvidence());
        $this->assertFalse($librarian->can('update', $evidence));
        $this->assertFalse($librarian->can('delete', $evidence));
        $this->assertFalse($librarian->can('view', $evidence));
        $this->assertTrue($librarian->can('view', $ordinary));
        $this->assertTrue($librarian->can('update', $ordinary));
        $this->assertTrue($librarian->can('delete', $ordinary));

        $this->actingAs($librarian)->put(route('media.update', $evidence), ['title' => 'Modifiée', 'visibility' => 'public'])->assertForbidden();
        $this->patch(route('media.bulk'), ['ids' => [$evidence->id], 'action' => 'public'])->assertForbidden();
        $this->assertSame('private', $evidence->fresh()?->visibility);
    }

    public function test_library_permissions_do_not_query_per_row(): void
    {
        $librarian = $this->librarian();
        Media::factory()->count(2)->create(['uploaded_by' => $librarian->id]);
        $fewRowsQueries = $this->libraryQueryCount($librarian);

        Media::factory()->count(6)->create(['uploaded_by' => $librarian->id]);

        $this->assertSame($fewRowsQueries, $this->libraryQueryCount($librarian));
    }

    public function test_serve_station_media_streams_inline_with_hardened_headers(): void
    {
        $media = Media::factory()->create(['original_name' => 'camera.png', 'mime_type' => 'image/png', 'path' => 'abc/original.png', 'thumbnail_path' => 'abc/thumbnail.jpg']);
        Storage::disk('media')->put('abc/original.png', 'png-bytes');
        Storage::disk('media')->put('abc/thumbnail.jpg', 'jpg-bytes');

        $original = $this->createTestResponse(app(ServeStationMedia::class)->handle($media), request());
        $original->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('inline', (string) $original->headers->get('Content-Disposition'));
        $this->assertSame('png-bytes', $original->streamedContent());

        $thumbnail = $this->createTestResponse(app(ServeStationMedia::class)->handle($media, thumbnail: true), request());
        $thumbnail->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('jpg-bytes', $thumbnail->streamedContent());
    }

    public function test_serve_station_media_falls_back_to_the_original_without_a_thumbnail(): void
    {
        $media = Media::factory()->create(['mime_type' => 'image/png', 'path' => 'def/original.png', 'thumbnail_path' => null]);
        Storage::disk('media')->put('def/original.png', 'png-bytes');

        $response = $this->createTestResponse(app(ServeStationMedia::class)->handle($media, thumbnail: true), request());

        $this->assertSame('png-bytes', $response->streamedContent());
    }

    public function test_serve_station_media_returns_404_when_the_file_is_missing(): void
    {
        $media = Media::factory()->create();

        $this->expectException(NotFoundHttpException::class);

        app(ServeStationMedia::class)->handle($media);
    }
}
