<?php

namespace Tests\Feature;

use App\Actions\Navigation\BuildMaterialNavigation;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentIssueAssignmentTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $technician;

    private User $colleague;

    private User $member;

    private EquipmentIssue $issue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['name' => 'Studio Nord']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->technician = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Maxime Technicien']);
        $this->colleague = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Chloé Collègue']);
        $this->member = $this->createStationMember($this->station, userAttributes: ['name' => 'Paul Membre']);
        $equipment = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'CAM-7', 'name' => 'Caméra']);
        $this->issue = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            'type' => 'damage',
        ]);
    }

    public function test_a_manager_assigns_members_who_are_notified_once(): void
    {
        $this->actingAs($this->manager)
            ->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->technician->id]])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Responsables de l’incident mis à jour.']);

        $this->assertSame([$this->technician->id], $this->issue->assignees()->pluck('users.id')->all());
        $notification = $this->notificationsFor($this->technician)->sole();
        $this->assertSame('Incident assigné', $notification->data['title']);
        $this->assertSame('[Studio Nord] Manon Responsable vous a assigné l’incident « Dommage » concernant CAM-7 · Caméra.', $notification->data['body']);
        $this->assertSame('/issues?assigned=me', $notification->data['action_path']);
        $this->assertSame('equipment_issue_assigned', $notification->data['kind']);
        $this->assertSame(1, LedgerEntry::query()->where('event_type', LedgerEventType::IssueUpdated)->count());

        // Adding a second member notifies only the newcomer; the same list again changes nothing.
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->technician->id, $this->colleague->id]])->assertSessionHasNoErrors();
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->colleague->id, $this->technician->id]])->assertSessionHasNoErrors();

        $this->assertCount(1, $this->notificationsFor($this->technician));
        $this->assertCount(1, $this->notificationsFor($this->colleague));
        $this->assertSame(2, LedgerEntry::query()->where('event_type', LedgerEventType::IssueUpdated)->count());

        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => []])
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Incident sans responsable.']);
        $this->assertSame(0, $this->issue->assignees()->count());
    }

    public function test_assigning_maintenance_work_uses_the_maintenance_wording(): void
    {
        $this->issue->update(['type' => 'maintenance']);
        $preventive = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'VAN-2', 'name' => 'Fourgon'])->id,
            'opened_by_id' => $this->manager->id,
            'type' => 'preventive',
        ]);

        $this->actingAs($this->manager)
            ->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->technician->id]])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Responsables de la maintenance mis à jour.']);
        $this->put(route('issues.assignees.update', $preventive), ['assignee_ids' => [$this->colleague->id]])
            ->assertSessionHasNoErrors();

        $notification = $this->notificationsFor($this->technician)->sole();
        $this->assertSame('Maintenance assignée', $notification->data['title']);
        $this->assertSame('[Studio Nord] Manon Responsable vous a assigné la maintenance de CAM-7 · Caméra.', $notification->data['body']);
        $this->assertSame('/issues?assigned=me', $notification->data['action_path']);
        $this->assertSame('equipment_issue_assigned', $notification->data['kind']);
        $this->assertSame(
            '[Studio Nord] Manon Responsable vous a assigné l’entretien préventif de VAN-2 · Fourgon.',
            $this->notificationsFor($this->colleague)->sole()->data['body'],
        );
        $this->assertSame(
            ['Responsables de la maintenance mis à jour pour CAM-7', 'Responsables de la maintenance mis à jour pour VAN-2'],
            LedgerEntry::query()->where('event_type', LedgerEventType::IssueUpdated)->orderBy('id')->pluck('summary')->all(),
        );

        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => []])
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Maintenance sans responsable.']);

        $this->issue->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->technician->id]])
            ->assertSessionHasErrors(['assignee_ids' => 'Seule une maintenance en cours peut être assignée.']);
    }

    public function test_the_issue_queue_shows_assignees_and_filters_my_issues(): void
    {
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create()->id,
            'opened_by_id' => $this->manager->id,
        ]);
        $this->issue->assignees()->attach($this->manager->id, ['assigned_by_id' => $this->manager->id]);

        $this->actingAs($this->manager)
            ->get(route('issues.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('issues.data', 2)
                ->where('assigned', null)
                ->where('members', fn (Collection $members): bool => $members->pluck('name')->all() === ['Chloé Collègue', 'Manon Responsable', 'Maxime Technicien', 'Paul Membre']));

        $this->get(route('issues.index', ['assigned' => 'me']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('issues.data', 1)
                ->where('issues.data.0.id', $this->issue->id)
                ->where('issues.data.0.assignees', [['id' => $this->manager->id, 'name' => 'Manon Responsable']])
                ->where('assigned', 'me'));
    }

    public function test_only_active_members_who_may_view_incidents_can_be_assigned(): void
    {
        $outsider = $this->createStationMember($this->createStation(), 'manager');
        $disabled = $this->createStationMember($this->station, userAttributes: ['disabled_at' => now()]);
        $blind = $this->createStationMember($this->station, userAttributes: ['name' => 'Bruno Sans Accès']);
        $this->revokeMaterialPermission($blind, EquipmentIssuePolicy::VIEW);

        foreach ([$outsider, $disabled, $blind] as $user) {
            $this->actingAs($this->manager)
                ->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$user->id]])
                ->assertSessionHasErrors(['assignee_ids.0' => 'Seuls les membres actifs de la station autorisés à consulter les incidents peuvent être assignés.']);
        }

        $this->assertSame(0, $this->issue->assignees()->count());
        $this->get(route('issues.index'))
            ->assertInertia(fn (Assert $page) => $page->where('members', fn (Collection $members): bool => ! $members->contains('name', 'Bruno Sans Accès')
                && $members->contains('name', 'Paul Membre')));
    }

    public function test_an_assigned_member_opens_their_incident_read_only(): void
    {
        $theirs = Reservation::factory()->for($this->station)->create(['title' => 'Tournage de Paul', 'requested_by_id' => $this->member->id, 'responsible_user_id' => $this->member->id]);
        $others = Reservation::factory()->for($this->station)->create(['title' => 'Tournage confidentiel']);
        $this->issue->update(['reservation_id' => $others->id, 'cost_cents' => 45_000, 'vendor' => 'Atelier Vidéo']);
        $second = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create()->id,
            'reservation_id' => $theirs->id,
        ]);
        $unassigned = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->inMaintenance()->create()->id,
        ]);

        $this->actingAs($this->member)->get(route('issues.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('issues.data', 0));
        $this->assertFalse($this->member->can('view', $this->issue));
        $this->assertFalse($this->sharedAbilities($this->member)['viewAssignedIssues']);

        $this->actingAs($this->manager)->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->member->id]])->assertSessionHasNoErrors();
        $this->put(route('issues.assignees.update', $second), ['assignee_ids' => [$this->member->id]])->assertSessionHasNoErrors();
        $actionPath = $this->notificationsFor($this->member)->first()->data['action_path'];

        $this->actingAs($this->member->fresh())->get($actionPath)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('issues/Index')
                ->where('seesWholeQueue', false)
                ->where('canManage', false)
                ->where('members', [])
                ->where('outOfService', [])
                ->where('locations', [])
                ->has('issues.data', 2)
                ->where('issues.data', fn (Collection $issues): bool => ! $issues->contains('id', $unassigned->id))
                ->where('issues.data', fn (Collection $issues): bool => $issues->firstWhere('id', $this->issue->id)['reservation'] === null
                    && $issues->firstWhere('id', $this->issue->id)['cost_cents'] === null
                    && $issues->firstWhere('id', $this->issue->id)['vendor'] === 'Atelier Vidéo'
                    && $issues->firstWhere('id', $second->id)['reservation']['title'] === 'Tournage de Paul'));

        // Without the filter in the URL, a member is still limited to their incidents.
        $this->get(route('issues.index', ['status' => 'all']))->assertInertia(fn (Assert $page) => $page->has('issues.data', 2)->where('assigned', 'me'));
        $this->assertTrue($this->member->fresh()->can('view', $this->issue));
        $this->assertFalse($this->member->fresh()->can('view', $unassigned));
        $this->assertTrue($this->sharedAbilities($this->member->fresh())['viewAssignedIssues']);
        $this->assertFalse($this->sharedAbilities($this->manager)['viewAssignedIssues']);

        // Read-only: no resolution, follow-up or assignment.
        $this->patch(route('issues.update', $this->issue), ['condition' => 'good', 'lifecycle_status' => 'active', 'resolution_notes' => 'Réparé.'])->assertForbidden();
        $this->patch(route('issues.details.update', $this->issue), ['note' => 'Vu.'])->assertForbidden();
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => []])->assertForbidden();
        $this->assertSame('open', $this->issue->fresh()->status->value);
    }

    public function test_assignment_is_manager_only_station_scoped_and_limited_to_open_issues(): void
    {
        $this->actingAs($this->createStationMember($this->station))
            ->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->technician->id]])
            ->assertForbidden();

        $foreign = EquipmentIssue::factory()->for($this->createStation())->create();
        $this->actingAs($this->manager)
            ->put(route('issues.assignees.update', $foreign), ['assignee_ids' => []])
            ->assertNotFound();

        $this->issue->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->technician->id]])
            ->assertSessionHasErrors(['assignee_ids' => 'Seul un incident ouvert peut être assigné.']);
    }

    public function test_an_assignee_who_lost_access_does_not_block_reassignment(): void
    {
        $this->actingAs($this->manager)->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->member->id]])->assertSessionHasNoErrors();
        $this->revokeMaterialPermission($this->member, EquipmentIssuePolicy::VIEW);

        $this->get(route('issues.index'))->assertInertia(fn (Assert $page) => $page
            ->where('members', fn (Collection $members): bool => ! $members->contains('id', $this->member->id))
            ->where('issues.data.0.assignees.0.id', $this->member->id));

        // The stale id may still be sent: it is dropped instead of refusing the whole change.
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->member->id, $this->technician->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->technician->id], $this->issue->assignees()->pluck('users.id')->all());

        // A user never assigned and not assignable is still refused.
        $this->put(route('issues.assignees.update', $this->issue), ['assignee_ids' => [$this->member->id]])->assertSessionHasErrors('assignee_ids.0');
    }

    public function test_removing_a_member_from_the_station_drops_their_assignments_there(): void
    {
        $elsewhere = $this->createStation();
        $this->attachToStation($this->member, $elsewhere);
        $otherIssue = EquipmentIssue::factory()->for($elsewhere)->create();
        $otherIssue->assignees()->attach($this->member->id);
        $this->issue->assignees()->attach($this->member->id);

        $this->actingAs($this->manager)->delete(route('station.members.destroy', $this->member))->assertSessionHasNoErrors();

        $this->assertSame(0, $this->issue->assignees()->count());
        $this->assertSame(1, $otherIssue->assignees()->count());
    }

    public function test_deleting_a_user_drops_their_assignments(): void
    {
        $this->issue->assignees()->attach($this->technician->id, ['assigned_by_id' => $this->manager->id]);

        $this->technician->delete();

        $this->assertSame(0, $this->issue->assignees()->count());
    }

    /**
     * @return array<string, bool>
     */
    private function sharedAbilities(User $user): array
    {
        return app(BuildMaterialNavigation::class)->abilities($user);
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    private function notificationsFor(User $user): Collection
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->get()
            ->toBase();
    }
}
