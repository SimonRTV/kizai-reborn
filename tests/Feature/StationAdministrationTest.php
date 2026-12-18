<?php

namespace Tests\Feature;

use App\Actions\Stations\ArchiveStation;
use App\Actions\Stations\AssignStationManager;
use App\Actions\Stations\EnsureStationManagerContinuity;
use App\Actions\Stations\RestoreStation;
use App\Actions\Users\DeleteUser;
use App\Http\Middleware\EnsureActiveStation;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\User;
use App\Policies\StationPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationAdministrationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Notification::fake();
        $this->setUpStationPermissions();
    }

    /**
     * A platform administrator: holds `stations.administer` and is a member of no station.
     */
    private function administrator(): User
    {
        $administrator = User::factory()->create(['name' => 'Admin Plateforme']);
        $administrator->givePermissionTo(StationPolicy::ADMINISTER);

        return $administrator;
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $station = $this->createStation();

        $this->get(route('stations.admin.index'))->assertRedirect(route('login'));
        $this->post(route('stations.admin.owner', $station))->assertRedirect(route('login'));
        $this->post(route('stations.admin.archive', $station))->assertRedirect(route('login'));
        $this->delete(route('stations.admin.restore', $station))->assertRedirect(route('login'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stationRoles(): array
    {
        return ['manager' => ['manager'], 'technician' => ['technician'], 'member' => ['member']];
    }

    #[DataProvider('stationRoles')]
    public function test_station_members_without_the_permission_are_forbidden(string $role): void
    {
        $station = $this->createStation();
        $user = $this->createStationMember($station, $role);
        $colleague = User::factory()->create();

        $this->actingAs($user)->get(route('stations.admin.index'))->assertForbidden();
        $this->actingAs($user)
            ->post(route('stations.admin.owner', $station), ['user_id' => $colleague->id])
            ->assertForbidden();
        $this->actingAs($user)->post(route('stations.admin.archive', $station))->assertForbidden();
        $this->actingAs($user)->delete(route('stations.admin.restore', $station))->assertForbidden();

        $this->assertFalse($colleague->belongsToStation($station));
        $this->assertNull($station->fresh()?->archived_at);
    }

    public function test_plain_accounts_without_a_station_are_forbidden(): void
    {
        $station = $this->createStation();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('stations.admin.index'))->assertForbidden();
        $this->actingAs($user)->post(route('stations.admin.archive', $station))->assertForbidden();
        $this->actingAs($user)->delete(route('stations.admin.restore', $station))->assertForbidden();
        $this->actingAs($user)
            ->post(route('stations.admin.owner', $station), ['user_id' => $user->id])
            ->assertForbidden();

        $this->assertFalse($user->belongsToStation($station));
    }

    public function test_the_station_team_role_never_grants_platform_oversight(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');

        $this->assertTrue($owner->hasRole((string) config('stations.team_role')));
        $this->assertFalse($owner->can(StationPolicy::ADMINISTER));
        $this->assertFalse($owner->can('administer', Station::class));
    }

    public function test_unknown_stations_return_not_found(): void
    {
        $administrator = $this->administrator();

        $this->actingAs($administrator)->post(route('stations.admin.archive', 999999))->assertNotFound();
        $this->actingAs($administrator)->delete(route('stations.admin.restore', 999999))->assertNotFound();
        $this->actingAs($administrator)
            ->post(route('stations.admin.owner', 999999), ['user_id' => $administrator->id])
            ->assertNotFound();
    }

    public function test_the_navigation_ability_is_shared_from_the_server(): void
    {
        $member = $this->createStationMember(role: 'manager');

        $this->actingAs($member)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.can.administerStations', false));

        $this->actingAs($this->administrator())->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.can.administerStations', true));
    }

    public function test_an_administrator_without_membership_lists_every_station(): void
    {
        $healthy = $this->createStation(['name' => 'Régie Genève']);
        $owner = $this->createStationMember($healthy, 'manager', userAttributes: ['name' => 'Alice Responsable']);
        $this->createStationMember($healthy, 'technician');
        $this->createStationMember($healthy, 'member');
        EquipmentItem::factory()->for($healthy)->create();
        EquipmentItem::factory()->for($healthy)->checkedOut()->create();

        $managerless = $this->createStation(['name' => 'Studio Lausanne']);
        $suspendedOwner = $this->createStationMember($managerless, 'manager', userAttributes: [
            'name' => 'Bruno Suspendu',
            'disabled_at' => now(),
        ]);
        $this->createStationMember($managerless, 'member');

        $archived = $this->createStation(['name' => 'Ancien car', 'archived_at' => now()]);

        $this->actingAs($this->administrator())
            ->get(route('stations.admin.index'))
            ->assertOk()
            ->assertSee('<title data-inertia="title">Administration des stations - ', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('stations/Administration')
                ->has('stations', 3)
                ->where('stations.0.id', $healthy->id)
                ->where('stations.0.name', 'Régie Genève')
                ->where('stations.0.status', 'active')
                ->where('stations.0.members_count', 3)
                ->where('stations.0.managers_count', 1)
                ->where('stations.0.active_managers_count', 1)
                ->where('stations.0.equipment_count', 2)
                ->where('stations.0.items_in_custody_count', 1)
                ->where('stations.0.managers.0.id', $owner->id)
                ->where('stations.0.managers.0.is_disabled', false)
                ->where('stations.1.id', $managerless->id)
                ->where('stations.1.status', 'managerless')
                ->where('stations.1.members_count', 2)
                ->where('stations.1.managers_count', 1)
                ->where('stations.1.active_managers_count', 0)
                ->where('stations.1.managers.0.id', $suspendedOwner->id)
                ->where('stations.1.managers.0.is_disabled', true)
                ->where('stations.2.id', $archived->id)
                ->where('stations.2.status', 'archived')
                ->where('stations.2.members_count', 0)
                ->where('stations.2.managers', [])
                ->whereNot('stations.2.archived_at', null)
                ->where('users', fn ($users): bool => collect($users)->pluck('id')->contains($owner->id)
                    && ! collect($users)->pluck('id')->contains($suspendedOwner->id)
                    && collect($users)->every(fn (array $user): bool => array_keys($user) === ['id', 'name', 'email'])),
            );
    }

    public function test_naming_a_non_member_manager_adds_the_membership_and_the_team_role(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);
        $administrator = $this->administrator();
        $newOwner = User::factory()->create(['name' => 'Chloé Relève']);

        $this->assertFalse($newOwner->hasRole((string) config('stations.team_role')));

        $this->actingAs($administrator)
            ->from(route('stations.admin.index'))
            ->post(route('stations.admin.owner', $station), ['user_id' => $newOwner->id])
            ->assertRedirect(route('stations.admin.index'))
            ->assertSessionHasNoErrors();

        $newOwner->refresh();
        $membership = $newOwner->membershipFor($station);

        $this->assertTrue($newOwner->managesStation($station));
        $this->assertTrue((bool) $membership?->getAttribute('can_auto_approve'));
        $this->assertTrue((bool) $membership?->getAttribute('can_self_service'));
        $this->assertSame($station->id, $newOwner->current_station_id);
        $this->assertTrue($newOwner->hasRole((string) config('stations.team_role')));
        $this->assertTrue($newOwner->can('update', $station));

        $this->assertDatabaseHas('user_management_events', [
            'user_id' => $newOwner->id,
            'actor_id' => $administrator->id,
            'action' => 'station_manager_assigned',
            'description' => 'Nommé responsable de la station « Studio Lausanne ».',
        ]);
        $this->assertDatabaseHas('activities', [
            'subject_type' => 'stations',
            'subject_id' => (string) $station->id,
            'event' => 'manager_assigned',
            'actor_id' => $administrator->id,
        ]);

        $notification = $newOwner->notifications()->sole();
        $this->assertSame('account', $notification->data['category']);
        $this->assertSame($station->id, $notification->data['station_id']);
        $this->assertStringContainsString('Studio Lausanne', $notification->data['body']);
        $this->assertSame(route('station.edit', absolute: false), $notification->data['action_path']);
    }

    public function test_naming_an_existing_member_manager_promotes_them_and_keeps_their_flags_and_active_station(): void
    {
        $station = $this->createStation();
        $otherStation = $this->createStation();
        $member = $this->createStationMember($station, 'member', canAutoApprove: false, canSelfService: true);
        $this->attachToStation($member, $otherStation);
        $member->update(['current_station_id' => $otherStation->id]);

        $this->actingAs($this->administrator())
            ->post(route('stations.admin.owner', $station), ['user_id' => $member->id])
            ->assertSessionHasNoErrors();

        $member->refresh();
        $membership = $member->membershipFor($station);

        $this->assertSame('manager', $membership?->getAttribute('role'));
        $this->assertFalse((bool) $membership?->getAttribute('can_auto_approve'));
        $this->assertTrue((bool) $membership?->getAttribute('can_self_service'));
        $this->assertSame($otherStation->id, $member->current_station_id);
        $this->assertSame(1, $station->users()->whereKey($member->id)->count());
        $this->assertSame('member', $member->membershipFor($otherStation)?->getAttribute('role'));
    }

    public function test_naming_an_manager_again_changes_nothing_and_records_nothing(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');

        $this->actingAs($this->administrator())
            ->post(route('stations.admin.owner', $station), ['user_id' => $owner->id])
            ->assertSessionHasNoErrors();

        $this->assertTrue($owner->managesStation($station));
        $this->assertDatabaseMissing('user_management_events', ['action' => 'station_manager_assigned']);
        $this->assertSame(0, $owner->notifications()->count());
    }

    public function test_an_administrator_naming_themself_manager_is_not_notified(): void
    {
        $station = $this->createStation();
        $administrator = $this->administrator();

        $this->actingAs($administrator)
            ->post(route('stations.admin.owner', $station), ['user_id' => $administrator->id])
            ->assertSessionHasNoErrors();

        $this->assertTrue($administrator->managesStation($station));
        $this->assertSame(0, $administrator->notifications()->count());
    }

    public function test_manager_assignment_is_validated_in_french(): void
    {
        $station = $this->createStation();
        $administrator = $this->administrator();
        $suspended = User::factory()->create(['disabled_at' => now()]);

        $this->actingAs($administrator)
            ->post(route('stations.admin.owner', $station), [])
            ->assertSessionHasErrors(['user_id' => 'Choisissez le compte à nommer responsable.']);
        $this->actingAs($administrator)
            ->post(route('stations.admin.owner', $station), ['user_id' => 'alice@example.com'])
            ->assertSessionHasErrors(['user_id' => 'Choisissez le compte à nommer responsable.']);
        $this->actingAs($administrator)
            ->post(route('stations.admin.owner', $station), ['user_id' => 999999])
            ->assertSessionHasErrors(['user_id' => 'Choisissez un compte actif.']);
        $this->actingAs($administrator)
            ->post(route('stations.admin.owner', $station), ['user_id' => $suspended->id])
            ->assertSessionHasErrors(['user_id' => 'Choisissez un compte actif.']);

        $this->assertSame(0, $station->users()->count());
    }

    public function test_an_archived_station_must_be_restored_before_naming_an_manager(): void
    {
        $station = $this->createStation(['archived_at' => now()]);
        $user = User::factory()->create();

        $this->actingAs($this->administrator())
            ->post(route('stations.admin.owner', $station), ['user_id' => $user->id])
            ->assertSessionHasErrors(['user_id' => 'Réactivez d’abord cette station avant de lui nommer un responsable.']);

        $this->assertFalse($user->belongsToStation($station));
    }

    public function test_an_administrator_archives_and_restores_a_station(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager');
        EquipmentItem::factory()->for($station)->create();
        // Equipment still out in another station never blocks this one.
        EquipmentItem::factory()->checkedOut()->create();
        $administrator = $this->administrator();

        $this->actingAs($administrator)
            ->from(route('stations.admin.index'))
            ->post(route('stations.admin.archive', $station))
            ->assertRedirect(route('stations.admin.index'))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($station->fresh()?->archived_at);
        $this->assertDatabaseHas('activities', [
            'subject_type' => 'stations',
            'subject_id' => (string) $station->id,
            'event' => 'archived',
            'actor_id' => $administrator->id,
        ]);
        $this->actingAs($owner->fresh())->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.activeStation', null)
            ->where('auth.stations', []));

        $this->actingAs($administrator)
            ->from(route('stations.admin.index'))
            ->delete(route('stations.admin.restore', $station))
            ->assertRedirect(route('stations.admin.index'))
            ->assertSessionHasNoErrors();

        $this->assertNull($station->fresh()?->archived_at);
        $this->assertDatabaseHas('activities', [
            'subject_type' => 'stations',
            'subject_id' => (string) $station->id,
            'event' => 'restored',
        ]);
        $this->actingAs($owner->fresh())->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.activeStation.id', $station->id));
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function openCustodyStates(): array
    {
        return [
            'one item checked out' => ['checkedOut', 1, 'La station « Studio Lausanne » ne peut pas être archivée : un matériel est encore sorti ou en attente d’inspection.'],
            'items pending inspection' => ['pendingInspection', 2, 'La station « Studio Lausanne » ne peut pas être archivée : 2 matériels sont encore sortis ou en attente d’inspection.'],
        ];
    }

    #[DataProvider('openCustodyStates')]
    public function test_a_station_with_equipment_still_out_cannot_be_archived(string $state, int $count, string $message): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        EquipmentItem::factory()->for($station)->count($count)->{$state}()->create();
        EquipmentItem::factory()->checkedOut()->create();

        $this->actingAs($this->administrator())
            ->post(route('stations.admin.archive', $station))
            ->assertSessionHasErrors(['station' => $message]);

        $this->assertNull($station->fresh()?->archived_at);
        $this->assertDatabaseMissing('activities', ['subject_type' => 'stations', 'event' => 'archived']);
    }

    public function test_a_station_with_reservations_still_expecting_equipment_cannot_be_archived(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $member = $this->createStationMember($station, 'member');
        $reservation = Reservation::factory()->for($station)->approved()->create(['responsible_user_id' => $member->id]);
        Reservation::factory()->for($station)->requested()->create();
        // Drafts, past approvals and closed reservations hold nothing.
        Reservation::factory()->for($station)->draft()->create();
        Reservation::factory()->for($station)->approved()->create(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]);
        Reservation::factory()->for($station)->completed()->create();
        // Reservations of another station never block this one.
        Reservation::factory()->approved()->create();
        $administrator = $this->administrator();

        $this->actingAs($administrator)
            ->post(route('stations.admin.archive', $station))
            ->assertSessionHasErrors(['station' => 'La station « Studio Lausanne » ne peut pas être archivée : 2 réservations sont encore demandées ou approuvées. Annulez-les ou refusez-les d’abord.']);

        $this->assertNull($station->fresh()?->archived_at);

        Reservation::query()->where('station_id', $station->id)->where('status', 'requested')->update(['status' => 'rejected']);

        $this->actingAs($administrator)
            ->post(route('stations.admin.archive', $station))
            ->assertSessionHasErrors(['station' => 'La station « Studio Lausanne » ne peut pas être archivée : une réservation est encore demandée ou approuvée. Annulez-la ou refusez-la d’abord.']);

        $reservation->update(['status' => 'cancelled']);

        $this->actingAs($administrator)
            ->post(route('stations.admin.archive', $station))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($station->fresh()?->archived_at);
    }

    public function test_archiving_a_station_revokes_its_pending_invitations(): void
    {
        $station = $this->createStation();
        $pending = StationInvitation::factory()->for($station)->create(['email' => 'new@example.com']);
        $expired = StationInvitation::factory()->for($station)->create(['expires_at' => now()->subDay()]);
        $otherStation = StationInvitation::factory()->create();

        app(ArchiveStation::class)->handle($station, $this->administrator());

        $this->assertNotNull($pending->fresh()?->revoked_at);
        $this->assertNull($expired->fresh()?->revoked_at);
        $this->assertNull($otherStation->fresh()?->revoked_at);
        $this->assertFalse($pending->fresh()?->isPending());
    }

    public function test_reservations_left_in_an_archived_station_do_not_block_deleting_the_account(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station, 'member');
        $this->createStationMember($station, 'manager');
        Reservation::factory()->for($station)->draft()->create(['responsible_user_id' => $member->id]);
        app(ArchiveStation::class)->handle($station, $this->administrator());

        app(DeleteUser::class)->handle($member);

        $this->assertModelMissing($member);
    }

    public function test_members_of_an_archived_station_are_not_offered_to_create_one(): void
    {
        $station = $this->createStation();
        $member = $this->createStationMember($station, 'member');
        app(ArchiveStation::class)->handle($station, $this->administrator());

        $this->assertFalse($member->fresh()?->can('create', Station::class));
        $this->actingAs($member->fresh())->get(route('stations.create'))->assertForbidden();
        $this->get(route('equipment.index'))
            ->assertRedirect(route('dashboard'))
            ->assertInertiaFlash('toast.message', EnsureActiveStation::NO_STATION_MESSAGE);
    }

    public function test_archiving_and_restoring_twice_is_harmless(): void
    {
        $station = $this->createStation();
        $administrator = $this->administrator();

        app(RestoreStation::class)->handle($station, $administrator);
        $this->assertDatabaseMissing('activities', ['subject_type' => 'stations', 'event' => 'restored']);

        app(ArchiveStation::class)->handle($station, $administrator);
        $archivedAt = $station->fresh()?->archived_at;
        $this->travel(1)->hours();
        app(ArchiveStation::class)->handle($station, $administrator);

        $this->assertEquals($archivedAt, $station->fresh()?->archived_at);
        $this->assertDatabaseCount('activities', 1);
    }

    public function test_the_actions_authorize_their_actor(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $colleague = User::factory()->create();

        foreach ([
            fn () => app(AssignStationManager::class)->handle($station, $owner, $colleague),
            fn () => app(ArchiveStation::class)->handle($station, $owner),
            fn () => app(RestoreStation::class)->handle($station, $owner),
        ] as $action) {
            try {
                $action();
                $this->fail('A station owner without stations.administer ran a platform action.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertFalse($colleague->belongsToStation($station));
        $this->assertNull(Station::query()->findOrFail($station->id)->archived_at);
    }

    public function test_a_suspended_account_cannot_be_named_manager_through_the_action(): void
    {
        $station = $this->createStation();
        $suspended = User::factory()->create(['disabled_at' => now()]);

        $this->expectExceptionMessage('Ce compte est suspendu : réactivez-le avant de le nommer responsable.');

        app(AssignStationManager::class)->handle($station, $this->administrator(), $suspended);
    }

    public function test_the_repaired_station_lets_its_previous_only_manager_be_suspended(): void
    {
        $station = $this->createStation();
        $departing = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'member');
        $successor = User::factory()->create();

        app(AssignStationManager::class)->handle($station, $this->administrator(), $successor);

        $this->assertNull(app(EnsureStationManagerContinuity::class)->stationRelyingOn($departing));
    }
}
