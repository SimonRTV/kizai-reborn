<?php

namespace Tests\Feature;

use App\Actions\Maintenance\OpenDueMaintenance;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class OpenDueMaintenanceTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Queue::fake();
        $this->setUpStationPermissions();
        Carbon::setTestNow(Carbon::parse('2026-08-10 02:00:00', 'UTC'));

        $this->station = $this->createStation(['name' => 'Studio Nord', 'timezone' => 'UTC']);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->owner = $this->createStationMember($this->station, 'manager');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_plan_due_within_its_lead_days_opens_one_preventive_issue_and_keeps_the_item_in_service(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-1']);
        $plan = MaintenancePlan::factory()->forItem($equipment)->create([
            'name' => 'Nettoyage du capteur',
            'notes' => 'Utiliser le kit de l’armoire B.',
            'lead_days' => 14,
            'next_due_on' => '2026-08-24',
        ]);
        $notYet = MaintenancePlan::factory()->forItem($equipment)->create(['lead_days' => 14, 'next_due_on' => '2026-08-25']);
        $inactive = MaintenancePlan::factory()->forItem($equipment)->inactive()->create(['next_due_on' => '2026-08-01']);

        $this->artisan('maintenance:open-due')
            ->expectsOutput('Entretiens préventifs ouverts : 1')
            ->assertSuccessful();

        $issue = EquipmentIssue::query()->sole();

        $this->assertSame('preventive', $issue->type->value);
        $this->assertSame('open', $issue->status->value);
        $this->assertSame($plan->id, $issue->maintenance_plan_id);
        $this->assertSame($equipment->id, $issue->equipment_item_id);
        $this->assertSame($this->station->id, $issue->station_id);
        $this->assertNull($issue->opened_by_id);
        $this->assertSame('2026-08-24', $issue->scheduled_for->toDateString());
        $this->assertSame("Nettoyage du capteur\n\nUtiliser le kit de l’armoire B.", $issue->description);
        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
        $this->assertSame(0, $notYet->issues()->count() + $inactive->issues()->count());

        $ledgerEntry = LedgerEntry::query()->sole();

        $this->assertSame('issue.opened', $ledgerEntry->event_type->value);
        $this->assertSame('Système', $ledgerEntry->actor_name);
        $this->assertSame('Entretien préventif à prévoir : Nettoyage du capteur', $ledgerEntry->summary);
        $this->assertSame($plan->id, $ledgerEntry->payload['plan_id']);
        $this->assertSame('preventive', $ledgerEntry->payload['issue_type']);
        $this->assertSame([$equipment->id], $ledgerEntry->items->pluck('equipment_item_id')->all());

        $notifications = DatabaseNotification::query()->get();

        $this->assertEqualsCanonicalizing(
            [$this->manager->id, $this->owner->id],
            $notifications->pluck('notifiable_id')->map(fn (mixed $id): int => (int) $id)->all(),
        );
        $this->assertSame(0, $member->notifications()->count());

        foreach ($notifications as $notification) {
            $this->assertSame('equipment', $notification->data['category']);
            $this->assertSame('maintenance_due', $notification->data['kind']);
            $this->assertSame('Entretien à prévoir', $notification->data['title']);
            $this->assertSame('[Studio Nord] « Nettoyage du capteur » est à prévoir pour 1 matériel. Échéance : 24.08.2026.', $notification->data['body']);
            $this->assertSame('/maintenance', $notification->data['action_path']);
            $this->assertSame($plan->id, $notification->data['plan_id']);
        }

        $this->actingAs($this->manager)
            ->get(route('notifications.open', $notifications->firstWhere('notifiable_id', $this->manager->id)->id))
            ->assertRedirect('/maintenance');
    }

    public function test_running_it_again_opens_nothing_new_and_notifies_nobody_again(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        MaintenancePlan::factory()->forItem($equipment)->overdue()->create();

        $this->assertSame(1, app(OpenDueMaintenance::class)->handle(now()));
        $this->assertSame(0, app(OpenDueMaintenance::class)->handle(now()));
        $this->assertSame(0, app(OpenDueMaintenance::class)->handle(now()->addDay()));

        $this->assertSame(1, EquipmentIssue::query()->count());
        $this->assertSame(1, LedgerEntry::query()->count());
        $this->assertSame(2, DatabaseNotification::query()->count());
    }

    public function test_a_category_plan_fans_out_to_the_active_items_of_the_category(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create();
        $otherCategory = EquipmentCategory::factory()->for($this->station)->create();
        $first = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $category->id, 'asset_tag' => 'LGT-1']);
        $second = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $category->id, 'asset_tag' => 'LGT-2']);
        $retired = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $category->id, 'lifecycle_status' => 'retired']);
        $inWorkshop = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $category->id, 'lifecycle_status' => 'maintenance']);
        $elsewhere = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $otherCategory->id]);
        $plan = MaintenancePlan::factory()->forCategory($category)->dueSoon()->create(['name' => 'Contrôle électrique', 'notes' => null]);
        $alreadyOpen = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $first->id,
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
        ]);

        $this->assertSame(1, app(OpenDueMaintenance::class)->handle(now()));

        $this->assertSame(
            [$first->id => $alreadyOpen->id, $second->id => EquipmentIssue::query()->latest('id')->firstOrFail()->id],
            $plan->issues()->orderBy('id')->pluck('id', 'equipment_item_id')->all(),
        );
        $this->assertSame('Contrôle électrique', EquipmentIssue::query()->latest('id')->firstOrFail()->description);
        $this->assertTrue(EquipmentIssue::query()->whereIn('equipment_item_id', [$retired->id, $inWorkshop->id, $elsewhere->id])->doesntExist());
        $this->assertSame([$second->id], LedgerEntry::query()->sole()->items->pluck('equipment_item_id')->all());
        $this->assertSame(
            '[Studio Nord] « Contrôle électrique » est à prévoir pour 1 matériel. Échéance : 17.08.2026.',
            $this->manager->notifications()->sole()->data['body'],
        );

        $inWorkshop->update(['lifecycle_status' => 'active']);

        $this->assertSame(1, app(OpenDueMaintenance::class)->handle(now()));
        $this->assertSame(3, $plan->issues()->count());
    }

    public function test_a_mileage_plan_comes_due_when_the_odometer_gets_within_the_margin(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create(['odometer_km' => 59_499]);
        $plan = MaintenancePlan::factory()->forItem($vehicle->equipmentItem)->byMileage(20_000, 60_000)->create(['name' => 'Service 20 000 km']);

        $this->assertSame(0, app(OpenDueMaintenance::class)->handle(now()));

        $vehicle->update(['odometer_km' => 59_500]);

        $this->assertSame(1, app(OpenDueMaintenance::class)->handle(now()));

        $issue = EquipmentIssue::query()->sole();

        $this->assertSame($vehicle->equipment_item_id, $issue->equipment_item_id);
        $this->assertSame($plan->id, $issue->maintenance_plan_id);
        $this->assertNull($issue->scheduled_for);
        $this->assertSame(60_000, LedgerEntry::query()->sole()->payload['next_due_km']);
        $this->assertSame(
            '[Studio Nord] « Service 20 000 km » est à prévoir pour 1 matériel.',
            $this->manager->notifications()->sole()->data['body'],
        );
    }

    public function test_due_dates_follow_the_timezone_of_the_station_and_archived_stations_are_skipped(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 23:30:00', 'UTC'));

        $zurich = $this->createStation(['timezone' => 'Europe/Zurich']);
        $archived = $this->createStation(['timezone' => 'UTC', 'archived_at' => now()]);
        $inZurich = EquipmentItem::factory()->for($zurich)->create();
        $inUtc = EquipmentItem::factory()->for($this->station)->create();
        MaintenancePlan::factory()->forItem($inZurich)->create(['lead_days' => 0, 'next_due_on' => '2026-08-11']);
        MaintenancePlan::factory()->forItem($inUtc)->create(['lead_days' => 0, 'next_due_on' => '2026-08-11']);
        MaintenancePlan::factory()->forItem(EquipmentItem::factory()->for($archived)->create())->overdue()->create();

        $this->assertSame(1, app(OpenDueMaintenance::class)->handle(now()));
        $this->assertSame($inZurich->id, EquipmentIssue::query()->sole()->equipment_item_id);
    }

    public function test_resolving_a_preventive_issue_rolls_its_plan_forward(): void
    {
        $location = Location::factory()->for($this->station)->create();
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $location->id]);
        $plan = MaintenancePlan::factory()->forItem($equipment)->create([
            'interval_months' => 6,
            'next_due_on' => '2026-08-01',
            'last_done_on' => '2026-02-01',
        ]);
        app(OpenDueMaintenance::class)->handle(now());
        $issue = EquipmentIssue::query()->sole();

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $location->id,
                'resolution_notes' => 'Capteur nettoyé.',
                'vendor' => 'Atelier Visuals',
                'cost' => '85,50',
            ])
            ->assertSessionHasNoErrors();

        $plan->refresh();
        $issue->refresh();

        $this->assertSame('resolved', $issue->status->value);
        $this->assertSame('Atelier Visuals', $issue->vendor);
        $this->assertSame(8550, $issue->cost_cents);
        $this->assertSame('2026-08-10', $plan->last_done_on->toDateString());
        $this->assertSame('2027-02-10', $plan->next_due_on->toDateString());
        $this->assertSame(
            ['resolution_notes' => 'Capteur nettoyé.', 'vendor' => 'Atelier Visuals', 'cost_cents' => 8550, 'plan_id' => $plan->id],
            LedgerEntry::query()->where('event_type', 'issue.resolved')->sole()->payload,
        );
        $this->assertSame(0, app(OpenDueMaintenance::class)->handle(now()));
        $this->assertSame(1, EquipmentIssue::query()->count());
    }

    public function test_marking_a_vehicle_service_as_done_restarts_the_mileage_from_the_odometer(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create(['odometer_km' => 60_800]);
        $plan = MaintenancePlan::factory()->forItem($vehicle->equipmentItem)->byMileage(20_000, 60_000)->create([
            'interval_months' => 12,
            'next_due_on' => '2026-12-01',
        ]);
        app(OpenDueMaintenance::class)->handle(now());
        $issue = EquipmentIssue::query()->sole();

        $this->actingAs($this->manager)
            ->from(route('maintenance.index'))
            ->patch(route('issues.complete', $issue), ['resolution_notes' => '', 'vendor' => 'Garage du Lac', 'cost' => '640'])
            ->assertRedirect(route('maintenance.index'))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Entretien marqué comme fait. Le plan est reprogrammé.']);

        $plan->refresh();
        $issue->refresh();

        $this->assertSame('resolved', $issue->status->value);
        $this->assertSame('Entretien effectué.', $issue->resolution_notes);
        $this->assertSame($this->manager->id, $issue->resolved_by_id);
        $this->assertSame('Garage du Lac', $issue->vendor);
        $this->assertSame(64_000, $issue->cost_cents);
        $this->assertSame(80_800, $plan->next_due_km);
        $this->assertSame('2026-08-10', $plan->last_done_on->toDateString());
        $this->assertSame('2027-08-10', $plan->next_due_on->toDateString());
        $this->assertSame('active', $vehicle->equipmentItem->fresh()->lifecycle_status->value);

        $ledgerEntry = LedgerEntry::query()->where('event_type', 'issue.resolved')->sole();

        $this->assertSame("Entretien effectué pour {$vehicle->equipmentItem->asset_tag}", $ledgerEntry->summary);
        $this->assertSame(
            ['resolution_notes' => 'Entretien effectué.', 'vendor' => 'Garage du Lac', 'cost_cents' => 64_000, 'plan_id' => $plan->id],
            $ledgerEntry->payload,
        );
        $this->assertSame($ledgerEntry->items->sole()->before_state, $ledgerEntry->items->sole()->after_state);
    }

    public function test_only_a_preventive_issue_of_equipment_in_service_can_be_marked_as_done(): void
    {
        $inWorkshop = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $active = EquipmentItem::factory()->for($this->station)->create();
        $issueFor = fn (EquipmentItem $item, string $type, string $status = 'open'): EquipmentIssue => EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $item->id,
            'type' => $type,
            'status' => $status,
        ]);

        $this->actingAs($this->manager);

        $this->patch(route('issues.complete', $issueFor($active, 'damage')))
            ->assertSessionHasErrors(['issue' => 'Seul un entretien préventif peut être marqué comme fait : résolvez cet incident depuis la file des incidents.']);
        $this->patch(route('issues.complete', $issueFor($inWorkshop, 'preventive')))
            ->assertSessionHasErrors(['issue' => 'Ce matériel est hors service : remettez-le en service pour clôturer son entretien.']);
        $this->patch(route('issues.complete', $issueFor($active, 'preventive', 'resolved')))
            ->assertSessionHasErrors(['issue' => 'Cet entretien est déjà marqué comme fait.']);
        $this->patch(route('issues.complete', $issueFor($active, 'preventive')), ['cost' => '-5'])
            ->assertSessionHasErrors('cost');

        $this->assertSame(3, EquipmentIssue::query()->where('status', 'open')->count());
        $this->assertTrue(LedgerEntry::query()->doesntExist());

        $issue = $issueFor($active, 'preventive');
        $member = $this->createStationMember($this->station);
        $foreignManager = $this->createStationMember($this->createStation(), 'manager');

        $this->actingAs($member)->patch(route('issues.complete', $issue))->assertForbidden();
        $this->actingAs($foreignManager)->patch(route('issues.complete', $issue))->assertNotFound();
    }

    public function test_a_plan_catches_up_when_its_issue_was_resolved_by_putting_the_equipment_back_into_service(): void
    {
        $location = Location::factory()->for($this->station)->create();
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $location->id]);
        $plan = MaintenancePlan::factory()->forItem($equipment)->create([
            'interval_months' => 12,
            'next_due_on' => '2026-08-05',
            'last_done_on' => '2025-08-05',
        ]);
        app(OpenDueMaintenance::class)->handle(now());

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Révision en atelier.',
                'issue_id' => EquipmentIssue::query()->sole()->id,
            ])
            ->assertSessionHasNoErrors();
        $this->post(route('equipment.return-to-service', $equipment), [
            'condition' => 'good',
            'location_id' => $location->id,
            'notes' => 'Révision faite.',
        ])->assertSessionHasNoErrors();

        $this->assertSame('resolved', EquipmentIssue::query()->sole()->status->value);

        Carbon::setTestNow(Carbon::parse('2026-08-11 02:00:00', 'UTC'));

        $this->assertSame(0, app(OpenDueMaintenance::class)->handle(now()));

        $plan->refresh();

        $this->assertSame('2026-08-10', $plan->last_done_on->toDateString());
        $this->assertSame('2027-08-10', $plan->next_due_on->toDateString());
        $this->assertSame(1, EquipmentIssue::query()->count());
    }

    public function test_putting_equipment_back_into_service_rolls_its_plan_forward_at_once_and_the_catch_up_does_not_roll_it_again(): void
    {
        $location = Location::factory()->for($this->station)->create();
        $vehicle = Vehicle::factory()->for($this->station)->create(['odometer_km' => 60_800]);
        $vehicle->equipmentItem->update(['current_location_id' => $location->id]);
        $plan = MaintenancePlan::factory()->forItem($vehicle->equipmentItem)->byMileage(20_000, 60_000)->create([
            'interval_months' => 12,
            'next_due_on' => '2026-08-05',
            'last_done_on' => '2025-08-05',
        ]);
        $otherPlan = MaintenancePlan::factory()->forItem(EquipmentItem::factory()->for($this->station)->create())->create([
            'interval_months' => 6,
            'next_due_on' => '2026-12-01',
            'last_done_on' => '2026-06-01',
        ]);
        app(OpenDueMaintenance::class)->handle(now());
        $preventive = EquipmentIssue::query()->sole();
        $damage = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $vehicle->equipment_item_id,
            'type' => 'damage',
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $vehicle->equipmentItem), [
                'description' => 'Service au garage.',
                'issue_id' => $preventive->id,
            ])
            ->assertSessionHasNoErrors();
        $this->post(route('equipment.return-to-service', $vehicle->equipmentItem), [
            'condition' => 'good',
            'location_id' => $location->id,
            'notes' => 'Service fait, rétroviseur remplacé.',
        ])->assertSessionHasNoErrors();

        $plan->refresh();

        $this->assertSame('resolved', $preventive->fresh()->status->value);
        $this->assertSame('resolved', $damage->fresh()->status->value);
        $this->assertSame('2026-08-10', $plan->last_done_on->toDateString());
        $this->assertSame('2027-08-10', $plan->next_due_on->toDateString());
        $this->assertSame(80_800, $plan->next_due_km);
        $this->assertSame('2026-06-01', $otherPlan->fresh()->last_done_on->toDateString());
        $this->assertSame('2026-12-01', $otherPlan->fresh()->next_due_on->toDateString());

        // A later run must not count the mileage again from a newer odometer.
        $vehicle->update(['odometer_km' => 62_000]);
        Carbon::setTestNow(Carbon::parse('2026-08-11 02:00:00', 'UTC'));

        $this->assertSame(0, app(OpenDueMaintenance::class)->handle(now()));

        $plan->refresh();

        $this->assertSame('2026-08-10', $plan->last_done_on->toDateString());
        $this->assertSame('2027-08-10', $plan->next_due_on->toDateString());
        $this->assertSame(80_800, $plan->next_due_km);
        $this->assertSame(2, EquipmentIssue::query()->count());
    }

    public function test_an_unrelated_repair_never_closes_an_open_preventive_work_order(): void
    {
        $location = Location::factory()->for($this->station)->create();
        $camera = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $location->id]);
        $plan = MaintenancePlan::factory()->forItem($camera)->create([
            'name' => 'Contrôle électrique annuel',
            'interval_months' => 12,
            'next_due_on' => '2026-08-20',
            'last_done_on' => '2025-08-20',
        ]);
        app(OpenDueMaintenance::class)->handle(now());
        $preventive = EquipmentIssue::query()->sole();

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $camera), ['description' => 'Monture cassée.'])
            ->assertSessionHasNoErrors();

        $repair = EquipmentIssue::query()->whereKeyNot($preventive->id)->sole();

        $this->assertSame('maintenance', $repair->type->value);
        $this->assertNotNull($repair->maintenance_started_at);
        $this->assertSame('Contrôle électrique annuel', $preventive->fresh()->description);
        $this->assertNull($preventive->fresh()->maintenance_started_at);

        $this->post(route('equipment.return-to-service', $camera), [
            'condition' => 'good',
            'location_id' => $location->id,
            'notes' => 'Monture remplacée.',
        ])->assertSessionHasNoErrors();

        $this->assertSame('resolved', $repair->fresh()->status->value);
        $this->assertSame('open', $preventive->fresh()->status->value);
        $this->assertSame('active', $camera->fresh()->lifecycle_status->value);
        $this->assertSame('2026-08-20', $plan->fresh()->next_due_on->toDateString());
        $this->assertSame('2025-08-20', $plan->fresh()->last_done_on->toDateString());
        $this->assertSame([$repair->id], LedgerEntry::query()->where('event_type', 'equipment.returned_to_service')->sole()->payload['resolved_issue_ids']);
    }

    public function test_the_command_is_scheduled_daily_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'maintenance:open-due'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('0 0 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
