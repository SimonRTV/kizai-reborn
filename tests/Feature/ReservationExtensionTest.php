<?php

namespace Tests\Feature;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Reservations\ExtendReservation;
use App\Actions\Reservations\ReservationConflictService;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationExtensionTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $borrower;

    private User $colleague;

    private EquipmentItem $equipment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Notification::fake();
        $this->setUpStationPermissions();
        // Wednesday 21 October 2026, 10:00 in Zurich.
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', 'UTC'));

        $this->station = $this->createStation(['name' => 'Studio Nord']);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->borrower = $this->createStationMember($this->station);
        $this->colleague = $this->createStationMember($this->station);
        $this->equipment = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'CAM-001']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_responsible_person_extends_a_checked_out_reservation(): void
    {
        $reservation = $this->checkedOut($this->borrower, '2026-10-20 09:00', '2026-10-22 18:00');

        $this->actingAs($this->borrower)
            ->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.extend', true)
                ->where('permissions.overrideConflicts', false));

        $this->actingAs($this->borrower)
            ->from(route('reservations.show', $reservation))
            ->patch(route('reservations.extend', $reservation), [
                'ends_at' => '2026-10-24T18:00',
                'reason' => 'Tournage prolongé de deux jours.',
            ])
            ->assertRedirect(route('reservations.show', $reservation))
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-24T16:00:00Z', $reservation->fresh()?->ends_at->toIso8601ZuluString());
        $entry = LedgerEntry::query()->where('reservation_id', $reservation->id)->sole();
        $this->assertSame(LedgerEventType::ReservationExtended, $entry->event_type);
        $this->assertSame($this->borrower->id, $entry->actor_user_id);
        $this->assertSame('Réservation prolongée : Tournage', $entry->summary);
        $this->assertSame('Tournage prolongé de deux jours.', $entry->payload['reason']);
        $this->assertStringStartsWith('2026-10-22T16:00:00', $entry->payload['before']['ends_at']);
        $this->assertStringStartsWith('2026-10-24T16:00:00', $entry->payload['after']['ends_at']);
        $this->assertArrayNotHasKey('conflicting_reservation_ids', $entry->payload);
        $this->assertSame([$this->equipment->id], $entry->items()->pluck('equipment_item_id')->all());

        $notification = $this->notificationsFor($this->manager)->sole();
        $this->assertSame('Réservation prolongée', $notification->data['title']);
        $this->assertSame("[Studio Nord] {$this->borrower->name} a prolongé « Tournage » jusqu’au 24.10.2026 18:00 (fin prévue le 22.10.2026 18:00).", $notification->data['body']);
        $this->assertSame(route('reservations.show', $reservation, absolute: false), $notification->data['action_path']);
        $this->assertSame(0, $this->notificationsFor($this->borrower)->count());
    }

    public function test_an_overdue_approved_or_partially_returned_booking_can_be_extended(): void
    {
        $overdue = $this->checkedOut($this->borrower, '2026-10-12 09:00', '2026-10-15 18:00');
        $approved = $this->booking($this->borrower, 'approved', '2026-10-26 09:00', '2026-10-27 18:00', EquipmentItem::factory()->for($this->station)->create());

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $overdue), ['ends_at' => '2026-10-21T09:00', 'reason' => 'Retard.'])
            ->assertSessionHasErrors(['ends_at' => 'La nouvelle fin doit être dans le futur.']);

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $overdue), ['ends_at' => '2026-10-23T18:00', 'reason' => 'Le tournage continue.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $approved), ['ends_at' => '2026-10-28T18:00', 'reason' => 'Une journée de plus.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-23T16:00:00Z', $overdue->fresh()?->ends_at->toIso8601ZuluString());
        $this->assertSame('2026-10-28T17:00:00Z', $approved->fresh()?->ends_at->toIso8601ZuluString());
    }

    public function test_a_member_cannot_extend_over_another_booking_of_the_same_equipment(): void
    {
        $reservation = $this->checkedOut($this->borrower, '2026-10-20 09:00', '2026-10-22 18:00');
        $next = $this->booking($this->colleague, 'approved', '2026-10-23 09:00', '2026-10-23 18:00', $this->equipment, ['title' => 'Tournage confidentiel']);
        $this->booking($this->colleague, 'requested', '2026-10-24 09:00', '2026-10-24 18:00', $this->equipment);

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $reservation), [
                'ends_at' => '2026-10-24T18:00',
                'reason' => 'Tournage prolongé.',
                'conflict_override_reason' => 'Je décide moi-même.',
            ])
            ->assertSessionHasErrors(['ends_at' => 'Ce matériel est déjà réservé du 23.10.2026 09:00 au 23.10.2026 18:00 : choisissez une fin plus proche ou demandez à un responsable de prolonger la réservation.']);

        $this->assertSame('2026-10-22T16:00:00Z', $reservation->fresh()?->ends_at->toIso8601ZuluString());
        $this->assertSame(0, LedgerEntry::query()->count());

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $reservation), ['ends_at' => '2026-10-23T09:00', 'reason' => 'Jusqu’à la prochaine remise.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $this->notificationsFor($this->colleague)->count());
        $this->assertSame('approved', $next->fresh()?->status->value);
    }

    public function test_an_overdue_extension_ignores_bookings_that_lay_entirely_in_the_past(): void
    {
        $overdue = $this->checkedOut($this->borrower, '2026-10-12 09:00', '2026-10-15 18:00');
        $stale = $this->booking($this->colleague, 'approved', '2026-10-17 09:00', '2026-10-18 18:00', $this->equipment);
        $current = $this->booking($this->colleague, 'approved', '2026-10-20 09:00', '2026-10-22 18:00', $this->equipment);

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $overdue), ['ends_at' => '2026-10-23T18:00', 'reason' => 'Le tournage continue.'])
            ->assertSessionHasErrors(['ends_at' => 'Ce matériel est déjà réservé du 20.10.2026 09:00 au 22.10.2026 18:00 : choisissez une fin plus proche ou demandez à un responsable de prolonger la réservation.']);

        $current->update(['status' => 'cancelled']);

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $overdue), ['ends_at' => '2026-10-23T18:00', 'reason' => 'Le tournage continue.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-23T16:00:00Z', $overdue->fresh()?->ends_at->toIso8601ZuluString());
        $this->assertArrayNotHasKey('conflicting_reservation_ids', LedgerEntry::query()->where('reservation_id', $overdue->id)->sole()->payload);
        $this->assertSame('approved', $stale->fresh()?->status->value);
    }

    public function test_a_manager_overrides_a_conflict_with_a_reason_and_the_other_crew_is_told(): void
    {
        $reservation = $this->checkedOut($this->borrower, '2026-10-20 09:00', '2026-10-22 18:00');
        $next = $this->booking($this->colleague, 'approved', '2026-10-23 09:00', '2026-10-23 18:00', $this->equipment, ['title' => 'Tournage suivant']);

        $this->actingAs($this->manager)
            ->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.extend', true)
                ->where('permissions.overrideConflicts', true));

        $this->actingAs($this->manager)
            ->patch(route('reservations.extend', $reservation), ['ends_at' => '2026-10-24T18:00', 'reason' => 'Tournage prolongé.'])
            ->assertSessionHasErrors(['conflict_override_reason' => 'Un motif du responsable est obligatoire pour prolonger cette réservation en conflit.']);

        $this->actingAs($this->manager)
            ->patch(route('reservations.extend', $reservation), [
                'ends_at' => '2026-10-24T18:00',
                'reason' => 'Tournage prolongé.',
                'conflict_override_reason' => 'Le tournage suivant prendra la caméra de secours.',
            ])
            ->assertSessionHasNoErrors();

        $entries = LedgerEntry::query()->where('reservation_id', $reservation->id)->orderBy('sequence')->get();
        $this->assertSame([LedgerEventType::ConflictOverridden, LedgerEventType::ReservationExtended], $entries->pluck('event_type')->all());
        $this->assertSame($entries[0]->sequence + 1, $entries[1]->sequence);
        $this->assertSame('Le tournage suivant prendra la caméra de secours.', $entries[0]->payload['reason']);
        $this->assertSame([$next->id], $entries[0]->payload['conflicting_reservation_ids']);
        $this->assertSame([$next->id], $entries[1]->payload['conflicting_reservation_ids']);

        $conflicts = app(ReservationConflictService::class);
        $this->assertSame([$next->id], $conflicts->overriddenReservationIds($reservation)->all());
        $this->assertTrue($conflicts->overrideCoversPair($next, $reservation));

        $impacted = $this->notificationsFor($this->colleague)->sole();
        $this->assertSame('Conflit de réservation accepté', $impacted->data['title']);
        $this->assertStringContainsString('« Tournage suivant »', $impacted->data['body']);
        $this->assertSame(route('reservations.show', $next, absolute: false), $impacted->data['action_path']);
        $this->assertSame('Réservation prolongée', $this->notificationsFor($this->borrower)->sole()->data['title']);
        $this->assertSame(0, $this->notificationsFor($this->manager)->count());
    }

    public function test_an_extension_override_stops_counting_once_the_reservation_is_approved_again(): void
    {
        $reservation = $this->booking($this->borrower, 'approved', '2026-10-22 09:00', '2026-10-22 18:00', $this->equipment);
        $next = $this->booking($this->colleague, 'approved', '2026-10-23 09:00', '2026-10-23 18:00', $this->equipment);
        $extend = app(ExtendReservation::class);
        $conflicts = app(ReservationConflictService::class);

        $extend->handle($reservation, $this->manager, Carbon::parse('2026-10-23 12:00', 'Europe/Zurich'), 'Prolongation.', 'Accord de la production.');
        $this->assertSame([$next->id], $conflicts->overriddenReservationIds($reservation)->all());

        app(RecordLedgerEntry::class)->handle($this->station, $this->manager, LedgerEventType::ReservationApproved, 'Réservation approuvée : Tournage', [], ['reservation_id' => $reservation->id]);

        $this->assertSame([], $conflicts->overriddenReservationIds($reservation)->all());
    }

    public function test_the_new_end_must_be_later_and_a_reason_is_required(): void
    {
        $reservation = $this->checkedOut($this->borrower, '2026-10-20 09:00', '2026-10-22 18:00');

        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $reservation), ['ends_at' => '2026-10-22T18:00', 'reason' => 'Rien.'])
            ->assertSessionHasErrors(['ends_at' => 'La nouvelle fin doit être postérieure à la fin actuelle (22.10.2026 18:00).']);
        $this->actingAs($this->borrower)
            ->patch(route('reservations.extend', $reservation), ['ends_at' => 'demain'])
            ->assertSessionHasErrors(['ends_at', 'reason']);

        $this->assertSame('2026-10-22T16:00:00Z', $reservation->fresh()?->ends_at->toIso8601ZuluString());
    }

    public function test_only_the_people_of_the_reservation_and_managers_may_extend_open_bookings(): void
    {
        $reservation = $this->checkedOut($this->borrower, '2026-10-20 09:00', '2026-10-22 18:00');
        $payload = ['ends_at' => '2026-10-23T18:00', 'reason' => 'Prolongation.'];

        $this->patch(route('reservations.extend', $reservation), $payload)->assertRedirect(route('login'));
        $this->actingAs($this->colleague)->patch(route('reservations.extend', $reservation), $payload)->assertForbidden();

        $otherManager = $this->createStationMember($this->createStation(), 'manager');
        $this->actingAs($otherManager)->patch(route('reservations.extend', $reservation), $payload)->assertNotFound();

        $this->revokeMaterialPermission($this->borrower, 'reservations.create');
        $this->actingAs($this->borrower)->patch(route('reservations.extend', $reservation), $payload)->assertForbidden();

        foreach (['requested', 'return_pending', 'completed', 'cancelled'] as $status) {
            $closed = $this->booking($this->manager, $status, '2026-10-20 09:00', '2026-10-22 18:00', EquipmentItem::factory()->for($this->station)->create());
            $this->actingAs($this->manager)->patch(route('reservations.extend', $closed), $payload)->assertForbidden();
        }

        $this->assertSame('2026-10-22T16:00:00Z', $reservation->fresh()?->ends_at->toIso8601ZuluString());
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->actingAs($this->manager)->patch(route('reservations.extend', $reservation), $payload)->assertSessionHasNoErrors();
    }

    public function test_the_action_refuses_closed_reservations_and_reservations_with_nothing_left(): void
    {
        $completed = $this->booking($this->borrower, 'completed', '2026-10-20 09:00', '2026-10-22 18:00', $this->equipment);
        $returned = $this->checkedOut($this->borrower, '2026-10-20 09:00', '2026-10-22 18:00');
        $returned->items()->update(['status' => 'returned']);

        try {
            app(ExtendReservation::class)->handle($completed, $this->manager, Carbon::parse('2026-10-25 12:00'), 'Prolongation.');
            $this->fail('A completed reservation must not be extended.');
        } catch (ValidationException $exception) {
            $this->assertSame('Seules les réservations approuvées ou sorties peuvent être prolongées.', $exception->errors()['reservation'][0]);
        }

        try {
            app(ExtendReservation::class)->handle($returned, $this->manager, Carbon::parse('2026-10-25 12:00'), 'Prolongation.');
            $this->fail('A reservation without blocking lines must not be extended.');
        } catch (ValidationException $exception) {
            $this->assertSame('Aucun matériel de cette réservation n’est encore réservé ou sorti : il n’y a rien à prolonger.', $exception->errors()['reservation'][0]);
        }
    }

    private function checkedOut(User $user, string $startsAt, string $endsAt): Reservation
    {
        $reservation = $this->booking($user, 'checked_out', $startsAt, $endsAt, $this->equipment, ['title' => 'Tournage']);
        $reservation->items()->update(['status' => 'issued', 'issued_at' => Carbon::parse($startsAt, 'Europe/Zurich')->utc()]);

        return $reservation;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function booking(User $user, string $status, string $startsAt, string $endsAt, EquipmentItem $equipment, array $attributes = []): Reservation
    {
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $user->id,
            'responsible_user_id' => $user->id,
            'title' => 'Tournage',
            'status' => $status,
            'starts_at' => Carbon::parse($startsAt, 'Europe/Zurich')->utc(),
            'ends_at' => Carbon::parse($endsAt, 'Europe/Zurich')->utc(),
            ...$attributes,
        ]);
        $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        return $reservation;
    }

    /**
     * @return Builder<DatabaseNotification>
     */
    private function notificationsFor(User $user): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->where('type', 'workspace');
    }
}
