<?php

namespace Tests\Feature;

use App\Actions\Notifications\ImportantEventNotifier;
use App\Actions\Notifications\SendNotification;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class NotificationInboxStationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Queue::fake();
        $this->setUpStationPermissions();
    }

    public function test_opening_a_notification_marks_it_read_and_follows_its_action_path(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');
        $borrower = $this->createStationMember($station, 'member', canSelfService: true);
        $reservation = Reservation::factory()->for($station)->create([
            'requested_by_id' => $borrower->id,
            'responsible_user_id' => $borrower->id,
            'status' => 'requested',
        ]);

        app(ImportantEventNotifier::class)->reservationNeedsApproval($reservation, $borrower);

        $notification = $this->workspaceNotifications($manager)->sole();
        $this->assertSame('Réservation à approuver', $notification->data['title']);
        $this->assertSame($station->id, $notification->data['station_id']);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('notifications.unreadCount', 1));

        $this->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('reservations.show', $reservation->id, absolute: false));

        $this->assertNotNull($notification->refresh()->read_at);

        $ownerNotification = $this->workspaceNotifications($owner)->sole();

        $this->get(route('notifications.open', $ownerNotification->id))->assertNotFound();
        $this->assertNull($ownerNotification->refresh()->read_at);
    }

    public function test_opening_a_notification_of_another_membership_switches_the_active_station(): void
    {
        $activeStation = $this->createStation(['name' => 'Studio Lausanne']);
        $otherStation = $this->createStation(['name' => 'Studio Genève']);
        $manager = $this->createStationMember($activeStation, 'manager');
        $this->attachToStation($manager, $otherStation, 'manager');
        $notification = $this->notify($manager, $otherStation, '/reservations');

        $this->actingAs($manager)
            ->get(route('notifications.open', $notification->id))
            ->assertRedirect('/reservations');

        $this->assertSame($otherStation->id, $manager->refresh()->current_station_id);
        $this->assertNotNull($notification->refresh()->read_at);
    }

    public function test_opening_a_notification_of_a_station_the_user_left_returns_to_the_inbox(): void
    {
        $activeStation = $this->createStation();
        $formerStation = $this->createStation();
        $member = $this->createStationMember($activeStation);
        $notification = $this->notify($member, $formerStation, '/reservations');

        $this->actingAs($member)
            ->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('notifications.index'))
            ->assertInertiaFlash('toast', [
                'type' => 'error',
                'message' => 'Vous n’avez plus accès à la station de cette notification.',
            ]);

        $this->assertSame($activeStation->id, $member->refresh()->current_station_id);
        $this->assertNotNull($notification->refresh()->read_at);
    }

    public function test_opening_an_archived_station_notification_does_not_switch_to_it(): void
    {
        $activeStation = $this->createStation();
        $archivedStation = $this->createStation(['archived_at' => now()]);
        $member = $this->createStationMember($activeStation);
        $this->attachToStation($member, $archivedStation);
        $notification = $this->notify($member, $archivedStation, '/reservations');

        $this->actingAs($member)
            ->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('notifications.index'));

        $this->assertSame($activeStation->id, $member->refresh()->current_station_id);
    }

    public function test_notifications_without_station_or_action_path_open_safely(): void
    {
        $user = User::factory()->create();
        $withoutAction = app(SendNotification::class)->handle($user, 'account', 'Compte', 'Votre compte a changé.');
        $withAction = app(SendNotification::class)->handle($user, 'account', 'Profil', 'Profil mis à jour.', '/settings/profile');

        $this->assertInstanceOf(DatabaseNotification::class, $withoutAction);
        $this->assertInstanceOf(DatabaseNotification::class, $withAction);

        $this->actingAs($user)
            ->get(route('notifications.open', $withoutAction->id))
            ->assertRedirect(route('dashboard'));
        $this->get(route('notifications.open', $withAction->id))
            ->assertRedirect('/settings/profile');

        $this->assertNull($user->refresh()->current_station_id);
        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_the_open_route_requires_authentication_a_uuid_and_the_notifications_feature(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station);
        $notification = $this->notify($member, $station, '/dashboard');

        $this->get(route('notifications.open', $notification->id))->assertRedirect(route('login'));

        $this->actingAs($member)->get('/notifications/not-a-uuid/open')->assertNotFound();

        config(['starter.features.notifications' => false]);

        $this->get(route('notifications.open', $notification->id))->assertNotFound();
        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_marking_all_notifications_as_read_can_be_scoped_to_a_station(): void
    {
        $activeStation = $this->createStation();
        $otherStation = $this->createStation();
        $manager = $this->createStationMember($activeStation, 'manager');
        $this->attachToStation($manager, $otherStation, 'manager');
        $activeNotification = $this->notify($manager, $activeStation, '/dashboard');
        $otherNotification = $this->notify($manager, $otherStation, '/dashboard');
        $accountNotification = app(SendNotification::class)->handle($manager, 'account', 'Compte', 'Message');
        $this->assertInstanceOf(DatabaseNotification::class, $accountNotification);

        $this->actingAs($manager)
            ->patch(route('notifications.read-all', ['station' => $activeStation->id]))
            ->assertRedirect();

        $this->assertNotNull($activeNotification->refresh()->read_at);
        $this->assertNull($otherNotification->refresh()->read_at);
        $this->assertNull($accountNotification->refresh()->read_at);

        $this->patch(route('notifications.read-all', ['station' => 'invalid']))->assertSessionHasErrors('station');
        $this->assertNull($otherNotification->refresh()->read_at);

        $this->patch(route('notifications.read-all'))->assertRedirect();

        $this->assertNotNull($otherNotification->refresh()->read_at);
        $this->assertNotNull($accountNotification->refresh()->read_at);
    }

    public function test_scoped_read_all_never_touches_other_users_notifications(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');
        $ownerNotification = $this->notify($owner, $station, '/dashboard');

        $this->actingAs($manager)
            ->patch(route('notifications.read-all', ['station' => $station->id]))
            ->assertRedirect();

        $this->assertNull($ownerNotification->refresh()->read_at);
    }

    public function test_the_inbox_can_be_filtered_by_one_of_the_users_stations(): void
    {
        $activeStation = $this->createStation(['name' => 'Studio Lausanne']);
        $otherStation = $this->createStation(['name' => 'Studio Genève']);
        $foreignStation = $this->createStation();
        $manager = $this->createStationMember($activeStation, 'manager');
        $this->attachToStation($manager, $otherStation, 'manager');
        $this->notify($manager, $activeStation, '/dashboard', 'Lausanne');
        $this->notify($manager, $otherStation, '/dashboard', 'Genève');
        app(SendNotification::class)->handle($manager, 'account', 'Compte', 'Message');

        $this->actingAs($manager)
            ->get(route('notifications.index', ['station' => $otherStation->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('notifications/Index')
                ->where('items.total', 1)
                ->where('items.data.0.data.title', 'Genève')
                ->where('items.data.0.data.station_id', $otherStation->id)
                ->where('filters.station', $otherStation->id)
                ->has('auth.stations', 2));

        $this->get(route('notifications.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.total', 3)
                ->where('filters.station', null));

        $this->get(route('notifications.index', ['station' => $foreignStation->id]))->assertSessionHasErrors('station');
        $this->get(route('notifications.index', ['station' => 'abc']))->assertSessionHasErrors('station');
    }

    private function notify(User $user, Station $station, string $actionPath, string $title = 'Notification de station'): DatabaseNotification
    {
        $notification = app(SendNotification::class)->handle(
            $user,
            'reservations',
            $title,
            "[{$station->name}] Message",
            $actionPath,
            false,
            ['station_id' => $station->id, 'kind' => 'reservation_status_changed'],
        );

        $this->assertInstanceOf(DatabaseNotification::class, $notification);

        return $notification;
    }

    /**
     * @return MorphMany<DatabaseNotification, User>
     */
    private function workspaceNotifications(User $user): MorphMany
    {
        return $user->notifications()->where('type', 'workspace');
    }
}
