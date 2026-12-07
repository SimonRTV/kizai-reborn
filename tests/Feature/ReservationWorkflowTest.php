<?php

namespace Tests\Feature;

use App\Actions\Reservations\CancelReservation;
use App\Actions\Reservations\RejectReservation;
use App\Actions\Reservations\SaveReservation;
use App\Enums\LedgerEventType;
use App\Enums\ReservationStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationWorkflowTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $borrower;

    private Location $location;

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
        Location::factory()->for($this->station)->create(['name' => 'Return desk']);
    }

    public function test_reservations_use_ulids_for_route_model_binding(): void
    {
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
        ]);

        $this->assertTrue(Str::isUlid($reservation->id));
        $this->assertStringEndsWith("/reservations/{$reservation->id}", route('reservations.show', $reservation));

        $this->actingAs($this->borrower)
            ->get(route('reservations.show', 1))
            ->assertNotFound();
    }

    public function test_reservation_details_expose_active_potential_conflicts_and_shared_equipment(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-CONFLICT']);
        $startsAt = now()->addDay()->startOfHour();
        $reservation = $this->reservationFor($this->borrower, 'approved', $startsAt, $startsAt->addHours(4), [$equipment]);
        $conflict = $this->reservationFor($this->manager, 'requested', $startsAt->addHour(), $startsAt->addHours(5), [$equipment]);
        $this->reservationFor($this->manager, 'approved', $reservation->ends_at, $reservation->ends_at->addHours(2), [$equipment]);

        $this->actingAs($this->borrower)
            ->get(route('reservations.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Show')
                ->has('reservation.potential_conflicts', 1)
                ->where('reservation.potential_conflicts.0.id', $conflict->id)
                ->where('reservation.potential_conflicts.0.status', 'requested')
                ->where('reservation.potential_conflicts.0.responsible_user.email', $this->manager->email)
                ->where('reservation.potential_conflicts.0.can_view_details', false)
                ->where('reservation.potential_conflicts.0.title', 'Réservé')
                ->where('reservation.potential_conflicts.0.equipment.0.id', $equipment->id)
                ->where('reservation.potential_conflicts.0.equipment.0.asset_tag', 'CAM-CONFLICT')
                ->has('reservation.condition_reports')
                ->where('permissions.update', false)
                ->where('permissions.approve', false)
                ->where('permissions.repeat', true)
                ->where('timezone', $this->station->timezone)
                ->etc());

        $this->get(route('reservations.show', $conflict))->assertForbidden();
    }

    public function test_members_can_repeat_their_own_reservations_while_managers_can_repeat_any_station_reservation(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $source = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'title' => 'Interview récurrente',
            'purpose' => 'Tournage hebdomadaire',
            'destination' => 'Studio 2',
            'handoff_mode' => 'self_service',
            'status' => 'completed',
        ]);
        $source->items()->create(['equipment_item_id' => $equipment->id]);
        $kit = Kit::factory()->for($this->station)->create();
        $kitItem = EquipmentItem::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($kitItem);
        $source->items()->create(['equipment_item_id' => $kitItem->id, 'source_kit_id' => $kit->id, 'source_kit_name' => $kit->name]);

        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['copy' => $source->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->where('copySource.id', $source->id)
                ->where('copySource.title', 'Interview récurrente')
                ->where('copySource.destination', 'Studio 2')
                ->where('copySource.items', fn (Collection $items): bool => $items->contains('equipment_item_id', $equipment->id) && $items->contains('source_kit_id', $kit->id))
                ->where('defaults.responsible_user_id', $this->borrower->id)
                ->where('defaults.starts_at', null)
                ->where('defaults.ends_at', null)
                ->etc());

        $startsAt = now($this->station->timezone)->addWeek()->startOfHour();
        $this->post(route('reservations.store'), [
            ...$this->reservationPayload($equipment, $this->borrower, $startsAt, $startsAt->addHours(3), $source->title),
            'destination' => $source->destination, 'kit_ids' => [$kit->id], 'submit' => false,
        ])->assertSessionHasNoErrors();
        $copy = Reservation::query()->where('status', ReservationStatus::Draft)->sole();
        $this->assertSame($source->destination, $copy->destination);
        $this->assertTrue($startsAt->equalTo($copy->starts_at));
        $this->assertEqualsCanonicalizing([$equipment->id, $kitItem->id], $copy->items()->pluck('equipment_item_id')->all());
        $this->assertSame(ReservationStatus::Completed, $source->fresh()?->status);

        $otherMember = $this->createStationMember($this->station);
        $otherReservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $otherMember->id,
            'responsible_user_id' => $otherMember->id,
        ]);

        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['copy' => $otherReservation->id]))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->get(route('reservations.create', ['copy' => $otherReservation->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('copySource.id', $otherReservation->id)
                ->where('defaults.responsible_user_id', $otherMember->id)
                ->etc());

        $foreignReservation = Reservation::factory()->create();

        $this->actingAs($this->manager)
            ->get(route('reservations.create', ['copy' => $foreignReservation->id]))
            ->assertNotFound();
    }

    public function test_reservation_form_exposes_permission_aware_handoff_defaults_and_manager_controls(): void
    {
        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['starts_at' => '2026-12-10T09:00', 'ends_at' => '2026-12-10T17:00']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->where('canManage', false)
                ->has('members', 1)
                ->where('defaults.responsible_user_id', $this->borrower->id)
                ->where('defaults.handoff_mode', 'self_service')
                ->where('defaults.starts_at', '2026-12-10T09:00')
                ->where('defaults.ends_at', '2026-12-10T17:00')
                ->where('members', fn (Collection $members): bool => $members->contains(
                    fn (array $member): bool => $member['id'] === $this->borrower->id
                        && $member['can_self_service'] === true,
                ))
                ->etc());

        $restrictedMember = $this->createStationMember($this->station, canSelfService: false);

        $this->actingAs($restrictedMember)
            ->get(route('reservations.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('defaults.responsible_user_id', $restrictedMember->id)
                ->where('defaults.handoff_mode', 'manager')
                ->etc());

        $this->actingAs($this->manager)
            ->get(route('reservations.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', true)
                ->where('defaults.handoff_mode', 'self_service')
                ->has('members', 3)
                ->etc());

        $formPage = (string) file_get_contents(resource_path('js/pages/reservations/Form.vue'));

        $this->assertStringContainsString('<PageHeader', $formPage);
        $this->assertStringNotContainsString('<h1', $formPage);
        $this->assertStringContainsString('v-if="selectedResponsibleCanSelfService"', $formPage);
        $this->assertStringContainsString('v-if="!selectedResponsibleCanSelfService"', $formPage);
        $this->assertStringContainsString('v-if="canManage"', $formPage);
        $this->assertMatchesRegularExpression('/<div\s+v-if="canManage"\s+class="([^"]*)"/', $formPage);
        preg_match('/<div\s+v-if="canManage"\s+class="([^"]*)"/', $formPage, $matches);
        $classes = preg_split('/\s+/', trim($matches[1])) ?: [];
        $this->assertContains('grid', $classes);
        $this->assertContains('gap-2', $classes);
    }

    public function test_members_cannot_assign_reservations_to_another_station_user(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->borrower)->post(route('reservations.store'), [
            'title' => 'Forged assignment',
            'purpose' => 'Attempt to assign another borrower',
            'destination' => 'Studio 2',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $this->manager->id,
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
            'equipment_item_ids' => [$equipment->id],
            'submit' => true,
        ])->assertSessionHasErrors([
            'responsible_user_id' => 'Les membres ne peuvent réserver du matériel que pour eux-mêmes.',
        ]);

        $this->assertTrue(Reservation::query()->doesntExist());
    }

    public function test_self_service_handoff_requires_a_self_service_responsible_person(): void
    {
        $restrictedMember = $this->createStationMember($this->station, canSelfService: false);
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->manager)->post(route('reservations.store'), [
            ...$this->reservationPayload($equipment, $restrictedMember, now()->addDay(), now()->addDays(2)),
        ])->assertSessionHasErrors([
            'handoff_mode' => 'La personne responsable n’est pas autorisée à retirer le matériel en libre-service.',
        ]);

        $this->assertTrue(Reservation::query()->doesntExist());
    }

    public function test_planning_calendar_uses_the_current_full_calendar_vue_integration_and_kizai_theme(): void
    {
        $package = json_decode((string) file_get_contents(base_path('package.json')), true, flags: JSON_THROW_ON_ERROR);
        $planningPage = (string) file_get_contents(resource_path('js/pages/reservations/Index.vue'));
        $theme = (string) file_get_contents(resource_path('js/lib/fullCalendarTheme.ts'));

        $this->assertSame('^7.0.2', $package['dependencies']['@fullcalendar/vue3']);
        $this->assertStringContainsString("from '@fullcalendar/vue3'", $planningPage);
        $this->assertStringContainsString("from '@fullcalendar/vue3/daygrid'", $planningPage);
        $this->assertStringContainsString("from '@fullcalendar/vue3/list'", $planningPage);
        $this->assertStringContainsString('kizaiFullCalendarTheme', $planningPage);
        $this->assertStringNotContainsString('grid-cols-7', $planningPage);
        $this->assertStringContainsString('bg-kizai-mustard', $theme);
        $this->assertStringContainsString('bg-kizai-jade', $theme);
        $this->assertStringContainsString('bg-kizai-terracotta', $theme);
    }

    public function test_trusted_reservations_auto_approve_across_half_open_booking_boundaries(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $startsAt = now()->addDay()->startOfHour();
        $endsAt = $startsAt->addHours(4);

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $startsAt, $endsAt))
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->reservationTitled('Morning production')->status->value);

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $endsAt, $endsAt->addHours(2), 'Second shift'))
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->reservationTitled('Second shift')->status->value);

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $startsAt->addHour(), $endsAt->addHour(), 'Overlap'))
            ->assertSessionHasNoErrors();
        $overlap = $this->reservationTitled('Overlap');
        $this->assertSame('requested', $overlap->status->value);

        $this->assertSame([
            LedgerEventType::ReservationCreated,
            LedgerEventType::ReservationApproved,
            LedgerEventType::ReservationCreated,
            LedgerEventType::ReservationApproved,
            LedgerEventType::ReservationCreated,
        ], LedgerEntry::query()->orderBy('sequence')->pluck('event_type')->all());
    }

    public function test_auto_approval_and_conflict_overrides_need_the_approve_permission(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $startsAt = now()->addDay()->startOfHour();
        $this->reservationFor($this->borrower, 'approved', $startsAt, $startsAt->addHours(4), [$equipment]);
        $this->revokeMaterialPermission($this->manager, ReservationPolicy::APPROVE);
        $this->revokeMaterialPermission($this->borrower, ReservationPolicy::APPROVE);

        $this->actingAs($this->manager)
            ->post(route('reservations.store'), [
                ...$this->reservationPayload($equipment, $this->manager, $startsAt->addHour(), $startsAt->addHours(5), 'Override attempt'),
                'conflict_override_reason' => 'Priorité éditoriale.',
            ])
            ->assertSessionHasNoErrors();

        $overrideAttempt = $this->reservationTitled('Override attempt');
        $this->assertSame(ReservationStatus::Requested, $overrideAttempt->status);
        $this->assertNull($overrideAttempt->conflict_override_reason);
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::ConflictOverridden)->exists());

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $startsAt->addHours(6), $startsAt->addHours(8), 'Trusted without permission'))
            ->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Requested, $this->reservationTitled('Trusted without permission')->status);
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::ReservationApproved)->exists());
    }

    public function test_an_approved_reservation_cannot_be_edited_after_a_partial_handover(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $lens = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $startsAt = now()->addHour()->startOfHour();
        $reservation = $this->reservationFor($this->borrower, 'approved', $startsAt, $startsAt->addHours(4), [$camera, $lens]);
        $brokenLine = $reservation->items()->where('equipment_item_id', $lens->id)->sole();

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), [
            'items' => [[
                'reservation_item_id' => $brokenLine->id,
                'condition' => 'unusable',
                'notes' => 'Objectif cassé.',
                'photos' => [UploadedFile::fake()->image('casse.jpg')],
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Approved, $reservation->fresh()?->status);
        $report = ConditionReport::query()->sole();
        $evidence = $report->attachments()->sole();

        $this->actingAs($this->manager)
            ->put(route('reservations.update', $reservation), [
                ...$this->reservationPayload($camera, $this->borrower, $startsAt, $startsAt->addHours(6), 'Edited after handover'),
            ])
            ->assertSessionHasErrors([
                'reservation' => 'Une partie du matériel a déjà été traitée lors de la remise : cette réservation ne peut plus être modifiée.',
            ]);

        $this->assertNotSame('Edited after handover', $reservation->fresh()?->title);
        $this->assertSame(2, $reservation->items()->count());
        $this->assertTrue($report->fresh()?->is($report));
        $this->assertTrue($report->attachments()->whereKey($evidence->id)->exists());
    }

    public function test_drafts_are_saved_without_approval_and_submitted_on_edit(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $member = $this->createStationMember($this->station, canSelfService: true);
        $payload = $this->reservationPayload($equipment, $member, now()->addDay(), now()->addDays(2), 'Draft shoot');

        $this->actingAs($member)
            ->post(route('reservations.store'), [...$payload, 'submit' => false])
            ->assertSessionHasNoErrors();
        $draft = $this->reservationTitled('Draft shoot');
        $this->assertSame(ReservationStatus::Draft, $draft->status);

        $this->actingAs($member)
            ->put(route('reservations.update', $draft), $payload)
            ->assertRedirect(route('reservations.show', $draft))
            ->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Requested, $draft->fresh()?->status);
        $this->assertSame(
            [LedgerEventType::ReservationCreated, LedgerEventType::ReservationUpdated],
            LedgerEntry::query()->orderBy('sequence')->pluck('event_type')->all(),
        );

        $this->actingAs($member)
            ->put(route('reservations.update', $draft), [...$payload, 'submit' => false])
            ->assertSessionHasErrors([
                'reservation' => 'Seules les réservations en brouillon peuvent être enregistrées sans être soumises.',
            ]);
    }

    /**
     * Formerly "automatic approval rejects operationally unavailable equipment": the refusal now happens when
     * the request is saved, for every member (trusted or not), with a message naming the item.
     */
    public function test_requests_with_operationally_unavailable_equipment_are_refused_at_save_time(): void
    {
        $maintenance = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'LEN-BENCH']);
        $retired = EquipmentItem::factory()->for($this->station)->retired()->create(['asset_tag' => 'CAM-OLD']);
        $missing = EquipmentItem::factory()->for($this->station)->missing()->create(['asset_tag' => 'MIC-LOST']);
        $member = $this->createStationMember($this->station);
        $startsAt = now($this->station->timezone)->addDay()->startOfHour();

        foreach ([$this->borrower, $member] as $requester) {
            $payload = [...$this->reservationPayload($maintenance, $requester, $startsAt, $startsAt->addHours(2)), 'handoff_mode' => 'manager'];

            $this->actingAs($requester)
                ->post(route('reservations.store'), $payload)
                ->assertSessionHasErrors([
                    'equipment_item_ids' => 'Le matériel LEN-BENCH ne peut pas être réservé pour cette période : en maintenance.',
                ]);

            $this->post(route('reservations.store'), [...$payload, 'equipment_item_ids' => [$retired->id, $missing->id], 'submit' => false])
                ->assertSessionHasErrors([
                    'equipment_item_ids' => 'Le matériel CAM-OLD ne peut pas être réservé pour cette période : retiré du service. '
                        .'Le matériel MIC-LOST ne peut pas être réservé pour cette période : signalé comme manquant.',
                ]);
        }

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_kit_members_and_repeated_reservations_are_checked_for_unavailable_equipment(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-KIT']);
        $lens = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LEN-KIT']);
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit ENG 1']);
        $kit->equipmentItems()->attach([$camera->id, $lens->id]);
        $source = Reservation::factory()->for($this->station)->completed()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
        ]);
        $source->items()->create(['equipment_item_id' => $camera->id, 'status' => 'returned']);
        $startsAt = now($this->station->timezone)->addDay()->startOfHour();
        $payload = $this->reservationPayload($camera, $this->borrower, $startsAt, $startsAt->addHours(2));

        $camera->update(['lifecycle_status' => 'retired', 'retired_at' => now()]);

        // "Réserver à nouveau" still opens the form, but the copied selection is refused when it is posted.
        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['copy' => $source->id]))
            ->assertOk();
        $this->post(route('reservations.store'), $payload)
            ->assertSessionHasErrors([
                'equipment_item_ids' => 'Le matériel CAM-KIT ne peut pas être réservé pour cette période : retiré du service.',
            ]);

        $this->post(route('reservations.store'), [...$payload, 'equipment_item_ids' => [], 'kit_ids' => [$kit->id]])
            ->assertSessionHasErrors([
                'equipment_item_ids' => 'Le matériel CAM-KIT (kit « Kit ENG 1 ») ne peut pas être réservé pour cette période : retiré du service.',
            ]);

        $this->assertSame(1, Reservation::query()->count());
    }

    public function test_equipment_in_maintenance_is_bookable_from_its_expected_return_date(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['asset_tag' => 'LEN-BENCH']);
        $backOn = now($this->station->timezone)->addDays(5)->startOfDay();
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            'expected_back_on' => $backOn->toDateString(),
        ]);
        $dayBefore = $backOn->subDay()->setTime(18, 0);

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $dayBefore, $dayBefore->addHours(2), 'Too early'))
            ->assertSessionHasErrors([
                'equipment_item_ids' => "Le matériel LEN-BENCH ne peut pas être réservé pour cette période : en maintenance jusqu’au {$backOn->format('d.m.Y')}.",
            ]);

        $this->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $backOn->setTime(8, 0), $backOn->setTime(12, 0), 'Back in service'))
            ->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Approved, $this->reservationTitled('Back in service')->status);
        $this->assertSame(1, Reservation::query()->count());
    }

    public function test_pending_inspection_never_blocks_the_approval_of_a_booking(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->pendingInspection()->create();
        $member = $this->createStationMember($this->station);
        $startsAt = now($this->station->timezone)->addDays(2)->startOfHour();

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, $startsAt, $startsAt->addHours(2), 'Trusted booking'))
            ->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Approved, $this->reservationTitled('Trusted booking')->status);

        $requested = $this->reservationFor($member, 'requested', $startsAt->addDay()->utc(), $startsAt->addDay()->addHours(2)->utc(), [$equipment]);

        $this->actingAs($this->manager)
            ->post(route('reservations.approve', $requested))
            ->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Approved, $requested->fresh()?->status);
    }

    public function test_approval_refuses_equipment_that_will_not_be_in_service_for_the_period(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-7']);
        $startsAt = now($this->station->timezone)->addDays(3)->setTime(10, 0);
        $requested = $this->reservationFor($this->createStationMember($this->station), 'requested', $startsAt->utc(), $startsAt->addHours(4)->utc(), [$equipment]);
        $approve = fn () => $this->actingAs($this->manager)->post(route('reservations.approve', $requested));

        $equipment->update(['lifecycle_status' => 'retired']);
        $approve()->assertSessionHasErrors(['reservation' => 'Le matériel CAM-7 n’est pas disponible pour les opérations : retiré du service.']);

        $equipment->update(['lifecycle_status' => 'missing']);
        $approve()->assertSessionHasErrors(['reservation' => 'Le matériel CAM-7 n’est pas disponible pour les opérations : signalé comme manquant.']);

        $equipment->update(['lifecycle_status' => 'maintenance']);
        $approve()->assertSessionHasErrors(['reservation' => 'Le matériel CAM-7 n’est pas disponible pour les opérations : en maintenance.']);

        $issue = EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            'expected_back_on' => $startsAt->addDay()->toDateString(),
        ]);
        $approve()->assertSessionHasErrors([
            'reservation' => "Le matériel CAM-7 n’est pas disponible pour les opérations : en maintenance jusqu’au {$startsAt->addDay()->format('d.m.Y')}.",
        ]);
        $this->assertSame(ReservationStatus::Requested, $requested->fresh()?->status);

        // Expected back on the day the reservation starts: today's maintenance no longer blocks the approval.
        $issue->update(['expected_back_on' => $startsAt->toDateString()]);
        $approve()->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Approved, $requested->fresh()?->status);
    }

    public function test_only_draft_or_requested_reservations_can_be_approved(): void
    {
        foreach (['approved', 'checked_out', 'return_pending', 'completed', 'rejected', 'cancelled'] as $status) {
            $reservation = $this->reservationFor($this->borrower, $status, now()->addDay(), now()->addDays(2));

            $this->actingAs($this->manager)
                ->post(route('reservations.approve', $reservation))
                ->assertSessionHasErrors(['reservation' => 'Seules les réservations en brouillon ou demandées peuvent être approuvées.']);

            $this->assertSame($status, $reservation->fresh()?->status->value);
        }

        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_reservation_requests_are_validated(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $foreignEquipment = EquipmentItem::factory()->create();
        $outsider = $this->createStationMember($this->createStation());
        $startsAt = now($this->station->timezone)->addDay()->startOfHour();
        $payload = $this->reservationPayload($equipment, $this->manager, $startsAt, $startsAt->addHours(2));

        $this->actingAs($this->manager)
            ->post(route('reservations.store'), [])
            ->assertSessionHasErrors(['title', 'purpose', 'destination', 'handoff_mode', 'responsible_user_id', 'starts_at', 'ends_at']);

        $this->post(route('reservations.store'), [...$payload, 'ends_at' => $startsAt->subHour()->format('Y-m-d H:i')])
            ->assertSessionHasErrors('ends_at');
        $this->post(route('reservations.store'), [...$payload, 'ends_at' => $payload['starts_at']])
            ->assertSessionHasErrors('ends_at');
        $this->post(route('reservations.store'), [...$payload, 'responsible_user_id' => $outsider->id])
            ->assertSessionHasErrors('responsible_user_id');
        $this->post(route('reservations.store'), [...$payload, 'handoff_mode' => 'teleportation'])
            ->assertSessionHasErrors('handoff_mode');
        $this->post(route('reservations.store'), [...$payload, 'equipment_item_ids' => [$foreignEquipment->id]])
            ->assertSessionHasErrors('equipment_item_ids.0');
        $this->post(route('reservations.store'), [...$payload, 'equipment_item_ids' => []])
            ->assertSessionHasErrors(['equipment_item_ids' => 'Sélectionnez au moins un matériel ou un kit.']);

        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_save_reservation_guards_closed_reservations_foreign_equipment_and_unknown_exclusions(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $other = EquipmentItem::factory()->for($this->station)->create();
        $foreignEquipment = EquipmentItem::factory()->create();
        $completed = $this->reservationFor($this->borrower, 'completed', now()->subDays(2), now()->subDay(), [$equipment]);
        $data = [
            'responsible_user_id' => $this->manager->id,
            'title' => 'Direct call',
            'purpose' => 'Guard test',
            'destination' => 'Studio',
            'handoff_mode' => 'manager',
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
            'equipment_item_ids' => [$equipment->id],
        ];
        $save = app(SaveReservation::class);

        $this->assertValidationError(
            fn () => $save->handle($this->station, $this->manager, $data, $completed),
            'reservation',
            'Cette réservation ne peut plus être modifiée.',
        );
        $this->assertValidationError(
            fn () => $save->handle($this->station, $this->manager, [...$data, 'equipment_item_ids' => [$foreignEquipment->id]]),
            'equipment_item_ids',
            'Un ou plusieurs matériels ne sont pas disponibles dans cette station.',
        );
        $this->assertValidationError(
            fn () => $save->handle($this->station, $this->manager, [...$data, 'excluded_equipment_item_ids' => [$other->id]]),
            'equipment_item_ids',
            'Un ou plusieurs éléments exclus ne font pas partie de cette réservation.',
        );

        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_editing_an_approved_reservation_keeps_unchanged_lines_and_their_packing_progress(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create();
        $lens = EquipmentItem::factory()->for($this->station)->create();
        $light = EquipmentItem::factory()->for($this->station)->create();
        $startsAt = now($this->station->timezone)->addDay()->startOfHour();
        $reservation = $this->reservationFor($this->borrower, 'approved', $startsAt->utc(), $startsAt->addHours(4)->utc(), [$camera, $lens]);
        $cameraLine = $reservation->items()->where('equipment_item_id', $camera->id)->sole();
        $lensLine = $reservation->items()->where('equipment_item_id', $lens->id)->sole();
        $preparedAt = now()->subHour()->startOfSecond();
        $cameraLine->update(['prepared_at' => $preparedAt, 'prepared_by_id' => $this->manager->id]);
        $lensLine->update(['prepared_at' => $preparedAt, 'prepared_by_id' => $this->manager->id]);

        $this->actingAs($this->manager)
            ->put(route('reservations.update', $reservation), [
                ...$this->reservationPayload($camera, $this->borrower, $startsAt, $startsAt->addHours(6), 'Longer shoot'),
                'equipment_item_ids' => [$camera->id, $light->id],
            ])
            ->assertRedirect(route('reservations.show', $reservation))
            ->assertSessionHasNoErrors();

        $lines = $reservation->items()->get()->keyBy('equipment_item_id');
        $this->assertEqualsCanonicalizing([$camera->id, $light->id], $lines->keys()->all());
        $this->assertSame($cameraLine->id, $lines[$camera->id]->id);
        $this->assertTrue($preparedAt->equalTo($lines[$camera->id]->prepared_at));
        $this->assertSame($this->manager->id, $lines[$camera->id]->prepared_by_id);
        $this->assertNull($lines[$light->id]->prepared_at);
        $this->assertNull($lensLine->fresh());

        // A manager's edit goes through a new approval; the reservation ends up approved by that manager.
        $updated = $reservation->fresh();
        $this->assertSame('Longer shoot', $updated?->title);
        $this->assertSame(ReservationStatus::Approved, $updated?->status);
        $this->assertSame($this->manager->id, $updated?->approved_by_id);
        $this->assertSame(
            [LedgerEventType::ReservationUpdated, LedgerEventType::ReservationApproved],
            LedgerEntry::query()->orderBy('sequence')->pluck('event_type')->all(),
        );
    }

    public function test_a_carried_over_override_reason_does_not_justify_new_conflicts_after_an_edit(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $startsAt = now($this->station->timezone)->addDays(2)->startOfHour();
        $first = $this->reservationFor($this->borrower, 'approved', $startsAt->utc(), $startsAt->addHours(4)->utc(), [$equipment]);
        $nextDay = $startsAt->addDay();
        $other = $this->reservationFor($this->borrower, 'approved', $nextDay->utc(), $nextDay->addHours(4)->utc(), [$equipment]);
        $reason = 'Priorité à l’actualité validée avec la rédaction.';
        $overrides = fn () => LedgerEntry::query()->where('event_type', LedgerEventType::ConflictOverridden)->orderBy('sequence')->get();

        $this->actingAs($this->manager)
            ->post(route('reservations.store'), [
                ...$this->reservationPayload($equipment, $this->manager, $startsAt->addHour(), $startsAt->addHours(5), 'Priority shoot'),
                'conflict_override_reason' => $reason,
            ])
            ->assertSessionHasNoErrors();
        $priority = $this->reservationTitled('Priority shoot');
        $this->assertSame(ReservationStatus::Approved, $priority->status);
        $this->assertSame([$first->id], $overrides()->sole()->payload['conflicting_reservation_ids']);

        // The form resubmits the stored reason: it still covers the conflict it was written for.
        $this->put(route('reservations.update', $priority), [
            ...$this->reservationPayload($equipment, $this->manager, $startsAt->addHours(2), $startsAt->addHours(5), 'Priority shoot'),
            'conflict_override_reason' => $reason,
        ])->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Approved, $priority->fresh()?->status);
        $this->assertCount(2, $overrides());

        // Moved onto another booking: the old justification must not be re-applied silently.
        $this->put(route('reservations.update', $priority), [
            ...$this->reservationPayload($equipment, $this->manager, $nextDay->addHour(), $nextDay->addHours(5), 'Priority shoot'),
            'conflict_override_reason' => $reason,
        ])->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Requested, $priority->fresh()?->status);
        $this->assertNull($priority->fresh()?->conflict_override_reason);
        $this->assertNull($priority->fresh()?->approved_by_id);
        $this->assertCount(2, $overrides());

        // A fresh reason for the new conflict is accepted and ledgered against that conflict.
        $this->put(route('reservations.update', $priority), [
            ...$this->reservationPayload($equipment, $this->manager, $nextDay->addHour(), $nextDay->addHours(5), 'Priority shoot'),
            'conflict_override_reason' => 'Nouvelle priorité confirmée par la production.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Approved, $priority->fresh()?->status);
        $this->assertSame('Nouvelle priorité confirmée par la production.', $priority->fresh()?->conflict_override_reason);
        $this->assertSame([$other->id], $overrides()->last()?->payload['conflicting_reservation_ids']);
    }

    public function test_requesters_and_responsible_users_can_cancel_their_own_bookings_until_equipment_is_issued(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $approved = $this->reservationFor($this->borrower, 'approved', now()->addDay(), now()->addDays(2), [$equipment]);
        $heldOnly = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->borrower->id,
            'status' => 'approved',
        ]);
        $requested = $this->reservationFor($this->borrower, 'requested', now()->addDays(3), now()->addDays(4), [$equipment]);
        $checkedOut = $this->reservationFor($this->borrower, 'checked_out', now()->subHour(), now()->addDay());
        $checkedOut->items()->create(['equipment_item_id' => EquipmentItem::factory()->for($this->station)->checkedOut()->create()->id, 'status' => 'issued']);
        $unrelated = $this->createStationMember($this->station);

        // An approved booking cannot be edited by its requester, but it can be released.
        $this->actingAs($this->borrower)
            ->get(route('reservations.show', $approved))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.update', false)
                ->where('permissions.cancel', true)
                ->etc());
        $this->get(route('reservations.show', $checkedOut))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.cancel', false)->etc());

        $this->actingAs($unrelated)
            ->delete(route('reservations.destroy', $approved), ['reason' => 'Pas ma réservation.'])
            ->assertForbidden();
        $this->actingAs($this->borrower)
            ->delete(route('reservations.destroy', $checkedOut), ['reason' => 'Déjà sorti.'])
            ->assertForbidden();

        foreach ([$approved, $heldOnly, $requested] as $reservation) {
            $this->actingAs($this->borrower)
                ->delete(route('reservations.destroy', $reservation), ['reason' => 'Tournage reporté.'])
                ->assertRedirect(route('reservations.index'))
                ->assertSessionHasNoErrors();

            $this->assertSame(ReservationStatus::Cancelled, $reservation->fresh()?->status);
            $this->assertSame('Tournage reporté.', $reservation->fresh()?->cancellation_reason);
        }

        $this->assertSame(ReservationStatus::CheckedOut, $checkedOut->fresh()?->status);
        $this->assertSame(3, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCancelled)->count());
        $this->assertSame($this->borrower->id, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCancelled)->firstOrFail()->actor_user_id);
    }

    public function test_cancelling_a_booking_needs_the_reservation_create_permission(): void
    {
        $approved = $this->reservationFor($this->borrower, 'approved', now()->addDay(), now()->addDays(2));
        $this->revokeMaterialPermission($this->borrower, ReservationPolicy::CREATE);

        $this->actingAs($this->borrower)
            ->delete(route('reservations.destroy', $approved), ['reason' => 'Tournage reporté.'])
            ->assertForbidden();

        $this->assertSame(ReservationStatus::Approved, $approved->fresh()?->status);
    }

    public function test_manager_conflict_approval_requires_and_ledgers_an_override_reason(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $startsAt = now()->addDay();
        $existing = $this->reservationFor($this->manager, 'approved', $startsAt, $startsAt->addHours(4), [$equipment]);
        $requested = $this->reservationFor($this->borrower, 'requested', $startsAt->addHour(), $startsAt->addHours(5), [$equipment]);

        $this->actingAs($this->manager)->post(route('reservations.approve', $requested), [])
            ->assertSessionHasErrors([
                'conflict_override_reason' => 'Un motif du responsable est obligatoire pour approuver cette réservation en conflit.',
            ]);
        $this->assertSame(ReservationStatus::Requested, $requested->fresh()?->status);

        $this->actingAs($this->manager)->post(route('reservations.approve', $requested), [
            'conflict_override_reason' => 'Breaking news priority; separate operator has accepted custody risk.',
        ])->assertSessionHasNoErrors();

        $approved = $requested->fresh();
        $this->assertSame('approved', $approved?->status->value);
        $this->assertSame($this->manager->id, $approved?->approved_by_id);
        $this->assertSame('Breaking news priority; separate operator has accepted custody risk.', $approved?->conflict_override_reason);

        $override = LedgerEntry::query()->where('event_type', LedgerEventType::ConflictOverridden)->sole();
        $approval = LedgerEntry::query()->where('event_type', LedgerEventType::ReservationApproved)->sole();
        $this->assertSame($override->sequence + 1, $approval->sequence);
        $this->assertSame([
            'reason' => 'Breaking news priority; separate operator has accepted custody risk.',
            'conflicting_reservation_ids' => [$existing->id],
        ], $override->payload);
        $this->assertSame($requested->id, $approval->reservation_id);
    }

    public function test_members_cannot_approve_or_reject_and_foreign_reservations_are_not_found(): void
    {
        $requested = $this->reservationFor($this->borrower, 'requested', now()->addDay(), now()->addDays(2));
        $foreign = Reservation::factory()->create(['status' => 'requested']);

        $this->actingAs($this->borrower)->post(route('reservations.approve', $requested))->assertForbidden();
        $this->actingAs($this->borrower)->post(route('reservations.reject', $requested), ['reason' => 'Non.'])->assertForbidden();
        $this->actingAs($this->manager)->post(route('reservations.approve', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->get(route('reservations.show', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->delete(route('reservations.destroy', $foreign), ['reason' => 'Non.'])->assertNotFound();

        $this->assertSame(ReservationStatus::Requested, $requested->fresh()?->status);
    }

    public function test_stale_cancellation_and_rejection_transitions_cannot_overwrite_newer_states(): void
    {
        $approved = $this->reservationFor($this->manager, 'approved', now()->addDay(), now()->addDays(2));
        $staleApproved = $approved->fresh();
        $approved->update(['status' => ReservationStatus::CheckedOut]);

        try {
            app(CancelReservation::class)->handle($staleApproved, $this->manager, 'This stale cancellation must not win.');
            $this->fail('The stale cancellation was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Seules les réservations en brouillon, demandées ou approuvées peuvent être annulées.',
                $exception->errors()['reservation'][0],
            );
        }

        $this->assertSame(ReservationStatus::CheckedOut, $approved->fresh()?->status);

        $requested = $this->reservationFor($this->borrower, 'requested', now()->addDay(), now()->addDays(2));
        $staleRequested = $requested->fresh();
        $requested->update(['status' => ReservationStatus::Approved]);

        try {
            app(RejectReservation::class)->handle($staleRequested, $this->manager, 'This stale rejection must not win.');
            $this->fail('The stale rejection was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame('Seules les réservations demandées peuvent être refusées.', $exception->errors()['reservation'][0]);
        }

        $this->assertSame(ReservationStatus::Approved, $requested->fresh()?->status);
        $this->assertTrue(LedgerEntry::query()->whereIn('event_type', [
            LedgerEventType::ReservationCancelled,
            LedgerEventType::ReservationRejected,
        ])->doesntExist());
    }

    public function test_cancellation_and_rejection_append_their_terminal_ledger_events(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $approved = $this->reservationFor($this->borrower, 'approved', now()->addDay(), now()->addDays(2), [$equipment]);

        $this->actingAs($this->manager)->delete(route('reservations.destroy', $approved), [
            'reason' => 'Production was cancelled before equipment handoff.',
        ])->assertRedirect(route('reservations.index'))->assertSessionHasNoErrors();

        $requested = $this->reservationFor($this->borrower, 'requested', now()->addDay(), now()->addDays(2), [$equipment]);

        $this->actingAs($this->manager)->post(route('reservations.reject', $requested), [
            'reason' => 'The requested equipment is reserved for maintenance.',
        ])->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Cancelled, $approved->fresh()?->status);
        $this->assertSame('Production was cancelled before equipment handoff.', $approved->fresh()?->cancellation_reason);
        $this->assertSame(ReservationStatus::Rejected, $requested->fresh()?->status);
        $this->assertSame('The requested equipment is reserved for maintenance.', $requested->fresh()?->rejection_reason);
        $this->assertSame(1, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCancelled)->count());
        $this->assertSame(1, LedgerEntry::query()->where('event_type', LedgerEventType::ReservationRejected)->count());
        $this->assertSame(
            ['reason' => 'Production was cancelled before equipment handoff.'],
            LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCancelled)->sole()->payload,
        );
    }

    public function test_cancellation_and_rejection_require_a_reason(): void
    {
        $requested = $this->reservationFor($this->borrower, 'requested', now()->addDay(), now()->addDays(2));

        $this->actingAs($this->manager)->delete(route('reservations.destroy', $requested), [])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->manager)->post(route('reservations.reject', $requested), [])
            ->assertSessionHasErrors('reason');

        $this->assertSame(ReservationStatus::Requested, $requested->fresh()?->status);
    }

    public function test_members_cannot_edit_approved_reservations_or_reservations_they_only_hold(): void
    {
        $approved = $this->reservationFor($this->borrower, 'approved', now()->addDay(), now()->addDays(2));
        $heldOnly = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->borrower->id,
            'status' => 'requested',
        ]);
        $requested = $this->reservationFor($this->borrower, 'requested', now()->addDay(), now()->addDays(2));

        $this->actingAs($this->borrower)->get(route('reservations.edit', $approved))->assertForbidden();
        $this->actingAs($this->borrower)->get(route('reservations.edit', $heldOnly))->assertForbidden();
        $this->actingAs($this->borrower)
            ->get(route('reservations.edit', $requested))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->where('reservation.id', $requested->id)
                ->etc());
        $this->actingAs($this->manager)->get(route('reservations.edit', $approved))->assertOk();
    }

    public function test_users_without_the_reservation_view_permission_cannot_open_the_planning(): void
    {
        $this->actingAs($this->manager)->get(route('reservations.index'))->assertOk();

        $this->revokeMaterialPermission($this->borrower, ReservationPolicy::VIEW);

        $this->assertTrue($this->borrower->fresh()?->belongsToStation($this->station));
        $this->actingAs($this->borrower)->get(route('reservations.index'))->assertForbidden();
    }

    public function test_users_without_the_reservation_create_permission_see_the_planning_without_booking_entry_points(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($this->borrower, ReservationPolicy::CREATE);

        $this->actingAs($this->borrower)
            ->get(route('reservations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Index')
                ->where('auth.can.viewReservations', true)
                ->where('auth.can.createReservations', false)
                ->etc());

        $this->get(route('reservations.create'))->assertForbidden();
        $this->post(route('reservations.store'), $this->reservationPayload($equipment, $this->borrower, now()->addDay(), now()->addDays(2)))
            ->assertForbidden();
        $this->getJson(route('reservations.availability', [
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
        ]))->assertForbidden();
        $this->assertTrue(Reservation::query()->doesntExist());

        $planningPage = (string) file_get_contents(resource_path('js/pages/reservations/Index.vue'));

        $this->assertStringContainsString('page.props.auth.can.createReservations', $planningPage);
        $this->assertStringContainsString('<Button v-if="canCreateReservations" as-child>', $planningPage);
        $this->assertStringContainsString('if (!canCreateReservations.value)', $planningPage);
    }

    private function assertValidationError(callable $callback, string $key, string $message): void
    {
        try {
            $callback();
            $this->fail("The expected validation error [{$key}] was not raised.");
        } catch (ValidationException $exception) {
            $this->assertSame($message, $exception->errors()[$key][0] ?? null);
        }
    }

    private function reservationTitled(string $title): Reservation
    {
        return Reservation::query()->where('title', $title)->sole();
    }

    /**
     * @param  list<EquipmentItem>  $equipment
     */
    private function reservationFor(User $user, string $status, CarbonInterface $startsAt, CarbonInterface $endsAt, array $equipment = []): Reservation
    {
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $user->id,
            'responsible_user_id' => $user->id,
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);

        foreach ($equipment as $item) {
            $reservation->items()->create(['equipment_item_id' => $item->id]);
        }

        return $reservation;
    }

    /**
     * @return array<string, mixed>
     */
    private function reservationPayload(EquipmentItem $equipment, User $borrower, CarbonInterface $startsAt, CarbonInterface $endsAt, string $title = 'Morning production'): array
    {
        return [
            'title' => $title,
            'purpose' => 'Field production',
            'destination' => 'Studio B',
            'handoff_mode' => 'self_service',
            'responsible_user_id' => $borrower->id,
            'starts_at' => $startsAt->format('Y-m-d H:i'),
            'ends_at' => $endsAt->format('Y-m-d H:i'),
            'equipment_item_ids' => [$equipment->id],
            'submit' => true,
        ];
    }
}
