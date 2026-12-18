<?php

namespace Tests\Feature;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Head\HeadManager;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class MaintenancePageTest extends TestCase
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

        $this->station = $this->createStation(['name' => 'Studio Nord', 'timezone' => 'UTC', 'currency' => 'CHF']);
        $this->manager = $this->createStationMember($this->station, 'manager');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get(route('maintenance.index'))->assertRedirect(route('login'));
    }

    public function test_members_cannot_open_the_maintenance_page(): void
    {
        $member = $this->createStationMember($this->station);

        $this->actingAs($member)->get(route('maintenance.index'))->assertForbidden();
    }

    public function test_managers_without_the_issue_permission_cannot_open_the_page(): void
    {
        $this->revokeMaterialPermission($this->manager, 'equipment_issues.view');

        $this->actingAs($this->manager->fresh())->get(route('maintenance.index'))->assertForbidden();
    }

    public function test_the_page_is_titled_and_opens_on_the_todo_tab(): void
    {
        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('maintenance/Index')
                ->where('tab', 'todo')
                ->where('period', '12m')
                ->where('periods', ['3m', '12m', 'all'])
                ->where('timezone', 'UTC')
                ->where('currency', 'CHF')
                ->where('today', '2026-08-10')
                ->where('canManage', true)
                ->where('canManagePlans', true)
                ->has('todo', 0)
                ->has('inProgress', 0)
                ->has('plans', 0)
                ->has('history.data', 0)
                ->where('historyTotalCostCents', 0)
                ->where('counts', ['due' => 0, 'overdue' => 0, 'in_progress' => 0, 'late' => 0])
                ->etc());

        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));
        $head = implode("\n", $this->actingAs($this->manager)
            ->get(route('maintenance.index'), [Header::INERTIA => 'true', Header::VERSION => $version ?? ''])
            ->assertOk()
            ->json('props.'.HeadManager::INERTIA_PROP));

        $this->assertMatchesRegularExpression('/<title[^>]*>Maintenance\b/', $head);
    }

    public function test_the_todo_tab_lists_open_preventive_work_and_due_plans_soonest_first(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001', 'name' => 'Caméra A']);
        $light = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LUM-001', 'name' => 'Projecteur']);
        $late = MaintenancePlan::factory()->forItem($camera)->create(['name' => 'Nettoyage du capteur', 'next_due_on' => '2026-08-01']);
        $soon = MaintenancePlan::factory()->forItem($light)->create(['name' => 'Contrôle électrique', 'next_due_on' => '2026-08-20', 'lead_days' => 14]);
        $lateIssue = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $late->id,
            'scheduled_for' => '2026-08-01',
            'description' => 'Nettoyage du capteur',
            'vendor' => 'Atelier Optique',
            'cost_cents' => 12000,
        ]);
        $soonIssue = EquipmentIssue::factory()->for($this->station)->for($light)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $soon->id,
            'scheduled_for' => '2026-08-20',
        ]);
        // Due, but nothing in service to fan out to: the plan itself is listed.
        $emptyCategory = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Optiques']);
        $categoryPlan = MaintenancePlan::factory()->forCategory($emptyCategory)->create(['name' => 'Collimation', 'next_due_on' => '2026-08-12']);
        // Not due yet: stays out of the list.
        MaintenancePlan::factory()->forItem($light)->create(['name' => 'Révision annuelle', 'next_due_on' => '2027-03-01']);
        // A fault is not preventive work.
        EquipmentIssue::factory()->for($this->station)->for($light)->create(['type' => 'damage']);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('todo', 3)
                ->where('todo.0.key', "issue-{$lateIssue->id}")
                ->where('todo.0.kind', 'issue')
                ->where('todo.0.state', 'overdue')
                ->where('todo.0.due_on', '2026-08-01')
                ->where('todo.0.issue_id', $lateIssue->id)
                ->where('todo.0.vendor', 'Atelier Optique')
                ->where('todo.0.cost_cents', 12000)
                ->where('todo.0.plan', ['id' => $late->id, 'name' => 'Nettoyage du capteur'])
                ->where('todo.0.equipment_item.asset_tag', 'CAM-001')
                ->where('todo.1.key', "plan-{$categoryPlan->id}")
                ->where('todo.1.kind', 'plan')
                ->where('todo.1.state', 'due')
                ->where('todo.1.issue_id', null)
                ->where('todo.1.equipment_item', null)
                ->where('todo.1.category', ['id' => $emptyCategory->id, 'name' => 'Optiques'])
                ->where('todo.2.key', "issue-{$soonIssue->id}")
                ->where('todo.2.state', 'due')
                ->where('todo.2.equipment_item.asset_tag', 'LUM-001')
                ->where('counts', ['due' => 3, 'overdue' => 1, 'in_progress' => 0, 'late' => 0])
                ->etc());
    }

    public function test_the_todo_tab_leaves_out_work_on_equipment_that_is_missing_or_retired(): void
    {
        $missing = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'missing', 'condition' => 'missing']);
        $retired = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired', 'retired_at' => now()]);
        $active = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-009']);

        foreach ([$missing, $retired, $active] as $equipment) {
            $plan = MaintenancePlan::factory()->forItem($equipment)->create(['next_due_on' => '2026-08-01']);
            EquipmentIssue::factory()->for($this->station)->for($equipment)->create([
                'type' => 'preventive',
                'maintenance_plan_id' => $plan->id,
                'scheduled_for' => '2026-08-01',
            ]);
        }

        // A due plan of retired equipment without any work order is not listed either.
        MaintenancePlan::factory()->forItem($retired)->create(['name' => 'Contrôle', 'next_due_on' => '2026-08-05']);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('todo', 1)
                ->where('todo.0.equipment_item.asset_tag', 'CAM-009')
                ->where('counts.due', 1)
                ->where('counts.overdue', 1)
                ->etc());
    }

    public function test_the_history_counts_the_duration_in_days_of_the_station(): void
    {
        $this->station->update(['timezone' => 'Europe/Zurich']);
        $camera = EquipmentItem::factory()->for($this->station)->create();
        // 23:30 UTC on the 3rd is already the 4th in Zurich; 21:00 UTC on the 4th is still the 4th.
        EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolution_notes' => 'Réparé.',
            'opened_at' => Carbon::parse('2026-08-03 23:30:00', 'UTC'),
            'resolved_at' => Carbon::parse('2026-08-04 21:00:00', 'UTC'),
        ]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'history']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('history.data', 1)
                ->where('history.data.0.duration_days', 0)
                ->etc());
    }

    public function test_the_in_progress_tab_lists_equipment_in_maintenance_with_its_work_order(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001',
            'lifecycle_status' => 'maintenance',
        ]);
        $van = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'VAN-001',
            'lifecycle_status' => 'maintenance',
        ]);
        $cameraIssue = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'maintenance',
            'description' => 'Obturateur bloqué',
            'vendor' => 'Atelier Optique',
            'cost_cents' => 45000,
            'expected_back_on' => '2026-08-05',
            'opened_at' => Carbon::parse('2026-07-31 10:00:00', 'UTC'),
        ]);
        EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'damage',
            'opened_at' => Carbon::parse('2026-08-02 10:00:00', 'UTC'),
        ]);
        EquipmentIssue::factory()->for($this->station)->for($van)->create([
            'type' => 'maintenance',
            'expected_back_on' => '2026-08-20',
            'opened_at' => Carbon::parse('2026-08-08 10:00:00', 'UTC'),
        ]);
        // In service: not listed.
        EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'in_progress']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'in_progress')
                ->has('inProgress', 2)
                ->where('inProgress.0.equipment_item.asset_tag', 'CAM-001')
                ->where('inProgress.0.issue.id', $cameraIssue->id)
                ->where('inProgress.0.issue.description', 'Obturateur bloqué')
                ->where('inProgress.0.issue.vendor', 'Atelier Optique')
                ->where('inProgress.0.issue.cost_cents', 45000)
                ->where('inProgress.0.open_issues_count', 2)
                ->where('inProgress.0.expected_back_on', '2026-08-05')
                ->where('inProgress.0.days_out', 10)
                ->where('inProgress.0.is_late', true)
                ->where('inProgress.1.equipment_item.asset_tag', 'VAN-001')
                ->where('inProgress.1.days_out', 2)
                ->where('inProgress.1.is_late', false)
                ->where('counts', ['due' => 0, 'overdue' => 0, 'in_progress' => 2, 'late' => 1])
                ->has('locations')
                ->has('conditions')
                ->etc());
    }

    public function test_the_plans_tab_lists_every_plan_with_its_target_and_state(): void
    {
        $van = Vehicle::factory()->for($this->station)->create(['odometer_km' => 41800])->equipmentItem;
        $van->update(['asset_tag' => 'VAN-001', 'name' => 'Fourgon régie']);
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $service = MaintenancePlan::factory()->forItem($van)->create([
            'name' => 'Service 20 000 km',
            'interval_months' => null,
            'interval_km' => 20000,
            'next_due_on' => null,
            'next_due_km' => 42000,
        ]);
        $cleaning = MaintenancePlan::factory()->forCategory($category)->create([
            'name' => 'Nettoyage des capteurs',
            'interval_months' => 6,
            'next_due_on' => '2026-12-01',
        ]);
        $paused = MaintenancePlan::factory()->forItem($van)->create([
            'name' => 'Pneus hiver',
            'next_due_on' => '2026-08-01',
            'is_active' => false,
        ]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'plans']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'plans')
                ->has('plans', 3)
                ->where('plans.0.id', $cleaning->id)
                ->where('plans.0.state', 'scheduled')
                ->where('plans.0.equipment_item', null)
                ->where('plans.0.category', ['id' => $category->id, 'name' => 'Caméras'])
                ->where('plans.0.interval_months', 6)
                ->where('plans.0.next_due_on', '2026-12-01')
                ->where('plans.1.id', $service->id)
                ->where('plans.1.state', 'due')
                ->where('plans.1.equipment_item.asset_tag', 'VAN-001')
                ->where('plans.1.interval_km', 20000)
                ->where('plans.1.next_due_km', 42000)
                ->where('plans.1.odometer_km', 41800)
                ->where('plans.1.open_issues_count', 0)
                ->where('plans.2.id', $paused->id)
                ->where('plans.2.state', 'inactive')
                ->where('plans.2.is_active', false)
                ->missing('targets')
                ->reloadOnly('targets', fn (Assert $reload) => $reload
                    ->has('targets.items', 1)
                    ->where('targets.items.0.asset_tag', 'VAN-001')
                    ->where('targets.items.0.odometer_km', 41800)
                    ->has('targets.categories', 1)
                    ->where('targets.categories.0.name', 'Caméras')
                    ->missing('plans')
                    ->etc())
                ->etc());
    }

    public function test_the_history_tab_lists_resolved_work_orders_of_the_period_with_their_total_cost(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']);
        $plan = MaintenancePlan::factory()->forItem($camera)->create(['name' => 'Nettoyage du capteur']);
        $recent = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'status' => 'resolved',
            'resolution_notes' => 'Capteur nettoyé.',
            'opened_at' => Carbon::parse('2026-07-20 08:00:00', 'UTC'),
            'resolved_at' => Carbon::parse('2026-07-24 16:00:00', 'UTC'),
            'resolved_by_id' => $this->manager->id,
            'vendor' => 'Atelier Optique',
            'cost_cents' => 18000,
        ]);
        $older = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolution_notes' => 'Obturateur remplacé.',
            'opened_at' => Carbon::parse('2026-02-01 08:00:00', 'UTC'),
            'resolved_at' => Carbon::parse('2026-02-10 16:00:00', 'UTC'),
            'cost_cents' => 60000,
        ]);
        $ancient = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolution_notes' => 'Ancienne révision.',
            'opened_at' => Carbon::parse('2024-02-01 08:00:00', 'UTC'),
            'resolved_at' => Carbon::parse('2024-02-10 16:00:00', 'UTC'),
            'cost_cents' => 5000,
        ]);
        // Resolved faults and open work are not maintenance history.
        EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'damage',
            'status' => 'resolved',
            'resolved_at' => now()->subDay(),
            'cost_cents' => 99900,
        ]);
        EquipmentIssue::factory()->for($this->station)->for($camera)->create(['type' => 'maintenance', 'cost_cents' => 77700]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'history']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'history')
                ->where('period', '12m')
                ->has('history.data', 2)
                ->where('history.data.0.id', $recent->id)
                ->where('history.data.0.type', 'preventive')
                ->where('history.data.0.resolution_notes', 'Capteur nettoyé.')
                ->where('history.data.0.duration_days', 4)
                ->where('history.data.0.vendor', 'Atelier Optique')
                ->where('history.data.0.cost_cents', 18000)
                ->where('history.data.0.equipment_item.asset_tag', 'CAM-001')
                ->where('history.data.0.plan', ['id' => $plan->id, 'name' => 'Nettoyage du capteur'])
                ->where('history.data.0.resolved_by', ['id' => $this->manager->id, 'name' => $this->manager->name])
                ->where('history.data.1.id', $older->id)
                ->where('history.data.1.plan', null)
                ->where('historyTotalCostCents', 78000)
                ->etc());

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'history', 'period' => '3m']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('period', '3m')
                ->has('history.data', 1)
                ->where('history.data.0.id', $recent->id)
                ->where('historyTotalCostCents', 18000)
                ->etc());

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'history', 'period' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('history.data', 3)
                ->where('history.data.2.id', $ancient->id)
                ->where('historyTotalCostCents', 83000)
                ->etc());
    }

    public function test_the_history_is_paginated_and_keeps_the_tab_and_the_period(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create();
        EquipmentIssue::factory()->for($this->station)->for($camera)->count(21)->create([
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolution_notes' => 'Fait.',
            'opened_at' => now()->subDays(3),
            'resolved_at' => now()->subDay(),
        ]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'history', 'period' => '3m', 'history_page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('history.data', 1)
                ->where('history.current_page', 2)
                ->where('history.last_page', 2)
                ->where('history.total', 21)
                ->where('history.prev_page_url', fn (string $url): bool => str_contains($url, 'tab=history')
                    && str_contains($url, 'period=3m')
                    && str_contains($url, 'history_page=1'))
                ->etc());
    }

    public function test_the_page_never_shows_the_maintenance_of_another_station(): void
    {
        $other = $this->createStation(['name' => 'Studio Sud', 'timezone' => 'UTC']);
        $foreign = EquipmentItem::factory()->for($other)->create(['lifecycle_status' => 'maintenance']);
        $foreignPlan = MaintenancePlan::factory()->forItem($foreign)->create(['next_due_on' => '2026-08-01']);
        EquipmentIssue::factory()->for($other)->for($foreign)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $foreignPlan->id,
            'expected_back_on' => '2026-08-01',
        ]);
        EquipmentIssue::factory()->for($other)->for($foreign)->create([
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolved_at' => now()->subDay(),
            'cost_cents' => 5000,
        ]);
        EquipmentCategory::factory()->for($other)->create();

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('todo', 0)
                ->has('inProgress', 0)
                ->has('plans', 0)
                ->has('history.data', 0)
                ->where('historyTotalCostCents', 0)
                ->where('counts', ['due' => 0, 'overdue' => 0, 'in_progress' => 0, 'late' => 0])
                ->reloadOnly('targets', fn (Assert $reload) => $reload
                    ->has('targets.items', 0)
                    ->has('targets.categories', 0)
                    ->etc())
                ->etc());
    }

    public function test_unknown_tabs_and_periods_are_rejected(): void
    {
        $this->actingAs($this->manager)
            ->from(route('maintenance.index'))
            ->get(route('maintenance.index', ['tab' => 'archives']))
            ->assertRedirect(route('maintenance.index'))
            ->assertSessionHasErrors('tab');

        $this->actingAs($this->manager)
            ->from(route('maintenance.index'))
            ->get(route('maintenance.index', ['period' => '99y']))
            ->assertRedirect(route('maintenance.index'))
            ->assertSessionHasErrors('period');
    }

    public function test_downtime_counts_from_the_start_of_the_maintenance_and_the_return_is_the_latest_one(): void
    {
        $van = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'VAN-001', 'lifecycle_status' => 'maintenance']);
        // Opened ahead of its due date, taken to the garage only on the 8th.
        EquipmentIssue::factory()->for($this->station)->for($van)->create([
            'type' => 'preventive',
            'expected_back_on' => '2026-08-05',
            'opened_at' => Carbon::parse('2026-07-01 10:00:00', 'UTC'),
            'maintenance_started_at' => Carbon::parse('2026-08-08 10:00:00', 'UTC'),
        ]);
        EquipmentIssue::factory()->for($this->station)->for($van)->create([
            'type' => 'damage',
            'expected_back_on' => '2026-08-12',
            'opened_at' => Carbon::parse('2026-08-09 10:00:00', 'UTC'),
        ]);
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001', 'lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'maintenance',
            'expected_back_on' => '2026-08-07',
            'opened_at' => Carbon::parse('2026-08-06 10:00:00', 'UTC'),
            'maintenance_started_at' => Carbon::parse('2026-08-06 10:00:00', 'UTC'),
        ]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'in_progress']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inProgress', 2)
                ->where('inProgress.0.equipment_item.asset_tag', 'CAM-001')
                ->where('inProgress.0.days_out', 4)
                ->where('inProgress.0.is_late', true)
                ->where('inProgress.1.equipment_item.asset_tag', 'VAN-001')
                ->where('inProgress.1.days_out', 2)
                ->where('inProgress.1.expected_back_on', '2026-08-12')
                ->where('inProgress.1.is_late', false)
                ->where('counts.late', 1)
                ->etc());
    }

    public function test_the_history_counts_the_duration_from_the_start_of_the_maintenance(): void
    {
        $van = EquipmentItem::factory()->for($this->station)->create();
        EquipmentIssue::factory()->for($this->station)->for($van)->create([
            'type' => 'preventive',
            'status' => 'resolved',
            'opened_at' => Carbon::parse('2026-07-01 10:00:00', 'UTC'),
            'maintenance_started_at' => Carbon::parse('2026-08-01 10:00:00', 'UTC'),
            'resolved_at' => Carbon::parse('2026-08-03 10:00:00', 'UTC'),
        ]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'history']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('history.data.0.duration_days', 2)
                ->etc());
    }

    public function test_work_orders_of_an_inactive_plan_leave_the_todo_list(): void
    {
        $drone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'DRO-001']);
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']);
        $winterised = MaintenancePlan::factory()->forItem($drone)->create(['name' => 'Contrôle batterie', 'next_due_on' => '2026-08-01', 'is_active' => false]);
        $active = MaintenancePlan::factory()->forItem($camera)->create(['name' => 'Capteur', 'next_due_on' => '2026-08-01']);

        foreach ([[$drone, $winterised], [$camera, $active]] as [$equipment, $plan]) {
            EquipmentIssue::factory()->for($this->station)->for($equipment)->create([
                'type' => 'preventive',
                'maintenance_plan_id' => $plan->id,
                'scheduled_for' => '2026-08-01',
            ]);
        }

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('todo', 1)
                ->where('todo.0.equipment_item.asset_tag', 'CAM-001')
                ->where('counts', ['due' => 1, 'overdue' => 1, 'in_progress' => 0, 'late' => 0])
                ->etc());
    }

    public function test_the_plan_targets_are_only_loaded_on_request_for_managers_who_manage_plans(): void
    {
        EquipmentItem::factory()->for($this->station)->count(2)->create();
        $planless = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($planless, 'maintenance_plans.manage');

        $this->actingAs($planless->fresh())
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManagePlans', false)
                ->missing('targets')
                ->reloadOnly('targets', fn (Assert $reload) => $reload
                    ->where('targets', ['items' => [], 'categories' => []])
                    ->etc())
                ->etc());

        // A normal visit never builds the list of every item in service: the plan dialog reloads it.
        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('targets')
                ->has('todo')
                ->reloadOnly('targets', fn (Assert $reload) => $reload
                    ->has('targets.items', 2)
                    ->missing('todo')
                    ->etc())
                ->etc());
    }

    public function test_the_plan_dialog_keeps_its_loaded_targets_when_a_submission_comes_back_with_errors(): void
    {
        EquipmentItem::factory()->for($this->station)->create();

        // A refused plan redirects back to a full visit of the page, which never carries the optional targets…
        $this->actingAs($this->manager)
            ->from(route('maintenance.index'))
            ->followingRedirects()
            ->post(route('maintenance-plans.store'), ['name' => ''])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('maintenance/Index')
                ->has('errors.name')
                ->missing('targets')
                ->etc());

        // …so the page keeps the lists it already loaded instead of emptying the open dialog.
        $page = file_get_contents(resource_path('js/pages/maintenance/Index.vue'));

        $this->assertIsString($page);
        $this->assertStringContainsString('const loadedTargets = ref(props.targets ?? null);', $page);
        $this->assertStringContainsString(':items="loadedTargets?.items"', $page);
        $this->assertStringNotContainsString(':items="targets?.items"', $page);
    }

    public function test_managers_who_cannot_manage_issues_or_plans_get_the_matching_parts_read_only(): void
    {
        $this->revokeMaterialPermission($this->manager, 'equipment_issues.manage');

        $this->actingAs($this->manager->fresh())
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                // Still offered: a plan can be given responsible people.
                ->where('members', fn (mixed $members): bool => collect($members)->contains('id', $this->manager->id))
                ->where('canManagePlans', true)
                ->etc());

        $planless = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($planless, 'maintenance_plans.manage');

        $this->actingAs($planless->fresh())
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', true)
                ->where('canManagePlans', false)
                ->etc());
    }

    public function test_the_sidebar_links_managers_to_the_real_maintenance_route(): void
    {
        $member = $this->createStationMember($this->station);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.can.viewMaintenance', true)
                ->where('navigation.material', fn (mixed $items): bool => collect($items)->contains(
                    fn (array $item): bool => $item['key'] === 'maintenance'
                        && $item['title'] === 'Maintenance'
                        && $item['href'] === '/maintenance',
                ))
                ->etc());

        $this->actingAs($member)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.can.viewMaintenance', false)
                ->where('navigation.material', fn (mixed $items): bool => ! collect($items)->contains('key', 'maintenance'))
                ->etc());
    }

    public function test_work_orders_show_their_assignees_on_every_tab_and_managers_get_the_assignable_members(): void
    {
        $zoe = $this->createStationMember($this->station, userAttributes: ['name' => 'Zoé Technicienne']);
        $alex = $this->createStationMember($this->station, userAttributes: ['name' => 'Alex Atelier']);
        $this->manager->update(['name' => 'Manon Responsable']);
        $plan = MaintenancePlan::factory()
            ->forItem(EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']))
            ->create(['next_due_on' => '2026-08-01']);
        $todo = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $plan->equipment_item_id,
            'maintenance_plan_id' => $plan->id,
            'type' => 'preventive',
            'scheduled_for' => '2026-08-01',
        ]);
        $unassigned = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-002'])->id,
            'type' => 'preventive',
            'scheduled_for' => '2026-08-05',
        ]);
        $inProgress = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance'])->id,
            'type' => 'maintenance',
        ]);
        $done = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => EquipmentItem::factory()->for($this->station)->create()->id,
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolved_at' => Carbon::parse('2026-08-09 10:00:00', 'UTC'),
        ]);
        $todo->assignees()->attach([$zoe->id, $alex->id], ['assigned_by_id' => $this->manager->id]);
        $inProgress->assignees()->attach($zoe->id, ['assigned_by_id' => $this->manager->id]);
        $done->assignees()->attach($alex->id, ['assigned_by_id' => $this->manager->id]);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('todo', 2)
                ->where('todo.0.issue_id', $todo->id)
                ->where('todo.0.assignees', [['id' => $alex->id, 'name' => 'Alex Atelier'], ['id' => $zoe->id, 'name' => 'Zoé Technicienne']])
                ->where('todo.1.issue_id', $unassigned->id)
                ->where('todo.1.assignees', [])
                ->where('inProgress.0.issue.id', $inProgress->id)
                ->where('inProgress.0.issue.assignees', [['id' => $zoe->id, 'name' => 'Zoé Technicienne']])
                ->where('history.data.0.id', $done->id)
                ->where('history.data.0.assignees', [['id' => $alex->id, 'name' => 'Alex Atelier']])
                ->where('members', [
                    ['id' => $alex->id, 'name' => 'Alex Atelier'],
                    ['id' => $this->manager->id, 'name' => 'Manon Responsable'],
                    ['id' => $zoe->id, 'name' => 'Zoé Technicienne'],
                ])
                ->etc());
    }

    public function test_the_in_progress_row_follows_the_started_work_order_and_lists_assignees_by_name(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $preventive = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'preventive',
            'opened_at' => Carbon::parse('2026-08-01 10:00:00', 'UTC'),
        ]);
        $repair = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'damage',
            'opened_at' => Carbon::parse('2026-08-05 10:00:00', 'UTC'),
            'maintenance_started_at' => Carbon::parse('2026-08-06 10:00:00', 'UTC'),
        ]);
        $zoe = $this->createStationMember($this->station, userAttributes: ['name' => 'Zoé Martin']);
        $emilie = $this->createStationMember($this->station, userAttributes: ['name' => 'Émilie Durand']);
        $preventive->assignees()->attach($this->manager->id, ['assigned_by_id' => $this->manager->id]);
        $repair->assignees()->attach([$zoe->id, $emilie->id], ['assigned_by_id' => $this->manager->id]);

        $assignedInMemberOrder = AssignEquipmentIssue::assignableMembers($this->station, [$zoe->id, $emilie->id])->pluck('id')->all();

        $this->actingAs($this->manager)
            ->get(route('maintenance.index', ['tab' => 'in_progress']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inProgress', 1)
                ->where('inProgress.0.issue.id', $repair->id)
                // Same order as the members offered by the assign dialog (the database sorts both).
                ->where('inProgress.0.issue.assignees', fn (Collection $assignees): bool => $assignees->pluck('id')->all() === $assignedInMemberOrder)
                ->where('inProgress.0.open_issues_count', 2)
                ->etc());
    }

    public function test_a_due_plan_without_a_work_order_has_nobody_to_assign(): void
    {
        MaintenancePlan::factory()
            ->forCategory(EquipmentCategory::factory()->for($this->station)->create())
            ->create(['next_due_on' => '2026-08-01']);

        $this->actingAs($this->manager)
            ->get(route('maintenance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('todo', 1)
                ->where('todo.0.kind', 'plan')
                ->where('todo.0.assignees', [])
                ->etc());
    }

    public function test_the_page_source_offers_the_four_tabs_and_links_to_the_issues(): void
    {
        $page = file_get_contents(resource_path('js/pages/maintenance/Index.vue'));

        $this->assertIsString($page);

        foreach ([
            'À faire',
            'En cours',
            'Plans',
            'Historique',
            "from '@/actions/App/Http/Controllers/EquipmentIssueController'",
            '<MaintenancePlanDialog',
            '<CompleteMaintenanceDialog',
            '<IssueDetailsDialog',
            '<AssignIssueDialog',
            '<IssueAssignees',
            '<StartMaintenanceDialog',
            ':issue-id="row.issue_id"',
            '<ReturnToServiceDialog',
            '<SimplePagination',
            'data-test="todo-row"',
            'data-test="in-progress-row"',
            'data-test="plan-row"',
            'data-test="history-row"',
            'data-test="history-total"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }

        $this->assertStringNotContainsString('<Head', $page);
        $this->assertStringContainsString(
            "from '@/actions/App/Http/Controllers/MaintenanceController'",
            file_get_contents(resource_path('js/pages/issues/Index.vue')) ?: '',
        );
    }
}
