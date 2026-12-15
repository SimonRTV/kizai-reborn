<?php

namespace Tests\Feature;

use App\Actions\Checkouts\RefreshReservationCustodyStatus;
use App\Actions\Reservations\ReservationConflictService;
use App\Enums\ConditionReportPhase;
use App\Enums\LedgerEventType;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Media;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationCustodyTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $borrower;

    private Location $location;

    private Location $returnLocation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['self_return_requires_inspection' => true]);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->borrower = $this->createStationMember($this->station, 'member', canAutoApprove: true, canSelfService: true);
        $this->location = Location::factory()->for($this->station)->create(['name' => 'Equipment room']);
        $this->returnLocation = Location::factory()->for($this->station)->create(['name' => 'Return desk']);
    }

    public function test_checkout_honors_only_an_override_covering_every_current_hard_conflict(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $startsAt = now()->addDay();
        $blocking = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(4),
        ]);
        $blocking->items()->create(['equipment_item_id' => $equipment->id]);
        $target = $this->reservation($this->manager, [
            'status' => 'requested',
            'starts_at' => $startsAt->addHour(),
            'ends_at' => $startsAt->addHours(5),
        ]);
        $line = $target->items()->create(['equipment_item_id' => $equipment->id]);
        $payload = ['items' => [[
            'reservation_item_id' => $line->id,
            'condition' => 'good',
            'notes' => 'Condition checked at the cage.',
        ]]];

        $this->actingAs($this->manager)->post(route('reservations.approve', $target), [
            'conflict_override_reason' => 'Emergency editorial priority approved by operations.',
        ])->assertSessionHasNoErrors();

        $laterConflict = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => $startsAt->addHours(2),
            'ends_at' => $startsAt->addHours(6),
        ]);
        $laterConflict->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $target), $payload)
            ->assertSessionHasErrors([
                'reservation' => "Le matériel {$equipment->asset_tag} présente désormais un conflit de réservation bloquant.",
            ]);

        $laterConflict->update(['status' => 'cancelled']);
        $this->actingAs($this->manager)->post(route('reservations.checkout', $target), $payload)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Sortie du matériel enregistrée.']);

        $this->assertSame('issued', $line->fresh()?->status->value);
    }

    public function test_checkout_reports_newly_unavailable_equipment_in_french(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'MED-001',
            'current_location_id' => $this->location->id,
            'custody_status' => 'checked_out',
        ]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [[
                'reservation_item_id' => $line->id,
                'condition' => 'good',
                'notes' => 'État vérifié avant la remise.',
            ]],
        ])->assertSessionHasErrors([
            'reservation' => 'Le matériel MED-001 est déjà sorti : enregistrez d’abord son retour.',
        ]);
    }

    public function test_checkout_names_the_reservation_that_still_holds_the_equipment(): void
    {
        $this->station->update(['timezone' => 'Europe/Zurich']);
        $equipment = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'CAM-15']);
        $first = $this->reservation($this->manager, [
            'title' => 'Tournage du 15',
            'status' => 'checked_out',
            'starts_at' => '2026-12-15 07:00:00',
            'ends_at' => '2026-12-15 17:00:00',
        ]);
        $first->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);
        $second = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => '2026-12-16 07:00:00',
            'ends_at' => '2026-12-16 17:00:00',
        ]);
        $line = $second->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $second), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good']],
        ])->assertSessionHasErrors([
            'reservation' => 'Le matériel CAM-15 est encore sorti avec la réservation « Tournage du 15 » (retour prévu le 15.12.2026 à 18:00) : enregistrez d’abord son retour.',
        ]);

        // A borrower the holding reservation does not concern is not told its title.
        $own = $this->reservation($this->borrower, ['status' => 'approved', 'handoff_mode' => 'self_service']);
        $ownLine = $own->items()->create(['equipment_item_id' => $equipment->id]);
        $this->actingAs($this->borrower)->post(route('reservations.checkout', $own), [
            'items' => [['reservation_item_id' => $ownLine->id, 'condition' => 'good']],
        ])->assertSessionHasErrors([
            'reservation' => 'Le matériel CAM-15 est encore sorti avec une autre réservation (retour prévu le 15.12.2026 à 18:00) : enregistrez d’abord son retour.',
        ]);

        // While the return awaits inspection, the borrower is not told the title either, but the manager is.
        $equipment->update(['custody_status' => 'pending_inspection']);
        $first->items()->update(['status' => 'return_reported']);
        $this->post(route('reservations.checkout', $own), [
            'items' => [['reservation_item_id' => $ownLine->id, 'condition' => 'good']],
        ])->assertSessionHasErrors(['reservation' => 'Le matériel CAM-15 attend l’inspection de son retour (une autre réservation).']);
        $this->actingAs($this->manager)->post(route('reservations.checkout', $second), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good']],
        ])->assertSessionHasErrors(['reservation' => 'Le matériel CAM-15 attend l’inspection de son retour (la réservation « Tournage du 15 »).']);

        // A borrower whom the holding reservation concerns reads its title.
        $first->update(['requested_by_id' => $this->borrower->id, 'responsible_user_id' => $this->borrower->id]);
        $this->actingAs($this->borrower)->post(route('reservations.checkout', $own), [
            'items' => [['reservation_item_id' => $ownLine->id, 'condition' => 'good']],
        ])->assertSessionHasErrors(['reservation' => 'Le matériel CAM-15 attend l’inspection de son retour (la réservation « Tournage du 15 »).']);

        $this->actingAs($this->manager);
        $equipment->update(['custody_status' => 'available', 'lifecycle_status' => 'maintenance']);
        $this->post(route('reservations.checkout', $second), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good']],
        ])->assertSessionHasErrors([
            'reservation' => 'Le matériel CAM-15 est en maintenance : il doit être remis en service avant de sortir.',
        ]);
    }

    public function test_only_approved_reservations_can_be_handed_over(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $reservation = $this->reservation($this->manager, ['status' => 'requested']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'OK']],
        ])->assertSessionHasErrors(['reservation' => 'Seules les réservations approuvées peuvent être remises.']);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), ['items' => []])
            ->assertSessionHasErrors('items');
    }

    public function test_rolled_back_multi_item_checkout_deletes_evidence_files_already_stored(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
        ]);
        $unavailable = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'custody_status' => 'checked_out',
        ]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $firstLine = $reservation->items()->create(['equipment_item_id' => $first->id]);
        $unavailableLine = $reservation->items()->create(['equipment_item_id' => $unavailable->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [
                [
                    'reservation_item_id' => $firstLine->id,
                    'condition' => 'damaged_usable',
                    'notes' => 'New crack found before handoff.',
                    'damage_acknowledged' => true,
                    'photos' => [UploadedFile::fake()->image('checkout-damage.jpg')],
                ],
                [
                    'reservation_item_id' => $unavailableLine->id,
                    'condition' => 'good',
                    'notes' => 'Condition checked.',
                ],
            ],
        ])->assertSessionHasErrors('reservation');

        $this->assertTrue(ConditionReport::query()->doesntExist());
        $this->assertSame([], Storage::disk('media')->allFiles());
        $this->assertSame(0, Media::query()->count());
        $this->assertSame('available', $first->fresh()?->custody_status->value);
        $this->assertSame('reserved', $firstLine->fresh()?->status->value);
    }

    public function test_damaged_checkouts_require_acknowledgement_and_unusable_items_are_not_issued(): void
    {
        $damaged = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-DMG', 'current_location_id' => $this->location->id]);
        $broken = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-KO', 'current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $damagedLine = $reservation->items()->create(['equipment_item_id' => $damaged->id]);
        $brokenLine = $reservation->items()->create(['equipment_item_id' => $broken->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [[
                'reservation_item_id' => $damagedLine->id,
                'condition' => 'damaged_usable',
                'notes' => 'Rayure profonde.',
                'photos' => [UploadedFile::fake()->image('rayure.jpg')],
            ]],
        ])->assertSessionHasErrors([
            "items.{$damagedLine->id}.damage_acknowledged" => 'Confirmez les dommages existants avant de remettre CAM-DMG.',
        ]);

        $this->post(route('reservations.checkout', $reservation), [
            'items' => [
                [
                    'reservation_item_id' => $damagedLine->id,
                    'condition' => 'damaged_usable',
                    'notes' => 'Rayure profonde.',
                    'damage_acknowledged' => true,
                    'photos' => [UploadedFile::fake()->image('rayure.jpg')],
                ],
                [
                    'reservation_item_id' => $brokenLine->id,
                    'condition' => 'unusable',
                    'notes' => 'Objectif cassé.',
                    'photos' => [UploadedFile::fake()->image('casse.jpg')],
                ],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('issued', $damagedLine->fresh()?->status->value);
        $this->assertSame('not_issued', $brokenLine->fresh()?->status->value);
        $this->assertSame('Objectif cassé.', $brokenLine->fresh()?->not_issued_reason);
        $this->assertSame('maintenance', $broken->fresh()?->lifecycle_status->value);
        $this->assertSame('available', $broken->fresh()?->custody_status->value);
        $this->assertSame('checked_out', $reservation->fresh()?->status->value);
        $this->assertSame(2, EquipmentIssue::query()->count());
        // The unusable line never left the store: it is ledgered apart ("equipment.updated", not issued)
        // instead of being listed inside the checkout entry.
        $this->assertSame(
            ['issue.opened', 'issue.opened', 'equipment.updated', 'equipment.checked_out'],
            LedgerEntry::query()->orderBy('sequence')->pluck('event_type')->map->value->all(),
        );
        $notIssued = LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentUpdated)->sole();
        $this->assertSame([$broken->id], $notIssued->items->pluck('equipment_item_id')->all());
        $this->assertSame(['not_issued' => true, 'reasons' => [$broken->id => 'Objectif cassé.']], $notIssued->payload);
        $this->assertSame('maintenance', $notIssued->items->sole()->after_state['lifecycle_status']);
        $checkedOut = LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentCheckedOut)->sole();
        $this->assertSame([$damaged->id], $checkedOut->items->pluck('equipment_item_id')->all());
    }

    public function test_manager_handoff_cannot_be_checked_out_by_the_responsible_borrower(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
        ]);
        $reservation = $this->reservation($this->borrower, [
            'handoff_mode' => 'manager',
            'status' => 'approved',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);
        $payload = ['items' => [[
            'reservation_item_id' => $line->id,
            'condition' => 'good',
            'notes' => 'Equipment checked before handoff.',
        ]]];

        $this->actingAs($this->borrower)
            ->post(route('reservations.checkout', $reservation), $payload)
            ->assertForbidden();

        $this->assertSame('reserved', $line->fresh()?->status->value);
        $this->assertSame('available', $equipment->fresh()?->custody_status->value);

        $this->actingAs($this->manager)
            ->post(route('reservations.checkout', $reservation), $payload)
            ->assertSessionHasNoErrors();
    }

    public function test_custody_routes_hide_other_station_reservations_and_respect_permissions(): void
    {
        $otherStation = $this->createStation();
        $foreign = Reservation::factory()->for($otherStation)->create(['status' => 'approved']);

        $this->actingAs($this->manager)
            ->post(route('reservations.checkout', $foreign), ['items' => []])
            ->assertNotFound();
        $this->post(route('reservations.returns.store', $foreign), ['items' => []])->assertNotFound();
        $this->patch(route('reservations.returns.update', $foreign), ['items' => []])->assertNotFound();

        $reservation = $this->reservation($this->borrower, ['status' => 'checked_out', 'handoff_mode' => 'self_service']);
        $this->actingAs($this->borrower)
            ->patch(route('reservations.returns.update', $reservation), ['items' => []])
            ->assertForbidden();

        $this->revokeMaterialPermission($this->manager, ReservationPolicy::INSPECT_RETURNS);
        $this->actingAs($this->manager)
            ->patch(route('reservations.returns.update', $reservation), ['items' => []])
            ->assertForbidden();
    }

    public function test_self_service_supports_partial_checkout_return_and_manager_inspection(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001', 'current_location_id' => $this->location->id]);
        $second = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'AUD-001', 'current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->borrower, [
            'handoff_mode' => 'self_service',
            'status' => 'approved',
        ]);
        $firstLine = $reservation->items()->create(['equipment_item_id' => $first->id]);
        $secondLine = $reservation->items()->create(['equipment_item_id' => $second->id]);

        $this->actingAs($this->borrower)->post(route('reservations.checkout', $reservation), [
            'items' => [[
                'reservation_item_id' => $firstLine->id,
                'condition' => 'good',
                'notes' => 'Camera body and battery checked at the equipment room.',
            ]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('issued', $firstLine->fresh()?->status->value);
        $this->assertSame('reserved', $secondLine->fresh()?->status->value);

        $this->actingAs($this->borrower)->post(route('reservations.checkout', $reservation), [
            'items' => [[
                'reservation_item_id' => $secondLine->id,
                'condition' => 'good',
                'notes' => 'Audio kit complete and working.',
            ]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('issued', $secondLine->fresh()?->status->value);
        $this->assertSame('checked_out', $reservation->fresh()?->status->value);

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), [
            'items' => [[
                'reservation_item_id' => $firstLine->id,
                'condition' => 'good',
                'notes' => 'Returned to the desk in the padded case.',
                'location_id' => $this->returnLocation->id,
            ]],
        ])->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Retour du matériel enregistré.']);
        $this->assertSame('pending_inspection', $first->fresh()?->custody_status->value);
        $this->assertSame('checked_out', $second->fresh()?->custody_status->value);
        $this->assertSame('return_reported', $firstLine->fresh()?->status->value);
        $this->assertSame('checked_out', $reservation->fresh()?->status->value);

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), [
            'items' => [[
                'reservation_item_id' => $secondLine->id,
                'condition' => 'good',
                'notes' => 'Returned to the same desk.',
                'location_id' => $this->returnLocation->id,
            ]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('return_pending', $reservation->fresh()?->status->value);

        foreach ([$firstLine, $secondLine] as $line) {
            $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
                'items' => [[
                    'reservation_item_id' => $line->id,
                    'condition' => 'good',
                    'disposition' => 'active',
                    'notes' => 'Inspected and accepted into service.',
                    'location_id' => $this->returnLocation->id,
                ]],
            ])->assertSessionHasNoErrors()
                ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Inspection du retour acceptée.']);
        }

        $this->assertSame('completed', $reservation->fresh()?->status->value);
        $this->assertSame('available', $first->fresh()?->custody_status->value);
        $this->assertSame($this->returnLocation->id, $first->fresh()?->current_location_id);
        $this->assertSame(2, LedgerEntry::query()->where('event_type', 'equipment.checked_out')->count());
        $this->assertSame(2, LedgerEntry::query()->where('event_type', 'equipment.return_reported')->count());
        $this->assertSame(2, LedgerEntry::query()->where('event_type', 'equipment.return_accepted')->count());
    }

    public function test_returns_require_a_location_unless_missing_and_inspection_requires_one_too(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['custody_status' => 'checked_out']);
        $reservation = $this->reservation($this->borrower, ['status' => 'checked_out', 'handoff_mode' => 'self_service']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Rendu.']],
        ])->assertSessionHasErrors(["items.{$line->id}.location_id" => 'Sélectionnez l’emplacement de retour.']);

        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Rendu.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Inspecté.']],
        ])->assertSessionHasErrors(["items.{$line->id}.location_id" => 'Sélectionnez l’emplacement du retour accepté.']);

        $this->patch(route('reservations.returns.update', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Inspecté.', 'location_id' => $this->returnLocation->id, 'disposition' => 'maintenance']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('maintenance', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame('maintenance', ConditionReport::query()->latest('id')->firstOrFail()->disposition?->value);

        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Again.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasErrors(['reservation' => 'Aucun matériel de cette réservation n’est en attente de retour.']);
    }

    public function test_inspection_cannot_return_unusable_equipment_to_service(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'condition' => 'unusable',
            'custody_status' => 'pending_inspection',
        ]);
        $reservation = $this->reservation($this->borrower, ['status' => 'return_pending', 'handoff_mode' => 'self_service']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'return_reported']);

        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
            'items' => [[
                'reservation_item_id' => $line->id,
                'condition' => 'unusable',
                'disposition' => 'active',
                'notes' => 'Objectif fissuré.',
                'location_id' => $this->returnLocation->id,
                'photos' => [UploadedFile::fake()->image('fissure.jpg')],
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('maintenance', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame('maintenance', ConditionReport::query()->latest('id')->firstOrFail()->disposition?->value);
        $this->assertSame('completed', $reservation->fresh()?->status->value);
        $this->assertSame('damage', EquipmentIssue::query()->sole()->type->value);
    }

    public function test_immediate_self_return_is_controlled_by_station_policy(): void
    {
        $this->station->update(['self_return_requires_inspection' => false]);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'custody_status' => 'checked_out',
        ]);
        $reservation = $this->reservation($this->borrower, [
            'handoff_mode' => 'self_service',
            'status' => 'checked_out',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), [
            'items' => [[
                'reservation_item_id' => $line->id,
                'condition' => 'good',
                'notes' => 'Returned clean and complete.',
                'location_id' => $this->returnLocation->id,
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('completed', $reservation->fresh()?->status->value);
        $this->assertSame('available', $equipment->fresh()?->custody_status->value);
        $this->assertSame(ConditionReportPhase::ReturnAccepted, ConditionReport::query()->latest('id')->firstOrFail()->phase);
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::ReturnAccepted)->exists());
    }

    public function test_damage_evidence_is_private_and_served_only_to_participants_and_managers(): void
    {
        $this->station->update(['self_return_requires_inspection' => false]);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'custody_status' => 'checked_out',
        ]);
        $reservation = $this->reservation($this->borrower, [
            'handoff_mode' => 'self_service',
            'status' => 'checked_out',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);
        $payload = [
            'items' => [[
                'reservation_item_id' => $line->id,
                'condition' => 'damaged_usable',
                'notes' => 'Loose top handle discovered after the field shoot.',
                'location_id' => $this->returnLocation->id,
            ]],
        ];

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), $payload)
            ->assertSessionHasErrors(["items.{$line->id}.photos" => "Une preuve photo est obligatoire pour {$equipment->asset_tag}."]);

        $payload['items'][0]['photos'] = [UploadedFile::fake()->image('damage.jpg')];
        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), $payload)
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->firstOrFail();
        $report = $issue->conditionReport;
        $this->assertInstanceOf(ConditionReport::class, $report);
        $photo = $report->attachments->firstOrFail();
        $this->assertSame('maintenance', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame('damage', $issue->type->value);
        $this->assertSame('private', $photo->visibility);
        Storage::disk('media')->assertExists($photo->path);
        $evidenceUrl = route('evidence.show', ['condition_report' => $report, 'media' => $photo]);

        $this->actingAs($this->manager)->get($evidenceUrl)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->borrower)->get($evidenceUrl)->assertOk();
        $this->actingAs($this->borrower)->get($evidenceUrl.'?size=thumb')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $unrelatedMember = $this->createStationMember($this->station);
        $this->actingAs($unrelatedMember)->get($evidenceUrl)->assertForbidden();

        $outsider = $this->createStationMember($this->createStation(), 'manager');
        $this->actingAs($outsider)->get($evidenceUrl)->assertNotFound();

        $otherReport = ConditionReport::factory()->create(['station_id' => $this->station->id]);
        $this->actingAs($this->manager)
            ->get(route('evidence.show', ['condition_report' => $otherReport, 'media' => $photo]))
            ->assertNotFound();
    }

    public function test_an_early_pickup_is_refused_when_another_approved_reservation_needs_the_equipment_first(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-EARLY', 'current_location_id' => $this->location->id]);
        $intervening = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addDay(),
        ]);
        $intervening->items()->create(['equipment_item_id' => $equipment->id]);
        $target = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(3),
        ]);
        $line = $target->items()->create(['equipment_item_id' => $equipment->id]);
        $payload = ['items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Vérifié.']]];

        // The booked periods do not overlap, but handing over now would keep the camera out during the other booking.
        $this->actingAs($this->manager)->post(route('reservations.checkout', $target), $payload)
            ->assertSessionHasErrors([
                'reservation' => 'Le matériel CAM-EARLY est réservé par une autre réservation approuvée avant le début de celle-ci : il ne peut pas être remis en avance.',
            ]);
        $this->assertSame('reserved', $line->fresh()?->status->value);
        $this->assertSame('available', $equipment->fresh()?->custody_status->value);
        $this->assertTrue(ConditionReport::query()->doesntExist());

        // A request that is not approved yet reserves nothing: the early pickup goes through...
        $intervening->update(['status' => 'requested']);
        $this->post(route('reservations.checkout', $target), $payload)->assertSessionHasNoErrors();
        $this->assertSame('issued', $line->fresh()?->status->value);

        // ...and from then on the pending request sees the equipment as taken (real custody, not the booked period).
        $conflicts = app(ReservationConflictService::class)->summariesFor($intervening->fresh(), $this->manager);
        $this->assertSame([$target->id], $conflicts->pluck('id')->all());
        $this->post(route('reservations.approve', $intervening))
            ->assertSessionHasErrors('conflict_override_reason');
    }

    public function test_a_handover_after_the_booked_period_is_refused_when_another_approved_reservation_now_needs_the_equipment(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-LATE', 'current_location_id' => $this->location->id]);
        $expired = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => now()->subHours(5),
            'ends_at' => now()->subHours(2),
        ]);
        $line = $expired->items()->create(['equipment_item_id' => $equipment->id]);
        $current = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(3),
        ]);
        $current->items()->create(['equipment_item_id' => $equipment->id]);
        $payload = ['items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Vérifié.']]];

        // The booked periods do not overlap, but the camera would leave now, in the middle of the other booking.
        $this->actingAs($this->manager)->post(route('reservations.checkout', $expired), $payload)
            ->assertSessionHasErrors([
                'reservation' => 'La période de cette réservation est terminée et le matériel CAM-LATE est attendu par une autre réservation approuvée : il ne peut plus être remis.',
            ]);
        $this->assertSame('reserved', $line->fresh()?->status->value);
        $this->assertSame('available', $equipment->fresh()?->custody_status->value);

        // Without a booking that needs it now, a late handover still goes through.
        $current->update(['starts_at' => now()->addHour()]);
        $this->post(route('reservations.checkout', $expired), $payload)->assertSessionHasNoErrors();
        $this->assertSame('issued', $line->fresh()?->status->value);
    }

    public function test_a_conflict_override_recorded_on_either_reservation_covers_the_pair_at_checkout(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-PAIR', 'current_location_id' => $this->location->id]);
        $startsAt = now()->addDay();
        $approvedCleanly = $this->reservation($this->manager, [
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(4),
        ]);
        $firstLine = $approvedCleanly->items()->create(['equipment_item_id' => $equipment->id]);
        $overriding = $this->reservation($this->manager, [
            'status' => 'requested',
            'starts_at' => $startsAt->addHour(),
            'ends_at' => $startsAt->addHours(5),
        ]);
        $secondLine = $overriding->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->post(route('reservations.approve', $overriding), [
            'conflict_override_reason' => 'Les deux équipes partagent la caméra sur place.',
        ])->assertSessionHasNoErrors();

        $service = app(ReservationConflictService::class);
        $this->assertSame([$approvedCleanly->id], $service->overriddenReservationIds($overriding->fresh())->all());
        $this->assertSame([], $service->overriddenReservationIds($approvedCleanly)->all());
        $this->assertTrue($service->overrideCoversPair($approvedCleanly, $overriding->fresh()));

        // The reservation that was approved first, without any conflict, is not blocked by the override it suffered.
        $this->post(route('reservations.checkout', $approvedCleanly), [
            'items' => [['reservation_item_id' => $firstLine->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('issued', $firstLine->fresh()?->status->value);

        // Physical custody stays the hard guard: the same camera cannot leave twice.
        $this->post(route('reservations.checkout', $overriding), [
            'items' => [['reservation_item_id' => $secondLine->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasErrors(['reservation' => "Le matériel CAM-PAIR est encore sorti avec la réservation « {$approvedCleanly->title} » (retour prévu le {$approvedCleanly->ends_at->copy()->setTimezone($this->station->timezone)->format('d.m.Y à H:i')}) : enregistrez d’abord son retour."]);
        $this->assertSame('reserved', $secondLine->fresh()?->status->value);
    }

    public function test_a_second_partial_handover_keeps_the_first_checkout_time(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $second = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $firstLine = $reservation->items()->create(['equipment_item_id' => $first->id]);
        $secondLine = $reservation->items()->create(['equipment_item_id' => $second->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $firstLine->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasNoErrors();
        $firstCheckoutAt = $reservation->fresh()?->checked_out_at;
        $this->assertNotNull($firstCheckoutAt);

        $this->travel(2)->hours();
        $this->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $secondLine->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($firstCheckoutAt->equalTo($reservation->fresh()?->checked_out_at));
        $this->assertTrue($secondLine->fresh()?->issued_at?->greaterThan($firstCheckoutAt));

        // Lines that already left cannot be handed over again.
        $this->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $firstLine->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasErrors(['items' => 'Sélectionnez au moins un élément réservé à remettre.']);
    }

    public function test_a_handover_where_nothing_leaves_does_not_record_a_checkout(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-LOST', 'current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        // A missing item cannot be photographed: the note is enough.
        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'missing', 'notes' => 'Introuvable au dépôt.']],
        ])->assertSessionHasNoErrors();

        $reservation->refresh();
        $this->assertSame('not_issued', $line->fresh()?->status->value);
        $this->assertSame('completed', $reservation->status->value);
        $this->assertNull($reservation->checked_out_at);
        $this->assertSame('missing', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame('missing', EquipmentIssue::query()->sole()->type->value);
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentCheckedOut)->exists());
        $this->assertSame(
            ['not_issued' => true, 'reasons' => [$equipment->id => 'Introuvable au dépôt.']],
            LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentUpdated)->sole()->payload,
        );
    }

    public function test_known_damage_that_did_not_change_needs_no_new_photo_and_opens_no_issue(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-SCRATCH',
            'condition' => 'damaged_usable',
            'current_location_id' => $this->location->id,
        ]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        // The borrower still acknowledges the known damage, but nobody has to photograph the same scratch again.
        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'damaged_usable', 'notes' => 'Rayure connue.']],
        ])->assertSessionHasErrors(["items.{$line->id}.damage_acknowledged"]);

        $this->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'damaged_usable', 'notes' => 'Rayure connue.', 'damage_acknowledged' => true]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('issued', $line->fresh()?->status->value);

        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'damaged_usable', 'notes' => 'Même rayure.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertSame('returned', $line->fresh()?->status->value);
        $this->assertSame('active', $equipment->lifecycle_status->value);
        $this->assertSame('available', $equipment->custody_status->value);
        $this->assertSame('active', ConditionReport::query()->latest('id')->firstOrFail()->disposition?->value);
        $this->assertSame(0, EquipmentIssue::query()->count());
        $this->assertSame(0, Media::query()->count());
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::IssueOpened)->exists());

        // A condition that did change still needs its evidence.
        $next = $this->reservation($this->manager, ['status' => 'approved']);
        $nextLine = $next->items()->create(['equipment_item_id' => $equipment->id]);
        $this->post(route('reservations.checkout', $next), [
            'items' => [['reservation_item_id' => $nextLine->id, 'condition' => 'unusable', 'notes' => 'Écran cassé.']],
        ])->assertSessionHasErrors(["items.{$nextLine->id}.photos" => 'Une preuve photo est obligatoire pour CAM-SCRATCH.']);
    }

    public function test_a_note_is_only_required_when_the_condition_is_not_good(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->manager, ['status' => 'approved']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'worn']],
        ])->assertSessionHasErrors(['items.0.notes' => 'Ajoutez une note : l’état constaté n’est pas « Bon ».']);

        $this->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('issued', $line->fresh()?->status->value);

        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'worn', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasErrors('items.0.notes');

        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('returned', $line->fresh()?->status->value);
        $this->assertSame('', ConditionReport::query()->latest('id')->firstOrFail()->notes);

        // At inspection, equipment sent to maintenance always gets a note: it becomes the work order.
        $selfService = $this->reservation($this->borrower, ['status' => 'return_pending', 'handoff_mode' => 'self_service']);
        $reported = EquipmentItem::factory()->for($this->station)->pendingInspection()->create();
        $reportedLine = $selfService->items()->create(['equipment_item_id' => $reported->id, 'status' => 'return_reported']);
        $this->patch(route('reservations.returns.update', $selfService), [
            'items' => [['reservation_item_id' => $reportedLine->id, 'condition' => 'good', 'disposition' => 'maintenance', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasErrors(['items.0.notes' => 'Ajoutez une note : elle décrit le travail à faire en maintenance.']);
        $this->patch(route('reservations.returns.update', $selfService), [
            'items' => [['reservation_item_id' => $reportedLine->id, 'condition' => 'worn', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasErrors(['items.0.notes' => 'Ajoutez une note : l’état constaté n’est pas « Bon ».']);
        $this->patch(route('reservations.returns.update', $selfService), [
            'items' => [['reservation_item_id' => $reportedLine->id, 'condition' => 'good', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('returned', $reportedLine->fresh()?->status->value);
    }

    public function test_missing_equipment_is_returned_with_a_note_but_without_photo_or_location(): void
    {
        $lostAtDesk = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['current_location_id' => $this->location->id]);
        $lostInField = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->borrower, ['status' => 'checked_out', 'handoff_mode' => 'self_service']);
        $deskLine = $reservation->items()->create(['equipment_item_id' => $lostAtDesk->id, 'status' => 'issued']);
        $fieldLine = $reservation->items()->create(['equipment_item_id' => $lostInField->id, 'status' => 'issued']);

        $this->actingAs($this->borrower)->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $fieldLine->id, 'condition' => 'missing']],
        ])->assertSessionHasErrors('items.0.notes');

        // The borrower reports the loss: it waits for inspection like any other self-reported return.
        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $fieldLine->id, 'condition' => 'missing', 'notes' => 'Perdu pendant le tournage.']],
        ])->assertSessionHasNoErrors();
        $lostInField->refresh();
        $this->assertSame('return_reported', $fieldLine->fresh()?->status->value);
        $this->assertSame('pending_inspection', $lostInField->custody_status->value);
        $this->assertSame('active', $lostInField->lifecycle_status->value);
        $this->assertNull($lostInField->current_location_id);
        $this->assertSame(0, EquipmentIssue::query()->count());

        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
            'items' => [['reservation_item_id' => $fieldLine->id, 'condition' => 'missing', 'disposition' => 'active', 'notes' => 'Perte confirmée.']],
        ])->assertSessionHasNoErrors();
        $lostInField->refresh();
        $this->assertSame('missing', $fieldLine->fresh()?->status->value);
        $this->assertSame('missing', $lostInField->lifecycle_status->value);
        $this->assertSame('available', $lostInField->custody_status->value);
        $this->assertNull($lostInField->current_location_id);
        $this->assertSame('missing', EquipmentIssue::query()->where('equipment_item_id', $lostInField->id)->sole()->type->value);
        $this->assertSame('checked_out', $reservation->fresh()?->status->value);

        // A manager recording the loss at the desk is accepted at once.
        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $deskLine->id, 'condition' => 'missing', 'notes' => 'Jamais rendu.']],
        ])->assertSessionHasNoErrors();
        $lostAtDesk->refresh();
        $this->assertSame('missing', $deskLine->fresh()?->status->value);
        $this->assertSame('missing', $lostAtDesk->lifecycle_status->value);
        $this->assertNull($lostAtDesk->current_location_id);
        $this->assertSame('missing', EquipmentIssue::query()->where('equipment_item_id', $lostAtDesk->id)->sole()->type->value);
        $this->assertSame('completed', $reservation->fresh()?->status->value);
        $this->assertSame(0, Media::query()->count());
        $this->assertSame(2, LedgerEntry::query()->where('event_type', LedgerEventType::IssueOpened)->count());
    }

    public function test_equipment_sent_to_maintenance_at_inspection_always_has_an_open_issue(): void
    {
        $withoutIssue = EquipmentItem::factory()->for($this->station)->pendingInspection()->create(['asset_tag' => 'INS-NEW']);
        $withIssue = EquipmentItem::factory()->for($this->station)->pendingInspection()->create(['asset_tag' => 'INS-KNOWN']);
        $knownIssue = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $withIssue->id,
            'opened_by_id' => $this->manager->id,
            'type' => 'preventive',
        ]);
        $reservation = $this->reservation($this->borrower, ['status' => 'return_pending', 'handoff_mode' => 'self_service']);
        $newLine = $reservation->items()->create(['equipment_item_id' => $withoutIssue->id, 'status' => 'return_reported']);
        $knownLine = $reservation->items()->create(['equipment_item_id' => $withIssue->id, 'status' => 'return_reported']);
        $inspection = fn (int $lineId): array => [
            'reservation_item_id' => $lineId,
            'condition' => 'good',
            'disposition' => 'maintenance',
            'notes' => 'À nettoyer et recalibrer avant la prochaine sortie.',
            'location_id' => $this->returnLocation->id,
        ];

        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
            'items' => [$inspection($newLine->id), $inspection($knownLine->id)],
        ])->assertSessionHasNoErrors();

        // No damage was reported, yet the item is out of service: a maintenance issue lets managers bring it back.
        $opened = EquipmentIssue::query()->where('equipment_item_id', $withoutIssue->id)->sole();
        $this->assertSame('maintenance', $opened->type->value);
        $this->assertSame('open', $opened->status->value);
        $this->assertSame('À nettoyer et recalibrer avant la prochaine sortie.', $opened->description);
        $this->assertSame($reservation->id, $opened->reservation_id);
        $this->assertSame('maintenance', $withoutIssue->fresh()?->lifecycle_status->value);

        // An item that already has an open issue keeps it: no duplicate, no second ledger entry.
        $this->assertSame([$knownIssue->id], EquipmentIssue::query()->where('equipment_item_id', $withIssue->id)->pluck('id')->all());
        $this->assertStringEndsWith("\n\nRetour accepté : À nettoyer et recalibrer avant la prochaine sortie.", (string) $knownIssue->fresh()?->description);
        $this->assertSame('maintenance', $withIssue->fresh()?->lifecycle_status->value);
        $issueEntry = LedgerEntry::query()->where('event_type', LedgerEventType::IssueOpened)->sole();
        $this->assertSame([$withoutIssue->id], $issueEntry->items->pluck('equipment_item_id')->all());
        $this->assertSame('completed', $reservation->fresh()?->status->value);
    }

    public function test_a_new_damage_report_reuses_the_open_damage_issue_of_the_item(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['current_location_id' => $this->location->id]);
        $openDamage = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            'type' => 'damage',
        ]);
        $reservation = $this->reservation($this->borrower, ['status' => 'checked_out', 'handoff_mode' => 'self_service']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);

        $this->actingAs($this->manager)->post(route('reservations.returns.store', $reservation), [
            'items' => [[
                'reservation_item_id' => $line->id,
                'condition' => 'unusable',
                'notes' => 'Ne s’allume plus.',
                'location_id' => $this->returnLocation->id,
                'photos' => [UploadedFile::fake()->image('panne.jpg')],
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$openDamage->id], EquipmentIssue::query()->pluck('id')->all());
        // The single work order keeps what was just observed.
        $this->assertSame("{$openDamage->description}\n\nRetour accepté : Ne s’allume plus.", $openDamage->fresh()?->description);
        $this->assertSame('maintenance', $equipment->fresh()?->lifecycle_status->value);
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::IssueOpened)->exists());
    }

    public function test_lines_never_picked_up_are_released_when_everything_that_left_is_back(): void
    {
        $taken = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $leftBehind = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $reservation = $this->reservation($this->borrower, ['status' => 'approved', 'handoff_mode' => 'self_service']);
        $takenLine = $reservation->items()->create(['equipment_item_id' => $taken->id]);
        $leftBehindLine = $reservation->items()->create(['equipment_item_id' => $leftBehind->id]);

        $this->actingAs($this->borrower)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $takenLine->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('reserved', $leftBehindLine->fresh()?->status->value);

        // A line that was never handed over cannot be "returned".
        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $leftBehindLine->id, 'condition' => 'good', 'notes' => 'Rendu.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasErrors(['items' => 'Sélectionnez au moins un élément sorti à retourner.']);

        $this->post(route('reservations.returns.store', $reservation), [
            'items' => [['reservation_item_id' => $takenLine->id, 'condition' => 'good', 'notes' => 'Rendu.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasNoErrors();

        // Nothing is out any more: the reservation can no longer be handed over, so the reserved line is released.
        $leftBehindLine->refresh();
        $this->assertSame('return_pending', $reservation->fresh()?->status->value);
        $this->assertSame('not_issued', $leftBehindLine->status->value);
        $this->assertSame(RefreshReservationCustodyStatus::RELEASE_REASON, $leftBehindLine->not_issued_reason);
        $this->assertSame('available', $leftBehind->fresh()?->custody_status->value);
        $this->assertSame(
            ['released_equipment_item_ids' => [$leftBehind->id]],
            LedgerEntry::query()->where('event_type', LedgerEventType::ReturnReported)->sole()->payload,
        );
        $this->assertCount(0, app(ReservationConflictService::class)->find(
            $this->station,
            [$leftBehind->id],
            $reservation->starts_at,
            $reservation->ends_at,
        ));

        // Only reported returns can be inspected.
        $this->actingAs($this->manager)->patch(route('reservations.returns.update', $reservation), [
            'items' => [['reservation_item_id' => $leftBehindLine->id, 'condition' => 'good', 'notes' => 'Inspecté.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasErrors(['items' => 'Sélectionnez au moins un retour en attente à accepter.']);

        $this->patch(route('reservations.returns.update', $reservation), [
            'items' => [['reservation_item_id' => $takenLine->id, 'condition' => 'good', 'notes' => 'Inspecté.', 'location_id' => $this->returnLocation->id]],
        ])->assertSessionHasNoErrors();

        $reservation->refresh();
        $this->assertSame('completed', $reservation->status->value);
        $this->assertNotNull($reservation->completed_at);
        $this->assertSame(['not_issued', 'returned'], $reservation->items()->pluck('status')->map->value->sort()->values()->all());
        $this->assertSame([], LedgerEntry::query()->where('event_type', LedgerEventType::ReturnAccepted)->sole()->payload);
    }

    public function test_only_managers_and_the_self_service_responsible_can_report_a_return(): void
    {
        $responsible = $this->createStationMember($this->station, 'member', canSelfService: false);
        $requester = $this->createStationMember($this->station, 'member', canSelfService: true);
        $bystander = $this->createStationMember($this->station, 'member', canSelfService: true);
        $equipment = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['current_location_id' => $this->location->id]);
        $reservation = Reservation::factory()->for($this->station)->checkedOut()->create([
            'requested_by_id' => $requester->id,
            'responsible_user_id' => $responsible->id,
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'issued']);
        $payload = ['items' => [[
            'reservation_item_id' => $line->id,
            'condition' => 'good',
            'notes' => 'Rendu complet.',
            'location_id' => $this->returnLocation->id,
        ]]];

        // Not involved, involved without being responsible, responsible without the self-service right.
        foreach ([$bystander, $requester, $responsible] as $member) {
            $this->actingAs($member)->post(route('reservations.returns.store', $reservation), $payload)->assertForbidden();
        }

        $this->assertSame('issued', $line->fresh()?->status->value);
        $this->assertTrue(ConditionReport::query()->doesntExist());

        // The self-service right is not enough without the `reservations.return` permission.
        $this->station->users()->updateExistingPivot($responsible->id, ['can_self_service' => true]);
        $this->actingAs($responsible->fresh())->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.return', true)->etc());
        $this->revokeMaterialPermission($responsible, ReservationPolicy::RETURN);
        $this->actingAs($responsible->fresh())->post(route('reservations.returns.store', $reservation), $payload)->assertForbidden();
        $this->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.return', false)->etc());

        // A manager takes the equipment back for the borrower: accepted at once, even where borrowers' own
        // returns wait for an inspection.
        $this->actingAs($this->manager)->post(route('reservations.returns.store', $reservation), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame('returned', $line->fresh()?->status->value);
        $this->assertSame('available', $equipment->fresh()?->custody_status->value);
        $this->assertSame('completed', $reservation->fresh()?->status->value);
        $this->assertSame(ConditionReportPhase::ReturnAccepted, ConditionReport::query()->sole()->phase);

        $otherManager = $this->createStationMember($this->station, 'manager');
        $openReservation = $this->reservation($this->borrower, ['status' => 'checked_out']);
        $this->revokeMaterialPermission($otherManager, ReservationPolicy::RETURN);
        $this->actingAs($otherManager->fresh())
            ->post(route('reservations.returns.store', $openReservation), ['items' => []])
            ->assertForbidden();
    }

    public function test_the_reservation_page_names_the_equipment_of_each_condition_report(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-REPORT',
            'name' => 'Caméra de reportage',
            'current_location_id' => $this->location->id,
        ]);
        $reservation = $this->reservation($this->borrower, ['status' => 'approved', 'handoff_mode' => 'self_service']);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->borrower)->post(route('reservations.checkout', $reservation), [
            'items' => [['reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'Vérifié.']],
        ])->assertSessionHasNoErrors();

        $this->get(route('reservations.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservation.condition_reports', 1)
                ->where('reservation.condition_reports.0.equipment_item', [
                    'id' => $equipment->id,
                    'asset_tag' => 'CAM-REPORT',
                    'name' => 'Caméra de reportage',
                ])
                // Once equipment is out, the borrower can no longer cancel the reservation.
                ->where('permissions.cancel', false)
                ->where('permissions.return', true)
                ->etc());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(User $requester, array $attributes = []): Reservation
    {
        return Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $requester->id,
            'responsible_user_id' => $requester->id,
            ...$attributes,
        ]);
    }
}
