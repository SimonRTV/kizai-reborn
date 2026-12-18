<?php

namespace Tests\Feature;

use App\Actions\Users\DeleteUser;
use App\Actions\Users\DisableUser;
use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class StationManagerContinuityTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private const DISABLE_MESSAGE = 'Ce compte est le seul responsable actif de la station « Studio Lausanne » : un autre responsable doit d’abord être nommé, dans les paramètres de la station ou par un administrateur dans Administration → Stations.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    private function administrator(): User
    {
        $administrator = User::factory()->create();
        $administrator->givePermissionTo([
            Permission::findOrCreate(UserPolicy::SUSPEND, 'web'),
            Permission::findOrCreate(UserPolicy::DELETE, 'web'),
        ]);

        return $administrator;
    }

    public function test_the_only_manager_of_a_station_with_other_members_cannot_be_suspended(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'technician');

        $this->actingAs($this->administrator())
            ->post(route('users.disable', $owner))
            ->assertSessionHasErrors(['user' => self::DISABLE_MESSAGE]);

        $this->assertNull($owner->fresh()?->disabled_at);
        $this->assertDatabaseMissing('user_management_events', ['user_id' => $owner->id, 'action' => 'disabled']);
    }

    public function test_an_manager_can_be_suspended_when_another_active_manager_remains(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'manager');

        $this->actingAs($this->administrator())
            ->post(route('users.disable', $owner))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($owner->fresh()?->disabled_at);
    }

    public function test_a_suspended_co_manager_does_not_count_as_a_remaining_manager(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'manager', userAttributes: ['disabled_at' => now()]);

        try {
            app(DisableUser::class)->handle($owner);
            $this->fail('The last active owner was suspended.');
        } catch (ValidationException $exception) {
            $this->assertSame(['user' => [self::DISABLE_MESSAGE]], $exception->errors());
        }

        $this->assertNull($owner->fresh()?->disabled_at);
    }

    public function test_the_manager_of_a_station_without_other_members_can_be_suspended(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');

        $this->actingAs($this->administrator())
            ->post(route('users.disable', $owner))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($owner->fresh()?->disabled_at);
        $this->assertNull($station->fresh()?->archived_at);
    }

    public function test_archived_stations_and_plain_memberships_do_not_block_suspension(): void
    {
        $archived = $this->createStation(['archived_at' => now()]);
        $owner = $this->createStationMember($archived, 'manager');
        $this->createStationMember($archived, 'member');
        $active = $this->createStation();
        $this->createStationMember($active, 'manager');
        $this->attachToStation($owner, $active, 'technician');

        app(DisableUser::class)->handle($owner);

        $this->assertNotNull($owner->fresh()?->disabled_at);
    }

    public function test_a_co_manager_can_be_deleted_and_the_station_keeps_its_other_manager(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager', userAttributes: ['password' => 'password']);
        $coOwner = $this->createStationMember($station, 'manager');

        $this->actingAs($owner)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertModelMissing($owner);
        $this->assertTrue($coOwner->managesStation($station));
        $this->assertNull($station->fresh()?->archived_at);
    }

    public function test_deleting_the_only_member_of_a_station_archives_the_station(): void
    {
        $station = $this->createStation();
        $shared = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $this->attachToStation($owner, $shared);
        $this->createStationMember($shared, 'manager');

        $this->actingAs($this->administrator())
            ->delete(route('users.destroy', $owner))
            ->assertSessionHasNoErrors();

        $this->assertModelMissing($owner);
        $this->assertNotNull($station->fresh()?->archived_at);
        $this->assertNull($shared->fresh()?->archived_at);
        $this->assertSame(1, Station::query()->whereNull('archived_at')->count());
    }

    public function test_deleting_the_only_member_of_a_station_revokes_its_pending_invitations(): void
    {
        $station = $this->createStation();
        $owner = $this->createStationMember($station, 'manager');
        $invitation = StationInvitation::factory()->for($station)->create(['email' => 'colleague@example.com']);

        app(DeleteUser::class)->handle($owner, $this->administrator());

        $this->assertNotNull($station->fresh()?->archived_at);
        $this->assertNotNull($invitation->fresh()?->revoked_at);
    }

    public function test_the_only_manager_of_a_shared_station_cannot_be_deleted_by_the_action(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne']);
        $owner = $this->createStationMember($station, 'manager');
        $this->createStationMember($station, 'member');

        try {
            app(DeleteUser::class)->handle($owner, $this->administrator());
            $this->fail('The only owner of a shared station was deleted.');
        } catch (ValidationException $exception) {
            $this->assertSame(['user' => [self::DISABLE_MESSAGE]], $exception->errors());
        }

        $this->assertModelExists($owner);
        $this->assertNull($station->fresh()?->archived_at);
    }
}
