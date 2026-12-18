<?php

namespace Tests\Feature\Material;

use App\Actions\Notifications\ImportantEventNotifier;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Notifications\InboxEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ImportantEventNotifierTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $owner;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->registerMaterialRoutes();
        $this->station = $this->createStation(['name' => 'Studio Nord']);
        $this->owner = $this->createStationMember($this->station, 'manager', withTeamRole: false);
        $this->manager = $this->createStationMember($this->station, 'manager', withTeamRole: false);
        $this->member = $this->createStationMember($this->station, withTeamRole: false, userAttributes: ['name' => 'Marie Membre']);
    }

    /**
     * Feature packages register these routes later; the notifier only needs their names.
     */
    private function registerMaterialRoutes(): void
    {
        Route::get('reservations/{reservation}', fn () => null)->name('reservations.show');
        Route::get('issues', fn () => null)->name('issues.index');
        Route::get('equipment/{equipment_item}', fn () => null)->name('equipment.show');
        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * @return list<int>
     */
    private function recipientIds(): array
    {
        return DatabaseNotification::query()->orderBy('notifiable_id')->pluck('notifiable_id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    public function test_approval_requests_notify_active_owners_and_managers_except_the_actor(): void
    {
        $disabledManager = $this->createStationMember($this->station, 'manager', withTeamRole: false, userAttributes: ['disabled_at' => now()]);
        $otherStationManager = $this->createStationMember($this->createStation(), 'manager', withTeamRole: false);
        $reservation = Reservation::factory()->for($this->station)->create(['title' => 'Tournage', 'requested_by_id' => $this->member->id]);

        app(ImportantEventNotifier::class)->reservationNeedsApproval($reservation, $this->manager);

        $this->assertSame([$this->owner->id], $this->recipientIds());
        $notification = DatabaseNotification::query()->sole();
        $this->assertSame('workspace', $notification->type);
        $this->assertSame([
            'station_id' => $this->station->id,
            'kind' => 'reservation_approval_requested',
            'reservation_id' => $reservation->id,
            'category' => 'reservations',
            'title' => 'Réservation à approuver',
            'body' => '[Studio Nord] '.$this->manager->name.' demande « Tournage ».',
            'action_path' => '/reservations/'.$reservation->id,
        ], $notification->data);
        $this->assertNotContains($disabledManager->id, $this->recipientIds());
        $this->assertNotContains($otherStationManager->id, $this->recipientIds());
    }

    public function test_member_requests_notify_every_manager(): void
    {
        $reservation = Reservation::factory()->for($this->station)->create(['requested_by_id' => $this->member->id]);

        app(ImportantEventNotifier::class)->reservationNeedsApproval($reservation, $this->member);

        $this->assertSame([$this->owner->id, $this->manager->id], $this->recipientIds());
    }

    public function test_status_changes_notify_the_requester_and_responsible_once_except_the_actor(): void
    {
        $responsible = $this->createStationMember($this->station, withTeamRole: false);
        $reservation = Reservation::factory()->for($this->station)->create([
            'title' => 'Reportage',
            'status' => 'rejected',
            'rejection_reason' => 'Matériel indisponible',
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $responsible->id,
        ]);

        app(ImportantEventNotifier::class)->reservationStatusChanged($reservation, $this->manager);

        $this->assertSame([$this->member->id, $responsible->id], $this->recipientIds());
        $data = DatabaseNotification::query()->firstOrFail()->data;
        $this->assertSame('Réservation refusée', $data['title']);
        $this->assertSame('[Studio Nord] '.$this->manager->name.' a refusé « Reportage ».', $data['body']);
        $this->assertSame('reservation_status_changed', $data['kind']);
        $this->assertSame('rejected', $data['status']);
        $this->assertSame($this->station->id, $data['station_id']);
    }

    public function test_status_changes_skip_the_actor_and_disabled_participants(): void
    {
        $disabled = User::factory()->create(['disabled_at' => now()]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'status' => 'approved',
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $disabled->id,
        ]);

        app(ImportantEventNotifier::class)->reservationStatusChanged($reservation, $this->member);

        $this->assertSame([], $this->recipientIds());
    }

    public function test_former_station_members_are_no_longer_notified(): void
    {
        $removedRequester = $this->createStationMember($this->station, withTeamRole: false);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $reservation = Reservation::factory()->for($this->station)->create([
            'status' => 'rejected',
            'requested_by_id' => $removedRequester->id,
            'responsible_user_id' => $this->member->id,
        ]);
        $issue = EquipmentIssue::factory()->for($this->station)->for($equipment)->create([
            'opened_by_id' => $removedRequester->id,
            'status' => 'resolved',
        ]);
        $this->station->users()->detach($removedRequester->id);

        app(ImportantEventNotifier::class)->reservationStatusChanged($reservation, $this->manager);
        app(ImportantEventNotifier::class)->equipmentIssueStatusChanged($issue, $this->manager);

        $this->assertSame([$this->member->id], $this->recipientIds());
    }

    public function test_opened_issues_notify_managers_with_the_open_issues_link(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-7']);
        $issue = EquipmentIssue::factory()->for($this->station)->for($equipment)->create(['type' => 'missing', 'opened_by_id' => $this->member->id]);

        app(ImportantEventNotifier::class)->equipmentIssueOpened($issue, $this->member);

        $this->assertSame([$this->owner->id, $this->manager->id], $this->recipientIds());
        $data = DatabaseNotification::query()->firstOrFail()->data;
        $this->assertSame('equipment', $data['category']);
        $this->assertSame('Nouvel incident matériel', $data['title']);
        $this->assertSame('[Studio Nord] Matériel manquant signalé pour CAM-7.', $data['body']);
        $this->assertSame('/issues?status=open', $data['action_path']);
        $this->assertSame('equipment_issue_opened', $data['kind']);
        $this->assertSame($issue->id, $data['issue_id']);
    }

    public function test_technicians_are_told_about_equipment_problems_but_not_about_approval_requests(): void
    {
        $technician = $this->createStationMember($this->station, 'technician', withTeamRole: false);
        $reservation = Reservation::factory()->for($this->station)->create(['requested_by_id' => $this->member->id]);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $issue = EquipmentIssue::factory()->for($this->station)->for($equipment)->create(['type' => 'damage']);

        app(ImportantEventNotifier::class)->reservationNeedsApproval($reservation, $this->member);

        $this->assertNotContains($technician->id, $this->recipientIds());

        app(ImportantEventNotifier::class)->equipmentIssueReported($issue, $this->member);

        $this->assertContains($technician->id, $this->recipientIds());
    }

    public function test_reported_problems_notify_active_managers_except_the_reporter(): void
    {
        $this->createStationMember($this->station, 'manager', withTeamRole: false, userAttributes: ['disabled_at' => now()]);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-8', 'name' => 'Caméra B']);
        $issue = EquipmentIssue::factory()->for($this->station)->for($equipment)->create(['type' => 'damage']);

        app(ImportantEventNotifier::class)->equipmentIssueReported($issue, $this->manager, appended: true);

        $this->assertSame([$this->owner->id], $this->recipientIds());
        $data = DatabaseNotification::query()->sole()->data;
        $this->assertSame('equipment', $data['category']);
        $this->assertSame('Problème signalé sur du matériel', $data['title']);
        $this->assertSame("[Studio Nord] {$this->manager->name} complète le signalement en cours pour CAM-8 · Caméra B.", $data['body']);
        $this->assertSame('/issues?status=open', $data['action_path']);
        $this->assertSame('equipment_issue_reported', $data['kind']);
        $this->assertSame($issue->id, $data['issue_id']);
        $this->assertSame($equipment->id, $data['equipment_item_id']);
    }

    public function test_due_maintenance_notifies_every_manager_but_the_one_who_triggered_it(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $plan = MaintenancePlan::factory()->forItem($equipment)->create(['name' => 'Révision', 'next_due_on' => '2026-09-01']);

        app(ImportantEventNotifier::class)->maintenanceDue($plan, 3);

        $this->assertSame([$this->owner->id, $this->manager->id], $this->recipientIds());
        $data = DatabaseNotification::query()->firstOrFail()->data;
        $this->assertSame('Entretien à prévoir', $data['title']);
        $this->assertSame('[Studio Nord] « Révision » est à prévoir pour 3 matériels. Échéance : 01.09.2026.', $data['body']);
        $this->assertSame('/maintenance', $data['action_path']);
        $this->assertSame('maintenance_due', $data['kind']);
        $this->assertSame($plan->id, $data['plan_id']);
        $this->assertSame(3, $data['issues_count']);

        DatabaseNotification::query()->delete();
        app(ImportantEventNotifier::class)->maintenanceDue($plan, 1, $this->owner);

        $this->assertSame([$this->manager->id], $this->recipientIds());
        $this->assertStringContainsString('est à prévoir pour 1 matériel.', DatabaseNotification::query()->sole()->data['body']);
    }

    public function test_resolved_issues_notify_the_opener_and_reservation_participants(): void
    {
        $responsible = $this->createStationMember($this->station, withTeamRole: false);
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-8']);
        $reservation = Reservation::factory()->for($this->station)->create(['requested_by_id' => $this->member->id, 'responsible_user_id' => $responsible->id]);
        $issue = EquipmentIssue::factory()->for($this->station)->for($equipment)->create([
            'reservation_id' => $reservation->id,
            'opened_by_id' => $this->manager->id,
            'status' => 'resolved',
        ]);

        app(ImportantEventNotifier::class)->equipmentIssueStatusChanged($issue, $this->manager);

        $this->assertSame([$this->member->id, $responsible->id], $this->recipientIds());
        $data = DatabaseNotification::query()->firstOrFail()->data;
        $this->assertSame('Incident résolu', $data['title']);
        $this->assertSame('[Studio Nord] L’incident concernant CAM-8 a été résolu.', $data['body']);
        $this->assertSame('/equipment/'.$equipment->id, $data['action_path']);
        $this->assertSame('equipment_issue_resolved', $data['kind']);
        $this->assertSame($equipment->id, $data['equipment_item_id']);
    }

    public function test_inbox_email_is_queued_only_for_recipients_who_opted_in(): void
    {
        $this->owner->forceFill(['notification_preferences' => ['reservations' => true]])->save();
        $this->manager->forceFill(['notification_preferences' => ['equipment' => true]])->save();
        $reservation = Reservation::factory()->for($this->station)->create();

        app(ImportantEventNotifier::class)->reservationNeedsApproval($reservation, $this->member);

        $this->assertSame(2, DatabaseNotification::query()->count());
        Queue::assertPushed(SendQueuedNotifications::class, 1);
        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof InboxEmail
            && $job->notifiables->pluck('id')->all() === [$this->owner->id]);
    }

    public function test_nothing_is_written_when_the_notification_module_is_disabled(): void
    {
        config(['starter.features.notifications' => false]);
        $reservation = Reservation::factory()->for($this->station)->create();

        app(ImportantEventNotifier::class)->reservationNeedsApproval($reservation, $this->member);

        $this->assertSame(0, DatabaseNotification::query()->count());
        Queue::assertNothingPushed();
    }
}
