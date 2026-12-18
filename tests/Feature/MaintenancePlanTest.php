<?php

namespace Tests\Feature;

use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\MaintenancePlanPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class MaintenancePlanTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Queue::fake();
        $this->setUpStationPermissions();
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $this->station = $this->createStation(['name' => 'Studio Nord', 'timezone' => 'UTC']);
        $this->manager = $this->createStationMember($this->station, 'manager');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_manager_creates_a_plan_for_one_item(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)
            ->from(route('maintenance.index', ['tab' => 'plans']))
            ->post(route('maintenance-plans.store'), [
                'equipment_item_id' => $equipment->id,
                'name' => 'Nettoyage du capteur',
                'interval_months' => 6,
                'lead_days' => 10,
                'next_due_on' => '2027-01-15',
                'notes' => 'Kit de nettoyage dans l’armoire B.',
            ])
            ->assertRedirect(route('maintenance.index', ['tab' => 'plans']))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Plan d’entretien créé.']);

        $plan = MaintenancePlan::query()->sole();

        $this->assertSame($this->station->id, $plan->station_id);
        $this->assertSame($equipment->id, $plan->equipment_item_id);
        $this->assertNull($plan->equipment_category_id);
        $this->assertSame('Nettoyage du capteur', $plan->name);
        $this->assertSame(6, $plan->interval_months);
        $this->assertNull($plan->interval_km);
        $this->assertSame(10, $plan->lead_days);
        $this->assertSame('2027-01-15', $plan->next_due_on->toDateString());
        $this->assertNull($plan->last_done_on);
        $this->assertTrue($plan->is_active);
        $this->assertSame('Kit de nettoyage dans l’armoire B.', $plan->notes);
        $this->assertTrue(EquipmentIssue::query()->doesntExist());
    }

    public function test_a_plan_for_a_category_gets_its_first_due_date_from_the_interval(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create();

        $this->actingAs($this->manager)
            ->post(route('maintenance-plans.store'), [
                'equipment_category_id' => $category->id,
                'name' => 'Contrôle électrique',
                'interval_months' => 12,
            ])
            ->assertSessionHasNoErrors();

        $plan = MaintenancePlan::query()->sole();

        $this->assertNull($plan->equipment_item_id);
        $this->assertSame($category->id, $plan->equipment_category_id);
        $this->assertSame('2027-08-10', $plan->next_due_on->toDateString());
        $this->assertSame(14, $plan->lead_days);
    }

    public function test_a_mileage_plan_needs_a_vehicle_and_starts_from_its_odometer(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create(['odometer_km' => 42_000]);
        $camera = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)
            ->post(route('maintenance-plans.store'), [
                'equipment_item_id' => $camera->id,
                'name' => 'Service',
                'interval_km' => 20_000,
                'next_due_km' => 60_000,
            ])
            ->assertSessionHasErrors([
                'interval_km' => 'Le kilométrage ne s’applique qu’à un véhicule.',
                'next_due_km' => 'Le kilométrage ne s’applique qu’à un véhicule.',
            ]);

        $this->post(route('maintenance-plans.store'), [
            'equipment_item_id' => $vehicle->equipment_item_id,
            'name' => 'Service 20 000 km',
            'interval_km' => 20_000,
        ])->assertSessionHasNoErrors();

        $plan = MaintenancePlan::query()->sole();

        $this->assertSame(20_000, $plan->interval_km);
        $this->assertSame(62_000, $plan->next_due_km);
        $this->assertNull($plan->interval_months);
        $this->assertNull($plan->next_due_on);
    }

    public function test_a_plan_targets_exactly_one_item_or_one_category_of_the_station(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $category = EquipmentCategory::factory()->for($this->station)->create();
        $otherStation = $this->createStation();
        $foreignEquipment = EquipmentItem::factory()->for($otherStation)->create();
        $foreignCategory = EquipmentCategory::factory()->for($otherStation)->create();
        $valid = ['name' => 'Révision', 'interval_months' => 12];

        $this->actingAs($this->manager);

        $this->post(route('maintenance-plans.store'), $valid)
            ->assertSessionHasErrors(['equipment_item_id' => 'Choisissez soit un matériel, soit une catégorie.']);
        $this->post(route('maintenance-plans.store'), [...$valid, 'equipment_item_id' => $equipment->id, 'equipment_category_id' => $category->id])
            ->assertSessionHasErrors(['equipment_category_id' => 'Choisissez soit un matériel, soit une catégorie.']);
        $this->post(route('maintenance-plans.store'), [...$valid, 'equipment_item_id' => $foreignEquipment->id])
            ->assertSessionHasErrors('equipment_item_id');
        $this->post(route('maintenance-plans.store'), [...$valid, 'equipment_category_id' => $foreignCategory->id])
            ->assertSessionHasErrors('equipment_category_id');
        $retired = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired', 'retired_at' => now()]);
        $this->post(route('maintenance-plans.store'), [...$valid, 'equipment_item_id' => $retired->id])
            ->assertSessionHasErrors('equipment_item_id');
        $this->post(route('maintenance-plans.store'), ['equipment_item_id' => $equipment->id, 'name' => '', 'lead_days' => 400])
            ->assertSessionHasErrors([
                'name' => 'Donnez un nom à ce plan d’entretien.',
                'lead_days',
                'interval_months' => 'Indiquez un intervalle en mois ou en kilomètres.',
            ]);

        $this->assertTrue(MaintenancePlan::query()->doesntExist());
    }

    public function test_a_plan_that_is_already_due_opens_its_work_order_right_away(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-1']);

        $this->actingAs($this->manager)
            ->post(route('maintenance-plans.store'), [
                'equipment_item_id' => $equipment->id,
                'name' => 'Étalonnage',
                'interval_months' => 12,
                'next_due_on' => '2026-08-15',
            ])
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->sole();

        $this->assertSame('preventive', $issue->type->value);
        $this->assertSame(MaintenancePlan::query()->sole()->id, $issue->maintenance_plan_id);
        $this->assertSame('2026-08-15', $issue->scheduled_for->toDateString());
        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
        $this->assertSame([$owner->id], DatabaseNotification::query()->pluck('notifiable_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    public function test_a_manager_updates_a_plan_and_its_open_work_orders_follow_the_new_date(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $other = EquipmentItem::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forItem($equipment)->create(['name' => 'Révision', 'next_due_on' => '2026-08-12']);
        $issue = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'scheduled_for' => '2026-08-12',
        ]);

        $this->actingAs($this->manager)
            ->patch(route('maintenance-plans.update', $plan), [
                'equipment_item_id' => $other->id,
                'name' => 'Révision complète',
                'interval_months' => 24,
                'lead_days' => 30,
                'next_due_on' => '2026-09-01',
                'is_active' => '0',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Plan d’entretien mis à jour.']);

        $plan->refresh();

        $this->assertSame($equipment->id, $plan->equipment_item_id);
        $this->assertSame('Révision complète', $plan->name);
        $this->assertSame(24, $plan->interval_months);
        $this->assertSame(30, $plan->lead_days);
        $this->assertSame('2026-09-01', $plan->next_due_on->toDateString());
        $this->assertFalse($plan->is_active);
        $this->assertSame('2026-09-01', $issue->fresh()->scheduled_for->toDateString());
        $this->assertSame(1, EquipmentIssue::query()->count());
    }

    public function test_editing_a_plan_without_moving_its_due_date_keeps_the_dates_of_its_work_orders(): void
    {
        $van = EquipmentItem::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forItem($van)->create(['name' => 'Servis', 'interval_months' => 12, 'next_due_on' => '2026-08-12']);
        $booked = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $van->id,
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'scheduled_for' => '2026-08-20',
        ]);
        $planned = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create()->id,
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'scheduled_for' => '2026-08-12',
        ]);
        $payload = [
            'name' => 'Service',
            'interval_months' => 12,
            'lead_days' => 14,
            'next_due_on' => '2026-08-12',
            'is_active' => '1',
        ];

        $this->actingAs($this->manager)->patch(route('maintenance-plans.update', $plan), $payload)->assertSessionHasNoErrors();
        $this->patch(route('maintenance-plans.update', $plan), [...$payload, 'is_active' => '0'])->assertSessionHasNoErrors();
        $this->patch(route('maintenance-plans.update', $plan), $payload)->assertSessionHasNoErrors();

        $this->assertSame('2026-08-20', $booked->fresh()->scheduled_for->toDateString());
        $this->assertSame('2026-08-12', $planned->fresh()->scheduled_for->toDateString());

        $this->patch(route('maintenance-plans.update', $plan), [...$payload, 'next_due_on' => '2026-09-01'])->assertSessionHasNoErrors();

        $this->assertSame('2026-08-20', $booked->fresh()->scheduled_for->toDateString());
        $this->assertSame('2026-09-01', $planned->fresh()->scheduled_for->toDateString());
    }

    public function test_marking_a_plan_as_done_records_who_confirmed_it_in_the_history_and_the_ledger(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create(['odometer_km' => 60_100]);
        $vehicle->equipmentItem->update(['lifecycle_status' => 'maintenance']);
        $plan = MaintenancePlan::factory()->forItem($vehicle->equipmentItem)->create([
            'name' => 'Service 20 000 km',
            'interval_months' => 12,
            'next_due_on' => '2026-08-01',
            'last_done_on' => '2025-08-01',
        ]);

        $this->actingAs($this->manager)
            ->post(route('maintenance-plans.complete', $plan))
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->sole();

        $this->assertSame('preventive', $issue->type->value);
        $this->assertSame('resolved', $issue->status->value);
        $this->assertSame($plan->id, $issue->maintenance_plan_id);
        $this->assertSame($this->manager->id, $issue->resolved_by_id);
        $this->assertSame('2026-08-01', $issue->scheduled_for->toDateString());
        $this->assertSame('maintenance', $vehicle->equipmentItem->fresh()->lifecycle_status->value);

        $entry = LedgerEntry::query()->sole();

        $this->assertSame('issue.resolved', $entry->event_type->value);
        $this->assertSame($this->manager->id, $entry->actor_user_id);
        $this->assertSame('Entretien « Service 20 000 km » marqué comme fait pour '.$vehicle->equipmentItem->asset_tag, $entry->summary);
        $this->assertSame($vehicle->equipment_item_id, $entry->items->sole()->equipment_item_id);
        $this->assertSame($plan->id, $entry->payload['plan_id']);
        $this->assertSame($issue->id, $entry->payload['issue_id']);
        $this->assertSame('2026-08-01', $entry->payload['previous_due_on']);
        $this->assertSame('2027-08-10', $entry->payload['next_due_on']);
        $this->assertSame(60_100, $entry->payload['odometer_km']);
    }

    public function test_deleting_a_plan_closes_the_work_orders_nobody_started(): void
    {
        $pending = EquipmentItem::factory()->for($this->station)->create();
        $inWorkshop = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $category = EquipmentCategory::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forCategory($category)->create(['name' => 'Contrôle électrique']);
        $issueFor = fn (EquipmentItem $item, string $status = 'open'): EquipmentIssue => EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $item->id,
            'type' => 'preventive',
            'status' => $status,
            'maintenance_plan_id' => $plan->id,
        ]);
        $pendingIssue = $issueFor($pending);
        $startedIssue = $issueFor($inWorkshop);
        $doneIssue = $issueFor($pending, 'resolved');

        $this->actingAs($this->manager)
            ->delete(route('maintenance-plans.destroy', $plan))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Plan d’entretien supprimé.']);

        $this->assertNull($plan->fresh());
        $this->assertSame('resolved', $pendingIssue->fresh()->status->value);
        $this->assertSame('Plan d’entretien « Contrôle électrique » supprimé.', $pendingIssue->fresh()->resolution_notes);
        $this->assertSame($this->manager->id, $pendingIssue->fresh()->resolved_by_id);
        $this->assertSame('open', $startedIssue->fresh()->status->value);
        $this->assertNull($startedIssue->fresh()->maintenance_plan_id);
        $this->assertSame('resolved', $doneIssue->fresh()->status->value);

        $ledgerEntry = LedgerEntry::query()->sole();

        $this->assertSame('issue.resolved', $ledgerEntry->event_type->value);
        $this->assertSame([$pending->id], $ledgerEntry->items->pluck('equipment_item_id')->all());
        $this->assertTrue($ledgerEntry->payload['plan_deleted']);
    }

    public function test_a_due_plan_without_work_order_can_be_marked_as_done(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forCategory($category)->create([
            'interval_months' => 6,
            'next_due_on' => '2026-08-01',
            'last_done_on' => '2026-02-01',
        ]);

        $this->actingAs($this->manager)
            ->post(route('maintenance-plans.complete', $plan))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Entretien marqué comme fait. Le plan est reprogrammé.']);

        $plan->refresh();

        $this->assertSame('2026-08-10', $plan->last_done_on->toDateString());
        $this->assertSame('2027-02-10', $plan->next_due_on->toDateString());
        $this->assertTrue(EquipmentIssue::query()->doesntExist(), 'A category plan has no item to attach a work order to.');
        $this->assertSame($this->manager->id, LedgerEntry::query()->sole()->actor_user_id);
        $this->assertSame([], LedgerEntry::query()->sole()->items->all());

        $item = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $category->id]);
        EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $item->id,
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
        ]);

        $this->post(route('maintenance-plans.complete', $plan))
            ->assertSessionHasErrors(['plan' => 'Des entretiens sont ouverts pour ce plan : marquez-les comme faits un par un.']);

        $this->assertSame('2027-02-10', $plan->fresh()->next_due_on->toDateString());
    }

    public function test_plans_are_manager_only_and_station_scoped(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forItem($equipment)->create(['name' => 'Révision']);
        $member = $this->createStationMember($this->station);
        $foreignManager = $this->createStationMember($this->createStation(), 'manager');
        $withoutPermission = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($withoutPermission, MaintenancePlanPolicy::MANAGE);
        $payload = ['equipment_item_id' => $equipment->id, 'name' => 'Autre', 'interval_months' => 6];

        $this->post(route('maintenance-plans.store'), $payload)->assertRedirect(route('login'));

        foreach ([$member, $withoutPermission] as $user) {
            $this->actingAs($user);
            $this->post(route('maintenance-plans.store'), $payload)->assertForbidden();
            $this->patch(route('maintenance-plans.update', $plan), $payload)->assertForbidden();
            $this->delete(route('maintenance-plans.destroy', $plan))->assertForbidden();
            $this->post(route('maintenance-plans.complete', $plan))->assertForbidden();
        }

        $this->actingAs($foreignManager);
        $this->post(route('maintenance-plans.store'), $payload)->assertSessionHasErrors('equipment_item_id');
        $this->patch(route('maintenance-plans.update', $plan), $payload)->assertNotFound();
        $this->delete(route('maintenance-plans.destroy', $plan))->assertNotFound();
        $this->post(route('maintenance-plans.complete', $plan))->assertNotFound();

        $this->assertSame(1, MaintenancePlan::query()->count());
        $this->assertSame('Révision', $plan->fresh()->name);
    }

    public function test_the_responsible_people_of_a_plan_get_the_work_orders_it_opens(): void
    {
        $responsible = $this->createStationMember($this->station, userAttributes: ['name' => 'Alix Morel']);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-1']);

        $this->actingAs($this->manager)
            ->post(route('maintenance-plans.store'), [
                'equipment_item_id' => $equipment->id,
                'name' => 'Étalonnage',
                'interval_months' => 12,
                'next_due_on' => '2026-08-15',
                'assignee_ids' => [$responsible->id],
            ])
            ->assertSessionHasNoErrors();

        $plan = MaintenancePlan::query()->sole();
        $issue = EquipmentIssue::query()->sole();
        $notification = $responsible->notifications()->sole();

        $this->assertSame([$responsible->id], $plan->assignees->modelKeys());
        $this->assertSame($this->manager->id, (int) $plan->assignees->sole()->getRelation('pivot')->getAttribute('assigned_by_id'));
        $this->assertSame([$responsible->id], $issue->assignees->modelKeys());
        $this->assertSame('[Studio Nord] « Étalonnage » est à prévoir pour 1 matériel. Échéance : 15.08.2026. Vous en êtes responsable.', $notification->data['body']);
        $this->assertSame('/issues?assigned=me', $notification->data['action_path']);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'plans']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('plans.0.assignees', [['id' => $responsible->id, 'name' => 'Alix Morel']])
                ->etc());
    }

    public function test_only_assignable_members_of_the_station_can_be_responsible_for_a_plan(): void
    {
        $outsider = $this->createStationMember($this->createStation());
        $disabled = $this->createStationMember($this->station, userAttributes: ['disabled_at' => now()]);
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        foreach ([$outsider, $disabled] as $user) {
            $this->actingAs($this->manager)
                ->post(route('maintenance-plans.store'), [
                    'equipment_item_id' => $equipment->id,
                    'name' => 'Étalonnage',
                    'interval_months' => 12,
                    'assignee_ids' => [$user->id],
                ])
                ->assertSessionHasErrors(['assignee_ids.0' => 'Seuls les membres actifs de la station autorisés à consulter les incidents peuvent être responsables.']);
        }

        $this->assertTrue(MaintenancePlan::query()->doesntExist());
    }

    public function test_editing_a_plan_replaces_its_responsible_people_and_leaving_them_out_keeps_them(): void
    {
        $first = $this->createStationMember($this->station);
        $second = $this->createStationMember($this->station);
        $plan = MaintenancePlan::factory()->for($this->station)->create(['name' => 'Révision']);
        $plan->assignees()->attach($first);
        $payload = ['name' => 'Révision', 'interval_months' => 12, 'next_due_on' => '2027-02-10'];

        $this->actingAs($this->manager)
            ->patch(route('maintenance-plans.update', $plan), [...$payload, 'is_active' => false])
            ->assertSessionHasNoErrors();

        $this->assertSame([$first->id], $plan->assignees()->pluck('users.id')->all());

        $this->actingAs($this->manager)
            ->patch(route('maintenance-plans.update', $plan), [...$payload, 'assignee_ids' => [$second->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame([$second->id], $plan->assignees()->pluck('users.id')->all());

        $this->actingAs($this->manager)
            ->patch(route('maintenance-plans.update', $plan), [...$payload, 'assignee_ids' => []])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $plan->assignees()->pluck('users.id')->all());
    }
}
