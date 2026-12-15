<?php

namespace Tests\Feature;

use App\Actions\ConditionReports\SerializeConditionReports;
use App\Actions\Permissions\SyncPolicyPermissions;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\Media;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use App\Policies\MediaPolicy;
use App\Policies\RolePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EvidenceMediaTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $borrower;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['self_return_requires_inspection' => false]);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->borrower = $this->createStationMember($this->station, 'member', canSelfService: true);
    }

    public function test_evidence_is_excluded_from_the_media_library_and_immutable_through_media_routes(): void
    {
        [$report, $media] = $this->returnWithEvidence();
        $librarian = $this->librarian();
        $media->update(['uploaded_by' => $librarian->id]);

        $this->actingAs($librarian)
            ->get(route('media.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('media.data', 0));

        $this->put(route('media.update', $media), ['title' => 'Renommée', 'visibility' => 'public'])->assertForbidden();
        $this->delete(route('media.destroy', $media))->assertForbidden();
        $this->patch(route('media.bulk'), ['ids' => [$media->id], 'action' => 'public'])->assertForbidden();

        $this->assertSame('private', $media->fresh()?->visibility);
        $this->assertTrue($report->attachments()->whereKey($media->id)->exists());
        Storage::disk('media')->assertExists($media->path);
    }

    public function test_evidence_is_never_served_through_the_template_file_routes(): void
    {
        [, $media] = $this->returnWithEvidence();
        $administrator = User::factory()->create();
        $administrator->assignRole(Role::findByName(RolePolicy::ADMINISTRATOR_ROLE, 'web'));

        $this->actingAs($administrator)->get(route('media-files.download', $media))->assertNotFound();
        $this->get(route('media-files.thumbnail', $media))->assertNotFound();

        $uploader = User::query()->findOrFail($media->uploaded_by);
        $uploader->givePermissionTo(MediaPolicy::VIEW);
        $this->actingAs($this->manager)->delete(route('station.members.destroy', $uploader))->assertSessionHasNoErrors();
        $this->assertFalse($uploader->fresh()?->belongsToStation($this->station));

        $this->actingAs($uploader->fresh())->get(route('media-files.download', $media))->assertNotFound();
        $this->get(route('media-files.thumbnail', $media))->assertNotFound();
        $this->assertFalse($uploader->fresh()?->can('view', $media));
    }

    public function test_thumbnail_authorization_mirrors_the_original_evidence(): void
    {
        [$report, $media] = $this->returnWithEvidence();
        $thumbnailUrl = route('evidence.show', ['condition_report' => $report, 'media' => $media, 'size' => 'thumb']);

        $this->assertNotNull($media->thumbnail_path);
        $this->actingAs($this->manager)->get($thumbnailUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->borrower)->get($thumbnailUrl)->assertOk();

        $unrelated = $this->createStationMember($this->station);
        $this->actingAs($unrelated)->get($thumbnailUrl)->assertForbidden();

        // A member assigned to the incident opened from the report sees its evidence too.
        $issue = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $report->equipment_item_id,
            'condition_report_id' => $report->id,
        ]);
        $sameEquipment = EquipmentIssue::factory()->for($this->station)->create(['equipment_item_id' => $report->equipment_item_id]);
        $sameEquipment->assignees()->attach($unrelated->id);
        $this->actingAs($unrelated)->get($thumbnailUrl)->assertForbidden();

        $issue->assignees()->attach($unrelated->id);
        $this->actingAs($unrelated)->get($thumbnailUrl)->assertOk();
        $issue->assignees()->detach($unrelated->id);
        $this->actingAs($unrelated)->get($thumbnailUrl)->assertForbidden();
        $issue->assignees()->attach($unrelated->id);
        $this->revokeMaterialPermission($unrelated, EquipmentIssuePolicy::VIEW);
        $this->actingAs($unrelated->fresh())->get($thumbnailUrl)->assertForbidden();

        $outsider = $this->createStationMember($this->createStation(), 'manager');
        $this->actingAs($outsider)->get($thumbnailUrl)->assertNotFound();

        $this->post(route('logout'));
        $this->get($thumbnailUrl)->assertRedirect(route('login'));
    }

    public function test_condition_reports_serialize_photos_for_the_evidence_route(): void
    {
        [$report, $media] = $this->returnWithEvidence();
        $report->load(['actor:id,name', 'location:id,name', 'attachments']);

        $serialized = app(SerializeConditionReports::class)->handle([$report]);

        $this->assertSame([
            'id' => $report->id,
            'phase' => 'return_accepted',
            'phase_label' => 'Retour accepté',
            'condition' => 'damaged_usable',
            'disposition' => 'maintenance',
            'notes' => 'Poignée desserrée.',
            'odometer_km' => null,
            'reported_at' => $report->reported_at->toIso8601String(),
            'actor' => ['id' => $this->borrower->id, 'name' => $this->borrower->name],
            'location' => ['id' => $report->location_id, 'name' => 'Retour'],
            'reservation_item_id' => $report->reservation_item_id,
            'equipment_item_id' => $report->equipment_item_id,
            'equipment_item' => [
                'id' => $report->equipment_item_id,
                'asset_tag' => $report->equipmentItem->asset_tag,
                'name' => $report->equipmentItem->name,
            ],
            'photos' => [['id' => $media->id, 'name' => 'poignee.jpg', 'mime_type' => 'image/jpeg']],
        ], $serialized[0]);
    }

    /**
     * @return array{ConditionReport, Media}
     */
    private function returnWithEvidence(): array
    {
        $location = Location::factory()->for($this->station)->create(['name' => 'Retour']);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['custody_status' => 'checked_out']);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'handoff_mode' => 'self_service',
            'status' => 'checked_out',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), [
            'items' => [[
                'reservation_item_id' => $line->id,
                'condition' => 'damaged_usable',
                'notes' => 'Poignée desserrée.',
                'location_id' => $location->id,
                'photos' => [UploadedFile::fake()->image('poignee.jpg', 640, 480)],
            ]],
        ])->assertSessionHasNoErrors();

        $report = ConditionReport::query()->sole();
        $media = $report->attachments()->sole();

        return [$report, $media];
    }

    private function librarian(): User
    {
        app(SyncPolicyPermissions::class)->handle();
        $role = Role::findOrCreate('Médiathécaire', 'web');
        $role->syncPermissions(MediaPolicy::PERMISSIONS);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }
}
