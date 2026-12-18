<?php

namespace Tests\Feature;

use App\Enums\LocationType;
use App\Models\EquipmentCategory;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\StationInvitation;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationIsolationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_a_verified_user_without_a_station_is_sent_to_onboarding(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('station.edit'))->assertRedirect(route('dashboard'));

        $creator = User::factory()->create();
        $creator->assignRole((string) config('stations.team_role'));

        $this->actingAs($creator)->get(route('station.edit'))->assertRedirect(route('stations.create'));
    }

    public function test_users_can_switch_only_to_stations_where_they_are_members(): void
    {
        $first = $this->createStation();
        $second = $this->createStation();
        $foreign = $this->createStation();
        $user = $this->createStationMember($first, 'member');
        $this->attachToStation($user, $second, 'technician');

        $this->actingAs($user)
            ->post(route('stations.switch', $second))
            ->assertRedirect(route('dashboard'))
            ->assertInertiaFlash('toast.type', 'success');
        $this->assertSame($second->id, $user->fresh()->current_station_id);

        $this->actingAs($user)->post(route('stations.switch', $foreign))->assertForbidden();
        $this->assertSame($second->id, $user->fresh()->current_station_id);
    }

    public function test_cross_station_locations_and_categories_are_hidden(): void
    {
        $manager = $this->createStationMember(role: 'technician');
        $foreignStation = $this->createStation();
        $foreignLocation = Location::factory()->for($foreignStation)->create();
        $foreignCategory = EquipmentCategory::factory()->for($foreignStation)->create();

        $this->actingAs($manager)
            ->put(route('locations.update', $foreignLocation), ['name' => 'Piraté', 'type' => 'storage'])
            ->assertNotFound();
        $this->put(route('equipment-categories.update', $foreignCategory), ['name' => 'Piraté'])->assertNotFound();

        $this->assertNotSame('Piraté', $foreignLocation->fresh()->name);
        $this->assertNotSame('Piraté', $foreignCategory->fresh()->name);
    }

    public function test_foreign_station_invitations_cannot_be_revoked(): void
    {
        $manager = $this->createStationMember(role: 'technician');
        $foreignInvitation = StationInvitation::factory()->create();

        $this->actingAs($manager)
            ->delete(route('station.invitations.destroy', $foreignInvitation))
            ->assertNotFound();

        $this->assertNull($foreignInvitation->fresh()->revoked_at);
    }

    public function test_the_last_manager_cannot_be_removed_or_demoted(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');

        $this->actingAs($owner)->patch(route('station.members.update', $owner), [
            'role' => 'member',
            'can_auto_approve' => false,
            'can_self_service' => false,
        ])->assertSessionHasErrors(['role' => 'Une station doit conserver au moins un responsable actif.']);

        $this->actingAs($owner)
            ->delete(route('station.members.destroy', $owner))
            ->assertSessionHasErrors(['member' => 'Le dernier responsable actif de la station ne peut pas être retiré.']);

        $this->assertTrue($station->users()->whereKey($owner->id)->exists());
        $this->assertSame('manager', $owner->membershipFor($station)?->getAttribute('role'));
    }

    public function test_a_suspended_co_manager_does_not_let_the_last_active_manager_leave_or_step_down(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $suspendedOwner = $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);

        $this->actingAs($owner)->patch(route('station.members.update', $owner), [
            'role' => 'technician',
            'can_auto_approve' => false,
            'can_self_service' => false,
        ])->assertSessionHasErrors(['role' => 'Une station doit conserver au moins un responsable actif.']);

        $this->actingAs($owner)
            ->delete(route('station.members.destroy', $owner))
            ->assertSessionHasErrors(['member' => 'Le dernier responsable actif de la station ne peut pas être retiré.']);

        $this->assertSame('manager', $owner->membershipFor($station)?->getAttribute('role'));

        $this->actingAs($owner)
            ->delete(route('station.members.destroy', $suspendedOwner))
            ->assertSessionHasNoErrors();

        $this->assertFalse($suspendedOwner->belongsToStation($station));
        $this->assertTrue($owner->managesStation($station));
    }

    public function test_a_co_manager_can_be_demoted_when_another_manager_remains(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $coOwner = $this->createStationMember($station, 'manager');

        $this->actingAs($owner)->patch(route('station.members.update', $coOwner), [
            'role' => 'technician',
            'can_auto_approve' => true,
            'can_self_service' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame('technician', $coOwner->membershipFor($station)?->getAttribute('role'));
    }

    public function test_managers_manage_every_member_including_peer_managers(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $peerManager = $this->createStationMember($station, 'manager');
        $technician = $this->createStationMember($station, 'technician');
        $member = $this->createStationMember($station, 'member');
        $payload = ['role' => 'member', 'can_auto_approve' => false, 'can_self_service' => true];

        $this->actingAs($manager)
            ->patch(route('station.members.update', $member), $payload)
            ->assertRedirect()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Accès du membre mis à jour.',
            ]);
        $this->patch(route('station.members.update', $peerManager), $payload)->assertSessionHasNoErrors();
        $this->patch(route('station.members.update', $technician), [...$payload, 'role' => 'manager'])->assertSessionHasNoErrors();

        $this->assertEquals(1, $member->membershipFor($station)?->getAttribute('can_self_service'));
        $this->assertSame('member', $peerManager->membershipFor($station)?->getAttribute('role'));
        $this->assertSame('manager', $technician->membershipFor($station)?->getAttribute('role'));

        $this->get(route('station.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('stations/Settings')
                ->where('canManageMembers', true)
                ->where('canUpdateStation', true)
                ->where('members', fn ($members): bool => collect($members)->every(fn (array $row): bool => $row['can_manage'] === true)));
    }

    public function test_technicians_cannot_manage_members_or_station_settings(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $technician = $this->createStationMember($station, 'technician');
        $member = $this->createStationMember($station, 'member');
        $payload = ['role' => 'member', 'can_auto_approve' => false, 'can_self_service' => true];

        $this->actingAs($technician)->get(route('station.edit'))->assertForbidden();
        $this->patch(route('station.members.update', $member), $payload)->assertForbidden();
        $this->patch(route('station.members.update', $manager), $payload)->assertForbidden();
        $this->delete(route('station.members.destroy', $member))->assertForbidden();
        $this->patch(route('station.update'), ['name' => 'Renommée', 'timezone' => 'Europe/Paris', 'self_return_requires_inspection' => '1'])->assertForbidden();

        $this->assertSame('manager', $manager->membershipFor($station)?->getAttribute('role'));
        $this->assertNotSame('Renommée', $station->fresh()->name);
    }

    public function test_managers_can_promote_members_to_technician_but_not_to_an_unknown_role(): void
    {
        $station = $this->createStation();
        $manager = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station, 'member');

        $this->actingAs($manager)->patch(route('station.members.update', $member), [
            'role' => 'owner',
            'can_auto_approve' => false,
            'can_self_service' => false,
        ])->assertSessionHasErrors('role');

        $this->assertSame('member', $member->membershipFor($station)?->getAttribute('role'));

        $this->patch(route('station.members.update', $member), [
            'role' => 'technician',
            'can_auto_approve' => false,
            'can_self_service' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame('technician', $member->membershipFor($station)?->getAttribute('role'));
    }

    public function test_updating_a_user_from_another_station_is_not_found(): void
    {
        $owner = $this->createStationMember(role: 'manager');
        $stranger = $this->createStationMember();

        $this->actingAs($owner)->patch(route('station.members.update', $stranger), [
            'role' => 'member',
            'can_auto_approve' => false,
            'can_self_service' => false,
        ])->assertNotFound();
        $this->delete(route('station.members.destroy', $stranger))->assertNotFound();
    }

    #[DataProvider('activeReservationStatuses')]
    public function test_members_responsible_for_open_reservations_cannot_be_removed(string $status): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $borrower = $this->createStationMember($station, 'member');
        Reservation::factory()->for($station)->create([
            'requested_by_id' => $owner->id,
            'responsible_user_id' => $borrower->id,
            'status' => $status,
        ]);

        $this->actingAs($owner)
            ->delete(route('station.members.destroy', $borrower))
            ->assertSessionHasErrors(['member' => 'Annulez ou réglez d’abord les réservations et gardes de matériel actives de ce membre.']);

        $this->assertTrue($borrower->belongsToStation($station));
    }

    public function test_closed_reservations_and_reservations_of_other_stations_do_not_block_removal(): void
    {
        $station = $this->createStation();
        $otherStation = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $borrower = $this->createStationMember($station, 'member');
        $this->attachToStation($borrower, $otherStation);

        foreach (['completed', 'rejected', 'cancelled'] as $status) {
            Reservation::factory()->for($station)->create(['responsible_user_id' => $borrower->id, 'status' => $status]);
        }
        Reservation::factory()->for($otherStation)->create(['responsible_user_id' => $borrower->id, 'status' => 'approved']);

        $this->actingAs($owner)
            ->delete(route('station.members.destroy', $borrower))
            ->assertSessionHasNoErrors();

        $this->assertFalse($borrower->belongsToStation($station));
        $this->assertTrue($borrower->belongsToStation($otherStation));
    }

    public function test_removed_members_lose_access_and_fall_back_to_another_station(): void
    {
        $station = $this->createStation();
        $otherStation = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $member = $this->createStationMember($station, 'member');
        $this->attachToStation($member, $otherStation);

        $this->actingAs($owner)
            ->delete(route('station.members.destroy', $member))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Membre retiré de la station.');

        $this->assertFalse($member->belongsToStation($station));
        $this->assertSame($otherStation->id, $member->fresh()->current_station_id);
    }

    public function test_station_settings_expose_and_accept_every_supported_location_type(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $locationTypes = collect(LocationType::cases())->map(fn (LocationType $type): array => [
            'value' => $type->value,
            'label' => $type->label(),
        ])->all();

        $this->actingAs($owner)->get(route('station.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('stations/Settings')
                ->where('canUpdateStation', true));

        $this->get(route('locations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('stations/Locations')
                ->where('locationTypes', $locationTypes));

        foreach (LocationType::cases() as $type) {
            $this->post(route('locations.store'), [
                'name' => "{$type->label()} location",
                'type' => $type->value,
                'is_active' => true,
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame(
            collect(LocationType::cases())->pluck('value')->sort()->values()->all(),
            $station->locations()->get()->map(fn (Location $location): string => $location->type->value)->sort()->values()->all(),
        );
    }

    public function test_managers_can_update_station_settings_and_technicians_cannot(): void
    {
        $station = $this->createStation(['self_return_requires_inspection' => true]);
        $owner = $this->createStationMember($station, 'manager');
        $manager = $this->createStationMember($station, 'technician');
        $payload = ['name' => 'Studio renommé', 'timezone' => 'Europe/Paris', 'self_return_requires_inspection' => '0'];

        $this->actingAs($manager)->patch(route('station.update'), $payload)->assertForbidden();

        $this->actingAs($owner)
            ->patch(route('station.update'), $payload)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Paramètres de la station mis à jour.');

        $station->refresh();
        $this->assertSame('Studio renommé', $station->name);
        $this->assertSame('Europe/Paris', $station->timezone);
        $this->assertFalse($station->self_return_requires_inspection);

        $this->patch(route('station.update'), ['name' => '', 'timezone' => 'Mars/Olympus', 'self_return_requires_inspection' => '1'])
            ->assertSessionHasErrors([
                'name' => 'Le champ nom est obligatoire.',
                'timezone' => 'La valeur sélectionnée pour fuseau horaire est invalide.',
            ]);
    }

    public function test_the_timezone_list_is_provided_by_the_server_to_managers(): void
    {
        $station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $manager = $this->createStationMember($station, 'manager');

        $this->actingAs($manager)->get(route('station.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canUpdateStation', true)
            ->where('station.timezone', 'Europe/Zurich')
            ->where('timezones', timezone_identifiers_list()));

        $this->assertContains('Europe/Zurich', timezone_identifiers_list());
    }

    public function test_members_cannot_open_station_management(): void
    {
        $member = $this->createStationMember(role: 'member');

        $this->actingAs($member)->get(route('station.edit'))->assertForbidden();
        $this->post(route('station.invitations.store'), ['email' => 'crew@example.com', 'role' => 'member'])->assertForbidden();
    }

    public function test_managers_without_the_station_permission_cannot_open_station_settings(): void
    {
        $manager = $this->createStationMember(role: 'technician');
        $this->revokeMaterialPermission($manager, 'stations.manage');

        $this->actingAs($manager)->get(route('station.edit'))->assertForbidden();
    }

    public function test_account_deletion_is_blocked_for_station_managers_and_unresolved_borrowers(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager', userAttributes: ['password' => 'password']);
        $borrower = $this->createStationMember($station, 'member', userAttributes: ['password' => 'password']);

        $this->actingAs($owner)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'Vous êtes le seul responsable actif de la station « Studio Lausanne » : nommez un autre responsable dans les paramètres de la station (ou demandez à un administrateur de le faire dans Administration → Stations) avant de supprimer votre compte.']);

        Reservation::factory()->for($station)->create([
            'requested_by_id' => $owner->id,
            'responsible_user_id' => $borrower->id,
            'status' => 'checked_out',
        ]);

        $this->actingAs($borrower)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'Annulez ou réglez d’abord vos réservations et gardes de matériel actives avant de supprimer votre compte.']);

        $this->assertModelExists($owner);
        $this->assertModelExists($borrower);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function activeReservationStatuses(): array
    {
        return [
            'draft' => ['draft'],
            'requested' => ['requested'],
            'approved' => ['approved'],
            'checked out' => ['checked_out'],
            'return pending' => ['return_pending'],
        ];
    }

    #[DataProvider('activeReservationStatuses')]
    public function test_account_deletion_is_blocked_by_every_active_reservation_status(string $status): void
    {
        $station = $this->createStation();
        $borrower = $this->createStationMember($station, 'member', userAttributes: ['password' => 'password']);
        Reservation::factory()->for($station)->create(['responsible_user_id' => $borrower->id, 'status' => $status]);

        $this->actingAs($borrower)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasErrors('password');

        $this->assertModelExists($borrower);
    }

    public function test_administrators_cannot_delete_the_only_manager_of_a_shared_station(): void
    {
        $administrator = User::factory()->create();
        $administrator->givePermissionTo(Permission::findOrCreate(UserPolicy::DELETE, 'web'));
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);
        $this->createStationMember($station, 'technician');

        $this->actingAs($administrator)
            ->delete(route('users.destroy', $owner))
            ->assertSessionHasErrors(['user' => 'Ce compte est le seul responsable actif de la station « Studio Lausanne » : un autre responsable doit d’abord être nommé, dans les paramètres de la station ou par un administrateur dans Administration → Stations.']);

        $this->assertModelExists($owner);
    }

    public function test_account_deletion_anonymizes_historical_reservation_responsibility(): void
    {
        $station = $this->createStation();
        $requester = $this->createStationMember($station, 'technician');
        $borrower = $this->createStationMember($station, 'member', userAttributes: ['password' => 'password']);
        $reservation = Reservation::factory()->for($station)->create([
            'requested_by_id' => $requester->id,
            'responsible_user_id' => $borrower->id,
            'status' => 'completed',
        ]);
        $originalUpdatedAt = $reservation->fresh()->updated_at;
        $this->travel(1)->hour();

        $this->actingAs($borrower)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertNull($borrower->fresh());
        $this->assertNull($reservation->fresh()->responsible_user_id);
        $this->assertSame($requester->id, $reservation->fresh()->requested_by_id);
        $this->assertTrue($originalUpdatedAt->equalTo($reservation->fresh()->updated_at));
    }
}
