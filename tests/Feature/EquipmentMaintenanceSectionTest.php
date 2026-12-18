<?php

namespace Tests\Feature;

use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

/**
 * The "Maintenance" section of the equipment page: plans, open issues and history.
 */
class EquipmentMaintenanceSectionTest extends TestCase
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

    public function test_managers_see_the_plans_of_the_item_and_of_its_category_with_issues_and_history(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $otherCategory = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Lumières']);
        $camera = EquipmentItem::factory()->for($this->station)->create(['equipment_category_id' => $category->id]);
        $itemPlan = MaintenancePlan::factory()->forItem($camera)->create([
            'name' => 'Nettoyage du capteur',
            'interval_months' => 6,
            'lead_days' => 14,
            'next_due_on' => '2026-08-01',
            'last_done_on' => '2026-02-01',
            'notes' => 'Kit dans l’armoire B.',
        ]);
        $categoryPlan = MaintenancePlan::factory()->forCategory($category)->create(['name' => 'Contrôle annuel', 'next_due_on' => '2027-01-15']);
        $paused = MaintenancePlan::factory()->forItem($camera)->create(['name' => 'Étalonnage', 'next_due_on' => null, 'is_active' => false]);
        // Plans of another item or another category do not concern this equipment.
        MaintenancePlan::factory()->forCategory($otherCategory)->create();
        MaintenancePlan::factory()->forItem(EquipmentItem::factory()->for($this->station)->create())->create();

        $preventive = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $itemPlan->id,
            'scheduled_for' => '2026-08-01',
            'opened_at' => Carbon::parse('2026-07-18 08:00:00', 'UTC'),
        ]);
        $preventive->assignees()->attach($this->manager->id, ['assigned_by_id' => $this->manager->id]);
        $damage = EquipmentIssue::factory()->for($this->station)->for($camera)->create([
            'type' => 'damage',
            'description' => 'Poignée fissurée',
            'vendor' => 'Atelier Optique',
            'cost_cents' => 9000,
            'expected_back_on' => '2026-08-20',
            'opened_at' => Carbon::parse('2026-08-05 08:00:00', 'UTC'),
        ]);
        $resolved = EquipmentIssue::factory()->for($this->station)->for($camera)->count(6)->sequence(fn ($sequence) => [
            'resolved_at' => Carbon::parse('2026-06-01 10:00:00', 'UTC')->addDays($sequence->index),
        ])->create([
            'type' => 'maintenance',
            'status' => 'resolved',
            'resolution_notes' => 'Réparé.',
            'opened_at' => Carbon::parse('2026-05-20 08:00:00', 'UTC'),
        ]);

        $this->actingAs($this->manager)
            ->get(route('equipment.show', $camera))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('maintenance.plans', 3)
                ->where('maintenance.plans.0', [
                    'id' => $itemPlan->id,
                    'name' => 'Nettoyage du capteur',
                    'scope' => 'item',
                    'interval_months' => 6,
                    'interval_km' => null,
                    'lead_days' => 14,
                    'next_due_on' => '2026-08-01',
                    'next_due_km' => null,
                    'last_done_on' => '2026-02-01',
                    'is_active' => true,
                    'notes' => 'Kit dans l’armoire B.',
                    'state' => 'overdue',
                    'assignees' => [],
                ])
                ->where('maintenance.plans.1.id', $categoryPlan->id)
                ->where('maintenance.plans.1.scope', 'category')
                ->where('maintenance.plans.1.state', 'scheduled')
                ->where('maintenance.plans.2.id', $paused->id)
                ->where('maintenance.plans.2.state', 'inactive')
                ->where('maintenance.open_issues_count', 2)
                ->has('maintenance.open_issues', 2)
                ->where('maintenance.open_issues.0.id', $preventive->id)
                ->where('maintenance.open_issues.0.type', 'preventive')
                ->where('maintenance.open_issues.0.scheduled_for', '2026-08-01')
                ->where('maintenance.open_issues.0.plan', ['id' => $itemPlan->id, 'name' => 'Nettoyage du capteur'])
                ->where('maintenance.open_issues.0.assignees', [['id' => $this->manager->id, 'name' => $this->manager->name]])
                ->where('maintenance.open_issues.1.id', $damage->id)
                ->where('maintenance.open_issues.1.assignees', [])
                ->where('maintenance.open_issues.1.description', 'Poignée fissurée')
                ->where('maintenance.open_issues.1.vendor', 'Atelier Optique')
                ->where('maintenance.open_issues.1.cost_cents', 9000)
                ->where('maintenance.open_issues.1.expected_back_on', '2026-08-20')
                ->has('maintenance.history', 5)
                ->where('maintenance.history.0.id', $resolved->last()->id)
                ->where('maintenance.history.0.resolution_notes', 'Réparé.')
                ->where('maintenance.history.0.assignees', [])
                ->where('maintenance.has_vehicle', false)
                ->where('maintenance.odometer_km', null)
                ->where('maintenance.can_plan', true)
                ->where('maintenance.can_view_issues', true)
                ->etc());
    }

    public function test_members_see_the_plans_and_only_the_number_of_open_issues(): void
    {
        $member = $this->createStationMember($this->station);
        $camera = EquipmentItem::factory()->for($this->station)->create();
        MaintenancePlan::factory()->forItem($camera)->create(['name' => 'Nettoyage du capteur']);
        EquipmentIssue::factory()->for($this->station)->for($camera)->create(['type' => 'damage']);
        EquipmentIssue::factory()->for($this->station)->for($camera)->create(['type' => 'damage', 'status' => 'resolved', 'resolved_at' => now()]);

        $this->actingAs($member)
            ->get(route('equipment.show', $camera))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('maintenance.plans', 1)
                ->where('maintenance.plans.0.name', 'Nettoyage du capteur')
                ->where('maintenance.open_issues_count', 1)
                ->where('maintenance.open_issues', null)
                ->where('maintenance.history', null)
                ->where('maintenance.can_plan', false)
                ->where('maintenance.can_view_issues', false)
                ->etc());
    }

    public function test_users_without_the_plan_permission_get_no_plans(): void
    {
        $member = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($member, 'maintenance_plans.view');
        $camera = EquipmentItem::factory()->for($this->station)->create();
        MaintenancePlan::factory()->forItem($camera)->create();

        $this->actingAs($member->fresh())
            ->get(route('equipment.show', $camera))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('maintenance.plans', 0)
                ->where('maintenance.can_plan', false)
                ->etc());
    }

    public function test_retired_equipment_cannot_get_a_new_plan(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create();
        $retired = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired', 'retired_at' => now()]);

        $this->actingAs($this->manager)
            ->get(route('equipment.show', $camera))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('maintenance.can_plan', true)->etc());
        $this->actingAs($this->manager)
            ->get(route('equipment.show', $retired))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('maintenance.can_plan', false)->etc());
    }

    public function test_a_van_exposes_its_odometer_for_mileage_plans(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create(['odometer_km' => 59_700]);
        $plan = MaintenancePlan::factory()->forItem($vehicle->equipmentItem)->byMileage(20_000, 60_000)->create(['name' => 'Service 20 000 km']);

        $this->actingAs($this->manager)
            ->get(route('equipment.show', $vehicle->equipmentItem))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('maintenance.has_vehicle', true)
                ->where('maintenance.odometer_km', 59_700)
                ->where('maintenance.plans.0.id', $plan->id)
                ->where('maintenance.plans.0.interval_km', 20_000)
                ->where('maintenance.plans.0.next_due_km', 60_000)
                ->where('maintenance.plans.0.state', 'due')
                ->etc());
    }

    public function test_the_equipment_and_scan_pages_mount_the_maintenance_components(): void
    {
        $show = file_get_contents(resource_path('js/pages/equipment/Show.vue')) ?: '';
        $scan = file_get_contents(resource_path('js/pages/checkouts/Scan.vue')) ?: '';
        $section = file_get_contents(resource_path('js/components/maintenance/EquipmentMaintenanceSection.vue')) ?: '';
        $dialog = file_get_contents(resource_path('js/components/issues/ReportIssueDialog.vue')) ?: '';

        $this->assertStringContainsString('<EquipmentMaintenanceSection', $show);
        $this->assertStringContainsString('<ReportIssueDialog', $show);
        $this->assertStringContainsString('permissions.reportIssue', $show);
        $this->assertStringContainsString('<ReportIssueDialog', $scan);
        $this->assertStringContainsString('page.props.auth.can.reportIssues', $scan);
        $this->assertStringContainsString('!props.requiresStationSwitch', $scan);

        foreach (['Planifier un entretien', '<MaintenancePlanDialog', 'data-test="equipment-plan"', 'data-test="equipment-open-issue"', 'data-test="equipment-maintenance-history"'] as $needle) {
            $this->assertStringContainsString($needle, $section);
        }

        foreach (['reportIssue.form(equipmentItem)', 'Signaler un problème', '<NativeSelect', 'name="type"', 'name="description"', 'min-h-11'] as $needle) {
            $this->assertStringContainsString($needle, $dialog);
        }
    }
}
