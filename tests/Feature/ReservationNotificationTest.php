<?php

namespace Tests\Feature;

use App\Actions\Reservations\ApproveReservation;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Notifications\InboxEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationNotificationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $owner;

    private User $borrower;

    private User $member;

    private EquipmentItem $equipment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Notification::fake();
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['name' => 'Studio Nord']);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->owner = $this->createStationMember($this->station, 'manager');
        $this->borrower = $this->createStationMember($this->station, canSelfService: true);
        $this->member = $this->createStationMember($this->station);
        $location = Location::factory()->for($this->station)->create();
        $this->equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $location->id]);
    }

    public function test_a_submitted_reservation_notifies_station_managers_internally_and_by_opt_in_email(): void
    {
        $this->owner->forceFill(['notification_preferences' => ['reservations' => true]])->save();

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), [
                'title' => 'Interview extérieur',
                'purpose' => 'Tournage éditorial',
                'destination' => 'Lausanne',
                'handoff_mode' => 'manager',
                'responsible_user_id' => $this->borrower->id,
                'starts_at' => now()->addDay()->format('Y-m-d H:i'),
                'ends_at' => now()->addDay()->addHours(3)->format('Y-m-d H:i'),
                'equipment_item_ids' => [$this->equipment->id],
                'submit' => true,
            ])
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame('requested', $reservation->status->value);

        foreach ([$this->manager, $this->owner] as $recipient) {
            $notification = $this->notificationsFor($recipient)->sole();
            $this->assertSame('workspace', $notification->type);
            $this->assertSame('reservations', $notification->data['category']);
            $this->assertSame('Réservation à approuver', $notification->data['title']);
            $this->assertSame("[Studio Nord] {$this->borrower->name} demande « Interview extérieur ».", $notification->data['body']);
            $this->assertSame(route('reservations.show', $reservation, absolute: false), $notification->data['action_path']);
            $this->assertSame('reservation_approval_requested', $notification->data['kind']);
            $this->assertSame($reservation->id, $notification->data['reservation_id']);
            $this->assertSame($this->station->id, $notification->data['station_id']);
        }

        $this->assertSame(0, $this->notificationsFor($this->borrower)->count());
        $this->assertSame(0, $this->notificationsFor($this->member)->count());
        Notification::assertSentTo($this->owner, InboxEmail::class);
        Notification::assertNotSentTo($this->manager, InboxEmail::class);
        Notification::assertNotSentTo($this->borrower, InboxEmail::class);
    }

    public function test_editing_an_already_requested_reservation_does_not_notify_managers_again(): void
    {
        $payload = [
            'title' => 'Interview extérieur',
            'purpose' => 'Tournage éditorial',
            'destination' => 'Lausanne',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $this->borrower->id,
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDay()->addHours(3)->format('Y-m-d H:i'),
            'equipment_item_ids' => [$this->equipment->id],
        ];

        $this->actingAs($this->borrower)->post(route('reservations.store'), $payload)->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();
        $this->put(route('reservations.update', $reservation), [...$payload, 'title' => 'Interview modifiée'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->notificationsFor($this->manager)->count());
    }

    public function test_approval_and_rejection_outcomes_notify_affected_users_internally(): void
    {
        $this->member->forceFill(['notification_preferences' => ['reservations' => true]])->save();
        $approved = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->member->id,
            'status' => 'requested',
            'title' => 'Plateau du matin',
        ]);
        $approved->items()->create(['equipment_item_id' => $this->equipment->id]);

        $this->actingAs($this->manager)
            ->post(route('reservations.approve', $approved))
            ->assertSessionHasNoErrors();

        foreach ([$this->borrower, $this->member] as $recipient) {
            $notification = $this->notificationsFor($recipient)->sole();
            $this->assertSame('reservations', $notification->data['category']);
            $this->assertSame('Réservation approuvée', $notification->data['title']);
            $this->assertSame("[Studio Nord] {$this->manager->name} a approuvé « Plateau du matin ».", $notification->data['body']);
            $this->assertSame('reservation_status_changed', $notification->data['kind']);
            $this->assertSame('approved', $notification->data['status']);
            $this->assertSame($approved->id, $notification->data['reservation_id']);
        }

        Notification::assertSentTo($this->member, InboxEmail::class);
        Notification::assertNotSentTo($this->borrower, InboxEmail::class);

        $rejected = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'status' => 'requested',
        ]);
        $rejected->items()->create(['equipment_item_id' => $this->equipment->id]);

        $this->actingAs($this->manager)
            ->post(route('reservations.reject', $rejected), ['reason' => 'Matériel indisponible.'])
            ->assertSessionHasNoErrors();

        $rejection = $this->notificationsFor($this->borrower)->where('data->reservation_id', $rejected->id)->sole();
        $this->assertSame('Réservation refusée', $rejection->data['title']);
        $this->assertSame('rejected', $rejection->data['status']);
        $this->assertSame(0, $this->notificationsFor($this->manager)->count());
        $this->assertSame(0, $this->notificationsFor($this->owner)->count());
    }

    public function test_an_approval_overriding_a_conflict_tells_the_responsible_person_of_the_other_booking(): void
    {
        $other = Reservation::factory()->for($this->station)->approved()->create([
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->borrower->id,
            'title' => 'Magazine du soir',
        ]);
        $other->items()->create(['equipment_item_id' => $this->equipment->id]);
        $priority = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->owner->id,
            'responsible_user_id' => $this->owner->id,
            'status' => 'requested',
            'title' => 'Édition spéciale',
            'starts_at' => $other->starts_at,
            'ends_at' => $other->ends_at,
        ]);
        $priority->items()->create(['equipment_item_id' => $this->equipment->id]);

        $this->actingAs($this->manager)
            ->post(route('reservations.approve', $priority), ['conflict_override_reason' => 'Priorité éditoriale.'])
            ->assertSessionHasNoErrors();

        $notification = $this->notificationsFor($this->borrower)->sole();
        $this->assertSame('Conflit de réservation accepté', $notification->data['title']);
        $this->assertSame('reservation_conflict_overridden', $notification->data['kind']);
        $this->assertSame($other->id, $notification->data['reservation_id']);
        $this->assertSame(route('reservations.show', $other, absolute: false), $notification->data['action_path']);
        $this->assertStringContainsString('« Magazine du soir »', $notification->data['body']);
        $this->assertStringNotContainsString('Édition spéciale', $notification->data['body']);
        $this->assertSame(0, $this->notificationsFor($this->member)->count());
        $this->assertSame('Réservation approuvée', $this->notificationsFor($this->owner)->sole()->data['title']);

        // Approving it again with the reason carried over (SaveReservation) does not tell the other crew twice.
        $priority->refresh()->update(['status' => 'requested']);
        app(ApproveReservation::class)->handle($priority, $this->manager, 'Priorité éditoriale.', overrideCoversOnly: [$other->id]);

        $this->assertSame('approved', $priority->fresh()?->status->value);
        $this->assertSame(1, $this->notificationsFor($this->borrower)->count());
    }

    public function test_cancellation_notifies_participants_except_the_actor(): void
    {
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->member->id,
            'status' => 'approved',
        ]);
        $reservation->items()->create(['equipment_item_id' => $this->equipment->id]);

        // The requester may now cancel an approved booking themselves; only uninvolved members are refused.
        $this->actingAs($this->createStationMember($this->station))
            ->delete(route('reservations.destroy', $reservation), ['reason' => 'Tournage annulé.'])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->delete(route('reservations.destroy', $reservation), ['reason' => 'Tournage annulé.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $this->notificationsFor($this->member)->sole()->data['status']);
        $this->assertSame('Réservation annulée', $this->notificationsFor($this->borrower)->sole()->data['title']);
        $this->assertSame(0, $this->notificationsFor($this->manager)->count());
    }

    public function test_a_self_reported_return_tells_the_managers_that_an_inspection_is_waiting(): void
    {
        $this->owner->forceFill(['notification_preferences' => ['operations' => true]])->save();
        $this->equipment->update(['custody_status' => 'checked_out']);
        $reservation = Reservation::factory()->for($this->station)->checkedOut()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'handoff_mode' => 'self_service',
            'title' => 'Reportage lac',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $this->equipment->id, 'status' => 'issued']);

        $this->actingAs($this->borrower)
            ->post(route('reservations.returns.store', $reservation), [
                'items' => [[
                    'reservation_item_id' => $line->id,
                    'condition' => 'good',
                    'notes' => 'Rendu au dépôt.',
                    'location_id' => $this->equipment->current_location_id,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('return_pending', $reservation->fresh()?->status->value);

        foreach ([$this->manager, $this->owner] as $recipient) {
            $notification = $this->notificationsFor($recipient)->sole();
            $this->assertSame('operations', $notification->data['category']);
            $this->assertSame('Retour à inspecter', $notification->data['title']);
            $this->assertSame("[Studio Nord] {$this->borrower->name} a signalé le retour du matériel de « Reportage lac ».", $notification->data['body']);
            $this->assertSame(route('reservations.show', $reservation, absolute: false), $notification->data['action_path']);
            $this->assertSame('return_awaiting_inspection', $notification->data['kind']);
            $this->assertSame($reservation->id, $notification->data['reservation_id']);
            $this->assertSame($this->station->id, $notification->data['station_id']);
        }

        // Email stays opt-in per category.
        Notification::assertSentTo($this->owner, InboxEmail::class);
        Notification::assertNotSentTo($this->manager, InboxEmail::class);
        $this->assertSame(0, $this->notificationsFor($this->borrower)->count());
        $this->assertSame(0, $this->notificationsFor($this->member)->count());

        // The inspection itself asks nothing more of the managers.
        $this->actingAs($this->manager)
            ->patch(route('reservations.returns.update', $reservation), [
                'items' => [[
                    'reservation_item_id' => $line->id,
                    'condition' => 'good',
                    'notes' => 'Inspecté.',
                    'location_id' => $this->equipment->current_location_id,
                ]],
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->notificationsFor($this->owner)->count());
        $this->assertSame(1, $this->notificationsFor($this->manager)->count());
    }

    public function test_a_return_accepted_at_once_does_not_ask_for_an_inspection(): void
    {
        $this->equipment->update(['custody_status' => 'checked_out']);
        $reservation = Reservation::factory()->for($this->station)->checkedOut()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'handoff_mode' => 'self_service',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $this->equipment->id, 'status' => 'issued']);

        // A manager takes the equipment back: the return is accepted immediately.
        $this->actingAs($this->manager)
            ->post(route('reservations.returns.store', $reservation), [
                'items' => [[
                    'reservation_item_id' => $line->id,
                    'condition' => 'good',
                    'notes' => 'Rendu au dépôt.',
                    'location_id' => $this->equipment->current_location_id,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('completed', $reservation->fresh()?->status->value);
        $this->assertSame(0, DatabaseNotification::query()->where('data->kind', 'return_awaiting_inspection')->count());

        // Same for a borrower of a station that trusts self-returns.
        $this->station->update(['self_return_requires_inspection' => false]);
        $this->equipment->update(['custody_status' => 'checked_out']);
        $next = Reservation::factory()->for($this->station)->checkedOut()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'handoff_mode' => 'self_service',
        ]);
        $nextLine = $next->items()->create(['equipment_item_id' => $this->equipment->id, 'status' => 'issued']);

        $this->actingAs($this->borrower)
            ->post(route('reservations.returns.store', $next), [
                'items' => [[
                    'reservation_item_id' => $nextLine->id,
                    'condition' => 'good',
                    'notes' => 'Rendu au dépôt.',
                    'location_id' => $this->equipment->current_location_id,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('completed', $next->fresh()?->status->value);
        $this->assertSame(0, DatabaseNotification::query()->where('data->kind', 'return_awaiting_inspection')->count());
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
