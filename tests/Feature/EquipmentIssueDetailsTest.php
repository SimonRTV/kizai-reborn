<?php

namespace Tests\Feature;

use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentIssueDetailsTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private EquipmentItem $equipment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Queue::fake();
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['currency' => 'CHF']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Rémi Responsable']);
        $this->equipment = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
    }

    private function openIssue(array $attributes = []): EquipmentIssue
    {
        return EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $this->equipment->id,
            'type' => 'maintenance',
            'description' => 'Remplacer la monture.',
            ...$attributes,
        ]);
    }

    public function test_a_manager_keeps_the_work_order_of_an_open_issue_up_to_date(): void
    {
        $issue = $this->openIssue(['vendor' => 'Ancien atelier', 'expected_back_on' => '2026-12-10']);

        $this->actingAs($this->manager)
            ->from(route('issues.index'))
            ->patch(route('issues.details.update', $issue), [
                'expected_back_on' => '2026-12-20',
                'scheduled_for' => '2026-12-12',
                'vendor' => '  Atelier Visuals  ',
                'cost' => '1 250,40',
                'note' => 'Pièce commandée, livraison sous dix jours.',
            ])
            ->assertRedirect(route('issues.index'))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Suivi de l’incident mis à jour.']);

        $issue->refresh();

        $this->assertSame('open', $issue->status->value);
        $this->assertSame('2026-12-20', $issue->expected_back_on->toDateString());
        $this->assertSame('2026-12-12', $issue->scheduled_for->toDateString());
        $this->assertSame('Atelier Visuals', $issue->vendor);
        $this->assertSame(125_040, $issue->cost_cents);
        $this->assertSame("Remplacer la monture.\n\nNote de Rémi Responsable : Pièce commandée, livraison sous dix jours.", $issue->description);
        $this->assertSame('maintenance', $this->equipment->fresh()->lifecycle_status->value);

        $entry = LedgerEntry::query()->sole();

        $this->assertSame(LedgerEventType::IssueUpdated, $entry->event_type);
        $this->assertSame($this->manager->id, $entry->actor_user_id);
        $this->assertSame($this->equipment->id, $entry->items->sole()->equipment_item_id);
        $this->assertSame([
            'issue_id' => $issue->id,
            'before' => ['expected_back_on' => '2026-12-10', 'scheduled_for' => null, 'vendor' => 'Ancien atelier', 'cost_cents' => null],
            'after' => ['expected_back_on' => '2026-12-20', 'scheduled_for' => '2026-12-12', 'vendor' => 'Atelier Visuals', 'cost_cents' => 125_040],
            'note' => 'Pièce commandée, livraison sous dix jours.',
        ], $entry->payload);

        $this->patch(route('issues.details.update', $issue), [])->assertSessionHasNoErrors();

        $issue->refresh();

        $this->assertNull($issue->expected_back_on);
        $this->assertNull($issue->scheduled_for);
        $this->assertNull($issue->vendor);
        $this->assertNull($issue->cost_cents);
        $this->assertStringEndsWith('livraison sous dix jours.', $issue->description);
        $this->assertSame(2, LedgerEntry::query()->count());

        $this->patch(route('issues.details.update', $issue), [])->assertSessionHasNoErrors();

        $this->assertSame(2, LedgerEntry::query()->count(), 'Saving unchanged details records nothing.');
    }

    public function test_pushing_the_expected_return_back_warns_the_crews_that_lose_the_equipment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $issue = $this->openIssue(['expected_back_on' => '2026-12-05']);
        $crew = $this->createStationMember($this->station);
        $reservationFor = function (string $startsAt, string $status = 'approved') use ($crew): Reservation {
            $reservation = Reservation::factory()->for($this->station)->create([
                'requested_by_id' => $crew->id,
                'responsible_user_id' => $crew->id,
                'status' => $status,
                'starts_at' => Carbon::parse($startsAt, 'Europe/Zurich'),
                'ends_at' => Carbon::parse($startsAt, 'Europe/Zurich')->addDays(2),
            ]);
            $reservation->items()->create(['equipment_item_id' => $this->equipment->id, 'status' => 'reserved']);

            return $reservation;
        };
        $alreadyWarned = $reservationFor('2026-12-04 08:00');
        $newlyAffected = $reservationFor('2026-12-08 08:00');
        $afterNewReturn = $reservationFor('2026-12-21 08:00');

        $this->actingAs($this->manager)
            ->patch(route('issues.details.update', $issue), ['expected_back_on' => '2026-12-20'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Suivi de l’incident mis à jour. 1 réservation à venir perd ce matériel : ses responsables ont été prévenus.',
            ]);

        $notifications = $crew->notifications()->get();

        $this->assertCount(1, $notifications);
        $this->assertSame('reservation_equipment_unavailable', $notifications->sole()->data['kind']);
        $this->assertSame($newlyAffected->id, $notifications->sole()->data['reservation_id']);
        $this->assertSame([$newlyAffected->id], LedgerEntry::query()->sole()->payload['affected_reservation_ids']);
        $this->assertNotContains($alreadyWarned->id, $notifications->pluck('data.reservation_id'));

        // Clearing the date keeps the equipment unavailable for every later reservation.
        $this->patch(route('issues.details.update', $issue), ['expected_back_on' => null])->assertSessionHasNoErrors();

        $this->assertSame(
            [$newlyAffected->id, $afterNewReturn->id],
            $crew->notifications()->get()->pluck('data.reservation_id')->sort()->values()->all(),
        );

        // An earlier date frees the equipment: nobody is warned.
        $this->patch(route('issues.details.update', $issue), ['expected_back_on' => '2026-12-06'])->assertSessionHasNoErrors();
        $this->patch(route('issues.details.update', $issue), ['expected_back_on' => '2026-12-05'])->assertSessionHasNoErrors();

        $this->assertSame(2, $crew->notifications()->count());
    }

    public function test_changing_the_expected_return_of_equipment_still_in_service_warns_nobody(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->equipment->update(['lifecycle_status' => 'active']);
        $issue = $this->openIssue(['type' => 'damage', 'expected_back_on' => '2026-12-05']);
        $crew = $this->createStationMember($this->station);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $crew->id,
            'responsible_user_id' => $crew->id,
            'status' => 'approved',
            'starts_at' => Carbon::parse('2026-12-08 08:00', 'Europe/Zurich'),
            'ends_at' => Carbon::parse('2026-12-09 08:00', 'Europe/Zurich'),
        ]);
        $reservation->items()->create(['equipment_item_id' => $this->equipment->id, 'status' => 'reserved']);

        $this->actingAs($this->manager)
            ->patch(route('issues.details.update', $issue), ['expected_back_on' => '2026-12-20'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $crew->notifications()->count());
        $this->assertSame(LedgerEventType::IssueUpdated, LedgerEntry::query()->sole()->event_type);
    }

    public function test_work_order_details_are_validated_and_only_editable_while_the_issue_is_open(): void
    {
        $issue = $this->openIssue();

        $this->actingAs($this->manager)
            ->patch(route('issues.details.update', $issue), [
                'expected_back_on' => '20.12.2026',
                'scheduled_for' => 'demain',
                'vendor' => str_repeat('a', 161),
                'cost' => '12.345',
                'note' => str_repeat('a', 2001),
            ])
            ->assertSessionHasErrors(['expected_back_on', 'scheduled_for', 'vendor', 'cost', 'note']);

        $this->patch(route('issues.details.update', $issue), ['cost' => 'gratuit'])->assertSessionHasErrors('cost');

        $resolved = $this->openIssue(['status' => 'resolved', 'resolved_at' => now()]);

        $this->patch(route('issues.details.update', $resolved), ['vendor' => 'Atelier'])
            ->assertSessionHasErrors(['issue' => 'Seul un incident ouvert peut être modifié.']);

        $this->assertNull($issue->fresh()->vendor);
        $this->assertNull($resolved->fresh()->vendor);
    }

    public function test_work_order_details_are_manager_only_and_station_scoped(): void
    {
        $issue = $this->openIssue();
        $member = $this->createStationMember($this->station);
        $foreignManager = $this->createStationMember($this->createStation(), 'manager');

        $this->patch(route('issues.details.update', $issue), ['vendor' => 'Atelier'])->assertRedirect(route('login'));
        $this->actingAs($member)->patch(route('issues.details.update', $issue), ['vendor' => 'Atelier'])->assertForbidden();
        $this->actingAs($foreignManager)->patch(route('issues.details.update', $issue), ['vendor' => 'Atelier'])->assertNotFound();

        $this->assertNull($issue->fresh()->vendor);
    }

    public function test_a_resolution_records_the_final_vendor_and_cost_and_keeps_earlier_values_when_left_empty(): void
    {
        $location = Location::factory()->for($this->station)->create();
        $withFinalValues = $this->openIssue();
        $other = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $keepsValues = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $other->id,
            'vendor' => 'Atelier Visuals',
            'cost_cents' => 12_000,
        ]);
        $resolution = ['condition' => 'good', 'lifecycle_status' => 'active', 'location_id' => $location->id, 'resolution_notes' => 'Réparé.'];

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $withFinalValues), [...$resolution, 'vendor' => 'Garage du Lac', 'cost' => '99.9'])
            ->assertSessionHasNoErrors();
        $this->patch(route('issues.update', $keepsValues), $resolution)->assertSessionHasNoErrors();

        $this->assertSame('Garage du Lac', $withFinalValues->fresh()->vendor);
        $this->assertSame(9990, $withFinalValues->fresh()->cost_cents);
        $this->assertSame('Atelier Visuals', $keepsValues->fresh()->vendor);
        $this->assertSame(12_000, $keepsValues->fresh()->cost_cents);
        $this->assertSame(
            ['resolution_notes' => 'Réparé.', 'vendor' => 'Garage du Lac', 'cost_cents' => 9990],
            LedgerEntry::query()->orderBy('sequence')->firstOrFail()->payload,
        );

        $this->patch(route('issues.update', $this->openIssue()), [...$resolution, 'cost' => 'abc'])
            ->assertSessionHasErrors('cost');
    }

    public function test_the_issue_queue_shows_the_work_order_and_its_plan(): void
    {
        $plan = MaintenancePlan::factory()->forItem($this->equipment)->create(['name' => 'Révision annuelle']);
        $this->openIssue([
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'scheduled_for' => '2026-12-12',
            'expected_back_on' => '2026-12-20',
            'vendor' => 'Atelier Visuals',
            'cost_cents' => 4500,
        ]);

        $this->actingAs($this->manager)->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('issues/Index')
                ->where('currency', 'CHF')
                ->where('issues.data.0.scheduled_for', '2026-12-12')
                ->where('issues.data.0.expected_back_on', '2026-12-20')
                ->where('issues.data.0.vendor', 'Atelier Visuals')
                ->where('issues.data.0.cost_cents', 4500)
                ->where('issues.data.0.maintenance_plan', ['id' => $plan->id, 'name' => 'Révision annuelle']));
    }
}
