<?php

namespace Tests\Feature;

use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentIssueReportTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Queue::fake();
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['name' => 'Studio Nord']);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->member = $this->createStationMember($this->station, userAttributes: ['name' => 'Marie Membre']);
    }

    public function test_a_member_reports_a_problem_without_changing_the_equipment_state(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-7',
            'name' => 'Caméra FX6',
            'lifecycle_status' => 'active',
            'custody_status' => 'checked_out',
            'condition' => 'good',
        ]);

        $this->actingAs($this->member)
            ->from(route('equipment.show', $equipment))
            ->post(route('equipment.issues.store', $equipment), [
                'type' => 'damage',
                'description' => 'Écran LCD fissuré dans le coin supérieur.',
            ])
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Problème signalé. Les responsables de la station sont prévenus.',
            ]);

        $issue = EquipmentIssue::query()->sole();
        $equipment->refresh();

        $this->assertSame('damage', $issue->type->value);
        $this->assertSame('open', $issue->status->value);
        $this->assertSame($this->member->id, $issue->opened_by_id);
        $this->assertSame($this->station->id, $issue->station_id);
        $this->assertSame('Écran LCD fissuré dans le coin supérieur.', $issue->description);
        $this->assertNull($issue->reservation_id);
        $this->assertSame('active', $equipment->lifecycle_status->value);
        $this->assertSame('checked_out', $equipment->custody_status->value);
        $this->assertSame('good', $equipment->condition->value);

        $ledgerEntry = LedgerEntry::query()->sole();
        $ledgerItem = $ledgerEntry->items->sole();

        $this->assertSame('issue.opened', $ledgerEntry->event_type->value);
        $this->assertSame('Problème signalé pour CAM-7', $ledgerEntry->summary);
        $this->assertSame($this->member->id, $ledgerEntry->actor_user_id);
        $this->assertSame([
            'description' => 'Écran LCD fissuré dans le coin supérieur.',
            'issue_type' => 'damage',
            'issue_id' => $issue->id,
            'reported' => true,
        ], $ledgerEntry->payload);
        $this->assertSame($ledgerItem->before_state, $ledgerItem->after_state);
        $this->assertSame('active', $ledgerItem->after_state['lifecycle_status']);
    }

    public function test_the_managers_are_notified_but_not_the_reporter(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $otherMember = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-2', 'name' => 'Micro HF']);

        $this->actingAs($this->member)
            ->post(route('equipment.issues.store', $equipment), ['type' => 'maintenance', 'description' => 'Grésille à fort volume.'])
            ->assertSessionHasNoErrors();

        $notifications = DatabaseNotification::query()->get();
        $issue = EquipmentIssue::query()->sole();

        $this->assertEqualsCanonicalizing(
            [$this->manager->id, $owner->id],
            $notifications->pluck('notifiable_id')->map(fn (mixed $id): int => (int) $id)->all(),
        );
        $this->assertSame(0, $otherMember->notifications()->count());

        foreach ($notifications as $notification) {
            $this->assertSame('equipment', $notification->data['category']);
            $this->assertSame('equipment_issue_reported', $notification->data['kind']);
            $this->assertSame('Problème signalé sur du matériel', $notification->data['title']);
            $this->assertSame('[Studio Nord] Marie Membre signale un problème sur MIC-2 · Micro HF.', $notification->data['body']);
            $this->assertSame('/issues?status=open', $notification->data['action_path']);
            $this->assertSame($issue->id, $notification->data['issue_id']);
            $this->assertSame($this->station->id, $notification->data['station_id']);
        }

        $this->actingAs($this->manager)
            ->get(route('notifications.open', $notifications->firstWhere('notifiable_id', $this->manager->id)->id))
            ->assertRedirect('/issues?status=open');
    }

    public function test_a_second_report_completes_the_open_issue_instead_of_opening_a_duplicate(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LGT-1']);
        $existing = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            'type' => 'damage',
            'description' => 'Volet tordu.',
        ]);

        $this->actingAs($this->member)
            ->post(route('equipment.issues.store', $equipment), ['type' => 'maintenance', 'description' => 'Le ventilateur fait du bruit.'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Signalement ajouté à l’incident déjà ouvert pour ce matériel. Les responsables sont prévenus.',
            ]);

        $issue = EquipmentIssue::query()->sole();

        $this->assertSame($existing->id, $issue->id);
        $this->assertSame('damage', $issue->type->value);
        $this->assertSame($this->manager->id, $issue->opened_by_id);
        $this->assertSame("Volet tordu.\n\nSignalement de Marie Membre (Maintenance) : Le ventilateur fait du bruit.", $issue->description);
        $this->assertSame($existing->id, LedgerEntry::query()->sole()->payload['existing_issue_id']);
        $this->assertSame(
            '[Studio Nord] Marie Membre complète le signalement en cours pour LGT-1 · '.$equipment->name.'.',
            $this->manager->notifications()->sole()->data['body'],
        );
    }

    public function test_a_report_never_lands_on_a_preventive_work_order_or_a_resolved_issue(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forItem($equipment)->create();
        EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'description' => 'Révision annuelle',
        ]);
        EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'type' => 'damage',
            'status' => 'resolved',
            'resolved_at' => now(),
            'description' => 'Ancien dommage.',
        ]);

        $this->actingAs($this->member)
            ->post(route('equipment.issues.store', $equipment), ['type' => 'missing', 'description' => 'Introuvable sur l’étagère.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, EquipmentIssue::query()->count());
        $reported = EquipmentIssue::query()->latest('id')->firstOrFail();
        $this->assertSame('missing', $reported->type->value);
        $this->assertSame('Introuvable sur l’étagère.', $reported->description);
        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
    }

    public function test_a_report_needs_a_known_type_and_a_description(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->member)
            ->post(route('equipment.issues.store', $equipment), ['type' => 'preventive', 'description' => ''])
            ->assertSessionHasErrors([
                'type' => 'Choisissez le type de problème.',
                'description' => 'Décrivez le problème constaté.',
            ]);

        $this->post(route('equipment.issues.store', $equipment), ['type' => 'damage', 'description' => str_repeat('a', 4001)])
            ->assertSessionHasErrors('description');

        $this->assertTrue(EquipmentIssue::query()->doesntExist());
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_retired_equipment_cannot_be_reported(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired']);

        $this->actingAs($this->member)
            ->post(route('equipment.issues.store', $equipment), ['type' => 'damage', 'description' => 'Cassé.'])
            ->assertSessionHasErrors(['equipment' => 'Ce matériel est retiré du service : aucun problème ne peut plus être signalé.']);

        $this->assertTrue(EquipmentIssue::query()->doesntExist());
    }

    public function test_reporting_is_scoped_to_the_station_and_needs_the_permission(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();
        $outsider = $this->createStationMember($this->createStation());
        $withoutPermission = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($withoutPermission, EquipmentIssuePolicy::REPORT);
        $payload = ['type' => 'damage', 'description' => 'Cassé.'];

        $this->post(route('equipment.issues.store', $equipment), $payload)->assertRedirect(route('login'));
        $this->actingAs($this->member)->post(route('equipment.issues.store', $foreign), $payload)->assertNotFound();
        $this->actingAs($outsider)->post(route('equipment.issues.store', $equipment), $payload)->assertNotFound();
        $this->actingAs($withoutPermission)->post(route('equipment.issues.store', $equipment), $payload)->assertForbidden();

        $this->assertTrue(EquipmentIssue::query()->doesntExist());
    }

    public function test_the_equipment_page_tells_who_may_report_a_problem(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $withoutPermission = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($withoutPermission, EquipmentIssuePolicy::REPORT);

        $this->actingAs($this->member)->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('permissions.reportIssue', true));

        $this->actingAs($withoutPermission)->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('permissions.reportIssue', false));
    }
}
