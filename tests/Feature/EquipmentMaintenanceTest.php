<?php

namespace Tests\Feature;

use App\Actions\Equipment\StartEquipmentMaintenance;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentMaintenanceTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->location = Location::factory()->for($this->station)->create(['name' => 'Main cage']);
    }

    public function test_a_manager_can_start_maintenance_and_immediately_make_equipment_unavailable(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'lifecycle_status' => 'active',
            'custody_status' => 'available',
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Replace the worn lens mount and run a calibration check.',
            ])
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Maintenance démarrée. Le matériel est maintenant indisponible.',
            ]);

        $issue = EquipmentIssue::query()->sole();
        $ledgerEntry = LedgerEntry::query()->sole();
        $ledgerItem = $ledgerEntry->items->sole();
        $equipment->refresh();

        $this->assertSame('maintenance', $equipment->lifecycle_status->value);
        $this->assertSame('available', $equipment->custody_status->value);
        $this->assertSame($this->location->id, $equipment->current_location_id);
        $this->assertSame($equipment->id, $issue->equipment_item_id);
        $this->assertSame($this->station->id, $issue->station_id);
        $this->assertSame($this->manager->id, $issue->opened_by_id);
        $this->assertSame('maintenance', $issue->type->value);
        $this->assertSame('open', $issue->status->value);
        $this->assertSame('Replace the worn lens mount and run a calibration check.', $issue->description);
        $this->assertSame('issue.opened', $ledgerEntry->event_type->value);
        $this->assertSame("Maintenance démarrée pour {$equipment->asset_tag}", $ledgerEntry->summary);
        $this->assertSame(['description' => 'Replace the worn lens mount and run a calibration check.', 'issue_type' => 'maintenance'], $ledgerEntry->payload);
        $this->assertSame('active', $ledgerItem->before_state['lifecycle_status']);
        $this->assertSame('maintenance', $ledgerItem->after_state['lifecycle_status']);
        $this->assertSame('available', $ledgerItem->after_state['custody_status']);
    }

    public function test_maintenance_cannot_start_while_equipment_is_checked_out(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'lifecycle_status' => 'active',
            'custody_status' => 'checked_out',
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Inspect the power connector.',
            ])
            ->assertSessionHasErrors(['equipment' => 'Le matériel doit être disponible sur place avant de démarrer sa maintenance.']);

        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
        $this->assertTrue(EquipmentIssue::query()->doesntExist());
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_only_active_equipment_can_enter_maintenance(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired']);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), ['description' => 'Check.'])
            ->assertSessionHasErrors(['equipment' => 'Seul un matériel actif peut être mis en maintenance.']);

        $this->assertTrue(EquipmentIssue::query()->doesntExist());
    }

    public function test_starting_maintenance_with_an_open_issue_attaches_to_it_and_keeps_one_issue(): void
    {
        $owner = $this->createStationMember($this->station, 'manager');
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $existing = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            'type' => 'damage',
            'description' => 'Bague de mise au point voilée.',
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Envoi en réparation.',
                'vendor' => 'Atelier Optique SA',
            ])
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->sole();
        $ledgerEntry = LedgerEntry::query()->sole();

        $this->assertSame($existing->id, $issue->id);
        $this->assertSame('damage', $issue->type->value);
        $this->assertSame('open', $issue->status->value);
        $this->assertSame("Bague de mise au point voilée.\n\nMaintenance : Envoi en réparation.", $issue->description);
        $this->assertSame('Atelier Optique SA', $issue->vendor);
        $this->assertNull($issue->expected_back_on);
        $this->assertSame('maintenance', $equipment->fresh()->lifecycle_status->value);
        $this->assertSame('issue.opened', $ledgerEntry->event_type->value);
        $this->assertSame([
            'description' => 'Envoi en réparation.',
            'issue_type' => 'damage',
            'vendor' => 'Atelier Optique SA',
            'existing_issue_id' => $existing->id,
        ], $ledgerEntry->payload);
        $this->assertSame('maintenance', $ledgerEntry->items->sole()->after_state['lifecycle_status']);
        $this->assertSame(0, $owner->notifications()->count());
    }

    public function test_starting_maintenance_from_a_preventive_work_order_completes_that_work_order(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $damage = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'type' => 'damage',
            'description' => 'Rayure sur le boîtier.',
            'opened_at' => now()->subDays(5),
        ]);
        $preventive = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'type' => 'preventive',
            'description' => 'Révision annuelle',
            'opened_at' => now()->subDay(),
        ]);

        $this->actingAs($this->manager)
            ->from(route('maintenance.index'))
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Révision annuelle',
                'vendor' => 'Atelier Optique SA',
                'issue_id' => $preventive->id,
            ])
            ->assertRedirect(route('maintenance.index'))
            ->assertSessionHasNoErrors();

        $preventive->refresh();
        $damage->refresh();

        $this->assertSame("Révision annuelle\n\nMaintenance : Révision annuelle", $preventive->description);
        $this->assertSame('Atelier Optique SA', $preventive->vendor);
        $this->assertSame('Rayure sur le boîtier.', $damage->description);
        $this->assertNull($damage->vendor);
        $this->assertSame(2, EquipmentIssue::query()->where('status', 'open')->count());
        $this->assertSame('maintenance', $equipment->fresh()->lifecycle_status->value);
        $this->assertSame([
            'description' => 'Révision annuelle',
            'issue_type' => 'preventive',
            'vendor' => 'Atelier Optique SA',
            'existing_issue_id' => $preventive->id,
        ], LedgerEntry::query()->sole()->payload);
    }

    public function test_the_named_work_order_must_be_an_open_issue_of_the_item_in_the_station(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $otherEquipment = EquipmentItem::factory()->for($this->station)->create();
        $issueFor = fn (EquipmentItem $item, array $attributes = []): EquipmentIssue => EquipmentIssue::factory()->create([
            'station_id' => $item->station_id,
            'equipment_item_id' => $item->id,
            'type' => 'preventive',
            ...$attributes,
        ]);
        $foreignEquipment = EquipmentItem::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager);

        foreach ([
            $issueFor($otherEquipment)->id,
            $issueFor($equipment, ['status' => 'resolved', 'resolved_at' => now()])->id,
            $issueFor($foreignEquipment)->id,
            999_999,
            'abc',
        ] as $issueId) {
            $this->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Révision.',
                'issue_id' => $issueId,
            ])->assertSessionHasErrors('issue_id');
        }

        $this->post(route('equipment.maintenance.store', $equipment), [
            'description' => 'Révision.',
            'issue_id' => $issueFor($otherEquipment)->id,
        ])->assertSessionHasErrors(['issue_id' => 'Cet ordre de travail n’est plus ouvert pour ce matériel.']);

        // The action checks it again under its lock (the work order may be closed meanwhile).
        try {
            app(StartEquipmentMaintenance::class)->handle($equipment, $this->manager, 'Révision.', issueId: $issueFor($otherEquipment)->id);
            $this->fail('A work order of another item must be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['issue_id' => ['Cet ordre de travail n’est plus ouvert pour ce matériel.']], $exception->errors());
        }

        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_the_expected_return_and_vendor_are_recorded_and_validated(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $expectedBackOn = now($this->station->timezone)->addDays(10)->toDateString();

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Nettoyage capteur.',
                'expected_back_on' => now($this->station->timezone)->subDay()->toDateString(),
                'vendor' => str_repeat('a', 161),
            ])
            ->assertSessionHasErrors(['expected_back_on' => 'Le retour prévu ne peut pas être dans le passé.', 'vendor']);
        $this->post(route('equipment.maintenance.store', $equipment), [
            'description' => 'Nettoyage capteur.',
            'expected_back_on' => '15/01/2027',
        ])->assertSessionHasErrors('expected_back_on');

        $this->assertTrue(EquipmentIssue::query()->doesntExist());

        $this->post(route('equipment.maintenance.store', $equipment), [
            'description' => 'Nettoyage capteur.',
            'expected_back_on' => $expectedBackOn,
            'vendor' => '  Service Caméra Lausanne ',
        ])->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->sole();

        $this->assertSame($expectedBackOn, $issue->expected_back_on->toDateString());
        $this->assertSame('Service Caméra Lausanne', $issue->vendor);
        $this->assertSame([
            'description' => 'Nettoyage capteur.',
            'issue_type' => 'maintenance',
            'expected_back_on' => $expectedBackOn,
            'vendor' => 'Service Caméra Lausanne',
        ], LedgerEntry::query()->sole()->payload);
    }

    public function test_crews_of_upcoming_reservations_are_warned_when_their_equipment_enters_maintenance(): void
    {
        $this->station->update(['name' => 'Studio Nord', 'timezone' => 'UTC']);
        $requester = $this->createStationMember($this->station);
        $responsible = $this->createStationMember($this->station);
        $outsider = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-7', 'name' => 'Caméra FX6']);
        $expectedBackOn = now()->addDays(5)->toDateString();

        $approved = $this->reservationFor($equipment, [
            'title' => 'Tournage Vevey',
            'requested_by_id' => $requester->id,
            'responsible_user_id' => $responsible->id,
            'status' => 'approved',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);
        $requested = $this->reservationFor($equipment, [
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'status' => 'requested',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(4),
        ]);
        $afterReturn = $this->reservationFor($equipment, [
            'requested_by_id' => $outsider->id,
            'responsible_user_id' => $outsider->id,
            'status' => 'approved',
            'starts_at' => now()->addDays(8),
            'ends_at' => now()->addDays(9),
        ]);
        $this->reservationFor($equipment, [
            'requested_by_id' => $outsider->id,
            'responsible_user_id' => $outsider->id,
            'status' => 'completed',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDays(2),
        ], 'returned');
        $this->reservationFor($equipment, [
            'requested_by_id' => $outsider->id,
            'responsible_user_id' => $outsider->id,
            'status' => 'cancelled',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);

        $this->actingAs($this->manager)
            ->getJson(route('equipment.maintenance.impact', $equipment))
            ->assertOk()
            ->assertJsonCount(3, 'reservations')
            ->assertJsonPath('reservations.0.id', $approved->id)
            ->assertJsonPath('reservations.0.title', 'Tournage Vevey')
            ->assertJsonPath('reservations.0.status', 'approved')
            ->assertJsonPath('reservations.0.responsible_user.name', $responsible->name)
            ->assertJsonPath('reservations.1.id', $requested->id)
            ->assertJsonPath('reservations.2.id', $afterReturn->id);

        $this->post(route('equipment.maintenance.store', $equipment), [
            'description' => 'Nettoyage capteur.',
            'expected_back_on' => $expectedBackOn,
        ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Maintenance démarrée. Le matériel est maintenant indisponible. 2 réservations à venir sont impactées : leurs responsables ont été prévenus.',
            ]);

        foreach ([$requester, $responsible] as $recipient) {
            $notification = $recipient->notifications()->sole();

            $this->assertSame('reservations', $notification->data['category']);
            $this->assertSame('Matériel réservé indisponible', $notification->data['title']);
            $this->assertSame(
                '[Studio Nord] CAM-7 · Caméra FX6, réservé pour « Tournage Vevey », est parti en maintenance. Retour prévu le '
                .now()->addDays(5)->format('d.m.Y').'. Adaptez la réservation ou contactez un responsable.',
                $notification->data['body'],
            );
            $this->assertSame('/reservations/'.$approved->id, $notification->data['action_path']);
            $this->assertSame('reservation_equipment_unavailable', $notification->data['kind']);
            $this->assertSame($approved->id, $notification->data['reservation_id']);
            $this->assertSame($equipment->id, $notification->data['equipment_item_id']);
            $this->assertSame($this->station->id, $notification->data['station_id']);
        }

        $this->assertSame(0, $outsider->notifications()->count());
        $this->assertSame(0, $this->manager->notifications()->count());
        $this->assertSame('approved', $approved->fresh()->status->value);
    }

    public function test_the_expected_return_bounds_the_warned_reservations_in_the_station_timezone(): void
    {
        $this->travelTo(Carbon::parse('2026-08-10 12:00:00', 'UTC'));
        $this->station->update(['timezone' => 'America/New_York']);
        $crew = $this->createStationMember($this->station);
        $laterCrew = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $lastEveningBeforeReturn = $this->reservationFor($equipment, [
            'requested_by_id' => $crew->id,
            'responsible_user_id' => $crew->id,
            'status' => 'approved',
            'starts_at' => Carbon::parse('2026-08-12 20:00', 'America/New_York')->utc(),
            'ends_at' => Carbon::parse('2026-08-14 18:00', 'America/New_York')->utc(),
        ]);
        $this->reservationFor($equipment, [
            'requested_by_id' => $laterCrew->id,
            'responsible_user_id' => $laterCrew->id,
            'status' => 'approved',
            'starts_at' => Carbon::parse('2026-08-13 00:30', 'America/New_York')->utc(),
            'ends_at' => Carbon::parse('2026-08-14 18:00', 'America/New_York')->utc(),
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Nettoyage capteur.',
                'expected_back_on' => '2026-08-12',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Maintenance démarrée. Le matériel est maintenant indisponible. 1 réservation à venir est impactée : ses responsables ont été prévenus.',
            ]);

        $notification = $crew->notifications()->sole();
        $this->assertSame($lastEveningBeforeReturn->id, $notification->data['reservation_id']);
        $this->assertStringContainsString('Retour prévu le 12.08.2026.', $notification->data['body']);
        $this->assertSame(0, $laterCrew->notifications()->count());
    }

    public function test_the_maintenance_impact_is_manager_only_and_station_scoped(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $member = $this->createStationMember($this->station);

        $this->actingAs($member)
            ->getJson(route('equipment.maintenance.impact', $equipment))
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->getJson(route('equipment.maintenance.impact', EquipmentItem::factory()->for($this->createStation())->create()))
            ->assertNotFound();
        $this->actingAs($this->manager)
            ->getJson(route('equipment.maintenance.impact', $equipment))
            ->assertOk()
            ->assertExactJson(['reservations' => []]);
    }

    public function test_the_maintenance_description_is_required(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), ['description' => ''])
            ->assertSessionHasErrors(['description' => 'Décrivez la maintenance à effectuer.']);
    }

    public function test_station_members_cannot_start_maintenance(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($member)
            ->post(route('equipment.maintenance.store', $equipment), [
                'description' => 'Attempt to take the item out of service.',
            ])
            ->assertForbidden();

        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
        $this->assertTrue(EquipmentIssue::query()->doesntExist());
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_managers_without_the_issue_permission_cannot_start_maintenance(): void
    {
        $this->revokeMaterialPermission($this->manager, EquipmentIssuePolicy::MANAGE);
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), ['description' => 'Calibrate.'])
            ->assertForbidden();

        $this->assertTrue(EquipmentIssue::query()->doesntExist());
    }

    public function test_equipment_of_another_station_is_not_found(): void
    {
        $equipment = EquipmentItem::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $equipment), ['description' => 'Calibrate.'])
            ->assertNotFound();

        $this->assertTrue(EquipmentIssue::query()->doesntExist());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reservationFor(EquipmentItem $equipment, array $attributes, string $itemStatus = 'reserved'): Reservation
    {
        $reservation = Reservation::factory()->for($this->station)->create($attributes);
        $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => $itemStatus]);

        return $reservation;
    }
}
