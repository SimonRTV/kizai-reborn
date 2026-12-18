<?php

namespace Tests\Feature;

use App\Actions\Notifications\SendOperationalReminders;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\InboxEmail;
use App\Policies\ReservationPolicy;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class OperationalReminderTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        Queue::fake();
        Cache::flush();
        $this->setUpStationPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_return_reminders_and_manager_digests_are_role_scoped_and_deduplicated(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 07:00:00', 'UTC'));

        $station = $this->createStation(['name' => 'Studio Lausanne', 'timezone' => 'UTC']);
        $member = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');

        $dueSoon = $this->withLine(Reservation::factory()->for($station)->create([
            'title' => 'Interview extérieur',
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHours(12),
        ]));
        $overdue = $this->withLine(Reservation::factory()->for($station)->create([
            'title' => 'Tournage en studio',
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]));
        $this->withLine(Reservation::factory()->for($station)->create([
            'title' => 'Reportage rendu',
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'return_pending',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDays(2),
        ]), 'return_reported');
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => 'requested',
        ]);
        $equipment = EquipmentItem::factory()->for($station)->create(['custody_status' => 'pending_inspection']);
        EquipmentIssue::factory()->for($station)->for($equipment)->create(['status' => 'open']);

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $memberReminders = $this->notificationsOf($member);
        $this->assertCount(2, $memberReminders);
        $this->assertSame(
            ['reservation_return_due', 'reservation_return_overdue'],
            $memberReminders->map(fn (DatabaseNotification $notification): string => $notification->data['kind'])->sort()->values()->all(),
        );

        $upcoming = $memberReminders->firstWhere('data.kind', 'reservation_return_due');
        $this->assertInstanceOf(DatabaseNotification::class, $upcoming);
        $this->assertSame('operations', $upcoming->data['category']);
        $this->assertSame('Retour à préparer', $upcoming->data['title']);
        $this->assertSame('[Studio Lausanne] Le matériel de « Interview extérieur » doit être rendu dans les prochaines 24 heures.', $upcoming->data['body']);
        $this->assertSame('/reservations/'.$dueSoon->id, $upcoming->data['action_path']);
        $this->assertSame($dueSoon->id, $upcoming->data['reservation_id']);
        $this->assertSame($station->id, $upcoming->data['station_id']);
        $this->assertSame("reservation-return-due:{$dueSoon->id}:{$dueSoon->ends_at->getTimestamp()}", $upcoming->data['reminder_key']);

        $late = $memberReminders->firstWhere('data.kind', 'reservation_return_overdue');
        $this->assertInstanceOf(DatabaseNotification::class, $late);
        $this->assertSame('Retour en retard', $late->data['title']);
        $this->assertSame('[Studio Lausanne] Le matériel de « Tournage en studio » devait être rendu le 09.08.2026 07:00. Signalez le retour dès que possible.', $late->data['body']);
        $this->assertSame("reservation-return-overdue:{$overdue->id}:2026-08-10", $late->data['reminder_key']);

        foreach ([$manager, $owner] as $recipient) {
            $this->assertCount(2, $this->notificationsOf($recipient));

            $lateForManagers = $this->notificationsOf($recipient)->firstWhere('data.kind', 'reservation_overdue_manager');
            $this->assertInstanceOf(DatabaseNotification::class, $lateForManagers);
            $this->assertSame('operations', $lateForManagers->data['category']);
            $this->assertSame('Retour en retard', $lateForManagers->data['title']);
            $this->assertSame("[Studio Lausanne] Le matériel de « Tournage en studio » (responsable : {$member->name}) devait être rendu le 09.08.2026 07:00.", $lateForManagers->data['body']);
            $this->assertSame('/reservations/'.$overdue->id, $lateForManagers->data['action_path']);
            $this->assertSame("reservation-overdue-manager:{$overdue->id}:{$overdue->ends_at->getTimestamp()}", $lateForManagers->data['reminder_key']);

            $digest = $this->notificationsOf($recipient)->firstWhere('data.kind', 'operations_daily_digest');
            $this->assertInstanceOf(DatabaseNotification::class, $digest);
            $this->assertSame('operations_daily_digest', $digest->data['kind']);
            $this->assertSame('Point opérations du jour', $digest->data['title']);
            $this->assertSame('[Studio Lausanne] 1 demande à décider, 1 retour en retard, 1 retour à inspecter et 1 incident ouvert.', $digest->data['body']);
            $this->assertSame('/dashboard', $digest->data['action_path']);
            $this->assertSame("operations-digest:{$station->id}:2026-08-10", $digest->data['reminder_key']);
            $this->assertSame(
                ['pending_approvals' => 1, 'departures_today' => 0, 'unclaimed_approvals' => 0, 'overdue_returns' => 1, 'pending_inspections' => 1, 'open_issues' => 1],
                array_intersect_key($digest->data, array_flip(['pending_approvals', 'departures_today', 'unclaimed_approvals', 'overdue_returns', 'pending_inspections', 'open_issues'])),
            );
        }

        $this->assertSame(0, $this->notificationsOf($member)->where('data.kind', 'operations_daily_digest')->count());
        $this->assertSame(0, $this->notificationsOf($manager)->whereIn('data.kind', ['reservation_return_due', 'reservation_return_overdue'])->count());

        Cache::flush();
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(2, $this->notificationsOf($member));
        $this->assertCount(2, $this->notificationsOf($manager));
        $this->assertCount(2, $this->notificationsOf($owner));
    }

    public function test_reminder_emails_are_only_queued_for_recipients_who_opted_in_to_operations(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 07:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $member = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');
        $member->forceFill(['notification_preferences' => ['operations' => true]])->save();
        $manager->forceFill(['notification_preferences' => ['operations' => true]])->save();
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHours(5),
        ]));
        Reservation::factory()->for($station)->create(['status' => 'requested']);

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(1, $this->notificationsOf($member));
        $this->assertCount(1, $this->notificationsOf($manager));
        $this->assertCount(1, $this->notificationsOf($owner));
        $this->assertSame(['member' => 1, 'manager' => 1, 'other manager' => 0], [
            'member' => $this->queuedInboxEmails($member),
            'manager' => $this->queuedInboxEmails($manager),
            'other manager' => $this->queuedInboxEmails($owner),
        ]);
    }

    public function test_the_digest_is_sent_at_seven_in_the_station_timezone_only(): void
    {
        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        Reservation::factory()->for($station)->create(['status' => 'requested']);

        Carbon::setTestNow(Carbon::parse('2026-08-10 07:00:00', 'UTC'));
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(0, $this->notificationsOf($manager));

        Carbon::setTestNow(Carbon::parse('2026-08-10 05:00:00', 'UTC'));
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $digest = $this->notificationsOf($manager)->sole();
        $this->assertSame("operations-digest:{$station->id}:2026-08-10", $digest->data['reminder_key']);
        $this->assertStringEndsWith('1 demande à décider.', $digest->data['body']);
    }

    public function test_manager_overdue_alert_names_the_next_pickup_of_equipment_still_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));
        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        $restricted = $this->createStationMember($station, 'manager');
        $this->revokeMaterialPermission($restricted, ReservationPolicy::VIEW);
        $borrower = $this->createStationMember($station);
        $camera = EquipmentItem::factory()->for($station)->create(['name' => 'Caméra A', 'asset_tag' => 'CAM-A']);
        $lens = EquipmentItem::factory()->for($station)->create(['asset_tag' => 'LENS-B']);
        $overdue = Reservation::factory()->for($station)->checkedOut()->create([
            'responsible_user_id' => $borrower->id, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(),
        ]);
        $overdue->items()->create(['equipment_item_id' => $camera->id, 'status' => 'issued']);
        $overdue->items()->create(['equipment_item_id' => $lens->id, 'status' => 'return_reported']);

        foreach ([
            ['Expired', 'approved', -2, -1, $camera, 'reserved'],
            ['Returned lens', 'approved', 0, 1, $lens, 'reserved'],
            ['Left behind', 'approved', 0, 1, $camera, 'not_issued'],
            ['Unapproved', 'requested', 1, 2, $camera, 'reserved'],
            ['Studio B', 'approved', 3, 4, $camera, 'reserved'],
            ['Later pickup', 'approved', 5, 6, $camera, 'reserved'],
        ] as [$title, $status, $start, $end, $item, $lineStatus]) {
            $pickup = Reservation::factory()->for($station)->create([
                'title' => $title, 'status' => $status, 'starts_at' => now()->addHours($start), 'ends_at' => now()->addHours($end),
            ]);
            $pickup->items()->create(['equipment_item_id' => $item->id, 'status' => $lineStatus]);
            if ($title === 'Studio B') {
                $pickup->items()->create(['equipment_item_id' => $lens->id, 'status' => 'reserved']);
            }
        }

        $reminders = app(SendOperationalReminders::class);
        $this->assertGreaterThan(0, $reminders->handle(now()));
        $this->assertSame(0, $reminders->handle(now()));
        $alert = $this->notificationsOf($manager)->where('data.kind', 'reservation_overdue_manager')->sole();
        $this->assertStringEndsWith('Le retrait de « Studio B » est prévu le 10.08.2026 14:00 avec CAM-A (Caméra A).', $alert->data['body']);
        foreach ([$borrower, $restricted] as $recipient) {
            $this->assertStringNotContainsString('Studio B', $this->notificationsOf($recipient)->sole()->data['body']);
        }
    }

    public function test_digest_summary_agrees_each_count_in_lowercase_french(): void
    {
        $this->assertSame(
            '2 demandes à décider, 1 retour en retard et 3 incidents ouverts.',
            SendOperationalReminders::digestSummary(['pending_approvals' => 2, 'overdue_returns' => 1, 'pending_inspections' => 0, 'open_issues' => 3]),
        );
        $this->assertSame('1 retour à inspecter.', SendOperationalReminders::digestSummary(['pending_inspections' => 1]));
        $this->assertSame(
            '1 départ du jour, 2 réservations approuvées non retirées et 1 retour en retard.',
            SendOperationalReminders::digestSummary(['departures_today' => 1, 'unclaimed_approvals' => 2, 'overdue_returns' => 1]),
        );
        $this->assertSame(
            '3 départs du jour et 1 réservation approuvée non retirée.',
            SendOperationalReminders::digestSummary(['departures_today' => 3, 'unclaimed_approvals' => 1]),
        );
    }

    public function test_borrowers_are_no_longer_reminded_once_every_item_is_reported_back(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $member = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'return_pending',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->addHours(5),
        ]), 'return_reported');
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'return_pending',
            'starts_at' => now()->subDays(4),
            'ends_at' => now()->subDays(2),
        ]), 'return_reported');
        $partiallyReturned = $this->withLine($this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(4),
            'ends_at' => now()->subDay(),
        ]), 'return_reported'));

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $reminder = $this->notificationsOf($member)->sole();
        $this->assertSame('reservation_return_overdue', $reminder->data['kind']);
        $this->assertSame($partiallyReturned->id, $reminder->data['reservation_id']);
        $this->assertSame(
            [$partiallyReturned->id],
            $this->notificationsOf($manager)->where('data.kind', 'reservation_overdue_manager')->pluck('data.reservation_id')->all(),
        );
        $this->assertSame(
            ['overdue_returns' => 1, 'pending_inspections' => 3],
            array_intersect_key(app(SendOperationalReminders::class)->digestCounts($station, now()), array_flip(['overdue_returns', 'pending_inspections'])),
        );
    }

    public function test_the_responsible_user_is_reminded_once_of_a_pickup_planned_within_a_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['name' => 'Studio Lausanne', 'timezone' => 'Europe/Zurich']);
        $requester = $this->createStationMember($station);
        $responsible = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $pickup = $this->withLine(Reservation::factory()->for($station)->create([
            'title' => 'Tournage Vevey',
            'requested_by_id' => $requester->id,
            'responsible_user_id' => $responsible->id,
            'status' => 'approved',
            'starts_at' => now()->addHours(20),
            'ends_at' => now()->addDays(3),
        ]), 'reserved');
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $responsible->id,
            'status' => 'approved',
            'starts_at' => now()->addHours(30),
            'ends_at' => now()->addDays(3),
        ]), 'reserved');
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $responsible->id,
            'status' => 'requested',
            'starts_at' => now()->addHours(10),
            'ends_at' => now()->addDays(3),
        ]), 'reserved');
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $responsible->id,
            'status' => 'approved',
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->addDays(3),
        ]), 'reserved');

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();
        Cache::flush();
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $reminder = $this->notificationsOf($responsible)->sole();
        $this->assertSame('operations', $reminder->data['category']);
        $this->assertSame('reservation_pickup_due', $reminder->data['kind']);
        $this->assertSame('Sortie prévue demain', $reminder->data['title']);
        $this->assertSame('[Studio Lausanne] Le matériel de « Tournage Vevey » est à retirer le 11.08.2026 07:00.', $reminder->data['body']);
        $this->assertSame('/reservations/'.$pickup->id, $reminder->data['action_path']);
        $this->assertSame($pickup->id, $reminder->data['reservation_id']);
        $this->assertSame("reservation-pickup:{$pickup->id}:{$pickup->starts_at->getTimestamp()}", $reminder->data['reminder_key']);
        $this->assertCount(0, $this->notificationsOf($requester));
        $this->assertCount(0, $this->notificationsOf($manager));

        $pickup->update(['starts_at' => now()->addHours(22)]);
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(2, $this->notificationsOf($responsible));
        $this->assertSame('approved', $pickup->fresh()->status->value);
    }

    public function test_the_digest_counts_departures_of_the_day_and_approved_reservations_never_picked_up(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 05:00:00', 'UTC'));

        $station = $this->createStation(['name' => 'Studio Lausanne', 'timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $departing = fn (string $startsAt, string $endsAt, string $status = 'approved'): Reservation => $this->withLine(Reservation::factory()->for($station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'status' => $status,
            'starts_at' => Carbon::parse($startsAt, 'Europe/Zurich')->utc(),
            'ends_at' => Carbon::parse($endsAt, 'Europe/Zurich')->utc(),
        ]), 'reserved');
        $departing('2026-08-10 09:00', '2026-08-12 18:00');
        $departing('2026-08-10 23:30', '2026-08-12 18:00');
        $departing('2026-08-11 00:30', '2026-08-12 18:00');
        $departing('2026-08-10 10:00', '2026-08-12 18:00', 'cancelled');
        $unclaimed = $departing('2026-08-06 09:00', '2026-08-08 18:00');

        $this->assertSame(
            ['pending_approvals' => 0, 'departures_today' => 2, 'unclaimed_approvals' => 1, 'overdue_returns' => 0, 'pending_inspections' => 0, 'open_issues' => 0, 'maintenance_due' => 0, 'maintenance_late' => 0],
            app(SendOperationalReminders::class)->digestCounts($station, now()),
        );

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $digest = $this->notificationsOf($manager)->sole();
        $this->assertSame('[Studio Lausanne] 2 départs du jour et 1 réservation approuvée non retirée.', $digest->data['body']);
        $this->assertSame(2, $digest->data['departures_today']);
        $this->assertSame(1, $digest->data['unclaimed_approvals']);
        $this->assertSame('approved', $unclaimed->fresh()->status->value);
    }

    public function test_the_digest_counts_maintenance_to_plan_and_equipment_overdue_from_maintenance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 05:00:00', 'UTC'));

        $station = $this->createStation(['name' => 'Studio Lausanne', 'timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station);
        $camera = EquipmentItem::factory()->for($station)->create();
        $light = EquipmentItem::factory()->for($station)->create();
        $plan = MaintenancePlan::factory()->forItem($camera)->create(['name' => 'Nettoyage du capteur', 'next_due_on' => '2026-08-15']);
        EquipmentIssue::factory()->for($station)->for($camera)->create([
            'type' => 'preventive',
            'maintenance_plan_id' => $plan->id,
            'scheduled_for' => '2026-08-15',
        ]);
        // Due without a work order yet, and a plan that is still far away.
        MaintenancePlan::factory()->forItem($light)->create(['next_due_on' => '2026-08-12', 'lead_days' => 14]);
        MaintenancePlan::factory()->forItem($light)->create(['next_due_on' => '2027-06-01']);
        $late = EquipmentItem::factory()->for($station)->create(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->for($late)->create(['type' => 'maintenance', 'expected_back_on' => '2026-08-09']);
        $onTime = EquipmentItem::factory()->for($station)->create(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($station)->for($onTime)->create(['type' => 'maintenance', 'expected_back_on' => '2026-08-10']);

        $counts = app(SendOperationalReminders::class)->digestCounts($station, now());

        $this->assertSame(2, $counts['maintenance_due']);
        $this->assertSame(1, $counts['maintenance_late']);
        $this->assertSame(3, $counts['open_issues']);

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $digest = $this->notificationsOf($manager)->sole();
        $this->assertSame(
            '[Studio Lausanne] 3 incidents ouverts, 2 entretiens à prévoir et 1 matériel en maintenance dont le retour est dépassé.',
            $digest->data['body'],
        );
        $this->assertSame(2, $digest->data['maintenance_due']);
        $this->assertSame(1, $digest->data['maintenance_late']);
        $this->assertCount(0, $this->notificationsOf($member));
    }

    public function test_the_digest_agrees_the_maintenance_counts_in_french(): void
    {
        $this->assertSame(
            '1 entretien à prévoir et 2 matériels en maintenance dont le retour est dépassé.',
            SendOperationalReminders::digestSummary(['maintenance_due' => 1, 'maintenance_late' => 2]),
        );
        $this->assertSame(
            '1 incident ouvert, 3 entretiens à prévoir et 1 matériel en maintenance dont le retour est dépassé.',
            SendOperationalReminders::digestSummary(['open_issues' => 1, 'maintenance_due' => 3, 'maintenance_late' => 1]),
        );
    }

    public function test_managers_are_told_once_when_a_loan_becomes_overdue_unless_it_is_their_own(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');
        $disabledManager = $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);
        $member = $this->createStationMember($station);
        $overdue = $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $manager->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subHour(),
        ]));

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse('2026-08-11 09:00:00', 'UTC'));
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertSame(
            ['reservation_return_overdue', 'reservation_return_overdue'],
            $this->notificationsOf($manager)->pluck('data.kind')->all(),
        );
        $this->assertSame(['reservation_overdue_manager'], $this->notificationsOf($owner)->pluck('data.kind')->all());
        $this->assertCount(0, $this->notificationsOf($disabledManager));
        $this->assertCount(0, $this->notificationsOf($member));

        $overdue->update(['ends_at' => now()->subMinutes(10)]);
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(2, $this->notificationsOf($owner));
    }

    public function test_no_digest_is_sent_when_nothing_needs_attention(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 07:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');
        Reservation::factory()->for($station)->create(['status' => 'approved']);
        EquipmentIssue::factory()->for($station)->create(['status' => 'resolved']);

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(0, $this->notificationsOf($manager));
        $this->assertCount(0, $this->notificationsOf($owner));
    }

    public function test_archived_stations_are_skipped(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 07:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC', 'archived_at' => now()->subDay()]);
        $manager = $this->createStationMember($station, 'manager');
        Reservation::factory()->for($station)->create(['status' => 'requested']);

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(0, $this->notificationsOf($manager));
    }

    public function test_overdue_reminders_repeat_once_per_station_local_day_for_thirty_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $member = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $overdue = $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDays(2),
        ]));
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDays(31),
        ]));

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse('2026-08-10 15:00:00', 'UTC'));
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(1, $this->notificationsOf($member));

        Carbon::setTestNow(Carbon::parse('2026-08-10 22:30:00', 'UTC'));
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $reminders = $this->notificationsOf($member);
        $this->assertCount(2, $reminders);
        $this->assertEqualsCanonicalizing(
            ["reservation-return-overdue:{$overdue->id}:2026-08-10", "reservation-return-overdue:{$overdue->id}:2026-08-11"],
            $reminders->map(fn (DatabaseNotification $notification): string => $notification->data['reminder_key'])->all(),
        );
        $this->assertSame(
            ["reservation-overdue-manager:{$overdue->id}:{$overdue->ends_at->getTimestamp()}"],
            $this->notificationsOf($manager)->map(fn (DatabaseNotification $notification): string => $notification->data['reminder_key'])->all(),
        );
    }

    public function test_upcoming_reminders_are_sent_again_when_the_due_date_moves(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $member = $this->createStationMember($station);
        $reservation = $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHours(5),
        ]));

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();
        $this->assertCount(1, $this->notificationsOf($member));

        $reservation->update(['ends_at' => now()->addHours(20)]);
        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(2, $this->notificationsOf($member));
    }

    public function test_reminders_skip_disabled_users_and_reservations_that_are_not_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $disabled = $this->createStationMember($station, userAttributes: ['disabled_at' => now()]);
        $member = $this->createStationMember($station);
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $disabled->id,
            'status' => 'checked_out',
            'ends_at' => now()->addHours(5),
        ]));
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'approved',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHours(5),
        ]), 'reserved');
        $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'completed',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]), 'returned');

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(0, $this->notificationsOf($disabled));
        $this->assertCount(0, $this->notificationsOf($member));
    }

    public function test_an_overlapping_run_holding_the_cache_guard_sends_nothing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'UTC'));

        $station = $this->createStation(['timezone' => 'UTC']);
        $member = $this->createStationMember($station);
        $reservation = $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'ends_at' => now()->addHours(5),
        ]));
        $reminderKey = "reservation-return-due:{$reservation->id}:{$reservation->ends_at->getTimestamp()}";
        Cache::add('operational-reminder:'.hash('sha256', "{$member->id}:{$reminderKey}"), true, now()->addDay());

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertCount(0, $this->notificationsOf($member));
    }

    public function test_nothing_is_written_when_the_notifications_feature_is_disabled(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 07:00:00', 'UTC'));
        config(['starter.features.notifications' => false]);

        $station = $this->createStation(['timezone' => 'UTC']);
        $member = $this->createStationMember($station);
        $manager = $this->createStationMember($station, 'manager');
        $reservation = $this->withLine(Reservation::factory()->for($station)->create([
            'responsible_user_id' => $member->id,
            'status' => 'checked_out',
            'ends_at' => now()->addHours(5),
        ]));
        Reservation::factory()->for($station)->create(['status' => 'requested']);

        $this->artisan('reservations:send-operational-reminders')->assertSuccessful();

        $this->assertSame(0, DatabaseNotification::query()->count());
        $reminderKey = "reservation-return-due:{$reservation->id}:{$reservation->ends_at->getTimestamp()}";
        $this->assertFalse(Cache::has('operational-reminder:'.hash('sha256', "{$member->id}:{$reminderKey}")));
        $this->assertCount(0, $this->notificationsOf($manager));
    }

    public function test_the_command_is_scheduled_hourly_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'reservations:send-operational-reminders'));

        $this->assertCount(1, $events);

        $event = $events->sole();
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    /**
     * Add one equipment line with the given status to the reservation.
     */
    private function withLine(Reservation $reservation, string $status = 'issued'): Reservation
    {
        $reservation->items()->create([
            'equipment_item_id' => EquipmentItem::factory()->for($reservation->station)->create()->id,
            'status' => $status,
        ]);

        return $reservation;
    }

    private function queuedInboxEmails(User $user): int
    {
        return Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof InboxEmail
            && $job->notifiables->contains(fn (mixed $notifiable): bool => $notifiable instanceof User && $notifiable->is($user)))->count();
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    private function notificationsOf(User $user): Collection
    {
        return $user->notifications()->where('type', 'workspace')->get();
    }
}
