<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\DemoStationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * The members added by the demo station seeder (test@example.com is shared with the template sample users).
     *
     * @var array<string, string>
     */
    private const DEMO_STATION_USERS = [
        'sophie.keller@example.com' => 'Sophie Keller',
        'marco.rossi@example.com' => 'Marco Rossi',
        'nadia.benali@example.com' => 'Nadia Benali',
        'pierre.dubois@example.com' => 'Pierre Dubois',
        'lea.meier@example.com' => 'Lea Meier',
        'jonas.frei@example.com' => 'Jonas Frei',
        'maya.fernandes@example.com' => 'Maya Fernandes',
        'david.nguyen@example.com' => 'David Nguyen',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
    }

    public function test_it_creates_sample_users_with_known_credentials(): void
    {
        $this->seed();

        $expectedUsers = [
            'test@example.com' => 'Utilisateur test',
            'alice@example.com' => 'Alice',
            'bob@example.com' => 'Bob',
            'charlie@example.com' => 'Charlie',
            'diana@example.com' => 'Diana',
            'ethan@example.com' => 'Ethan',
        ];

        $seededUsers = User::query()->get()->keyBy('email');

        foreach (array_keys($expectedUsers) as $email) {
            $this->assertTrue($seededUsers->has($email), "Template sample user {$email} is seeded");
        }

        $this->assertCount(count($expectedUsers) + count(self::DEMO_STATION_USERS), $seededUsers);

        foreach ([...$expectedUsers, ...self::DEMO_STATION_USERS] as $email => $name) {
            $seededUser = $seededUsers->get($email);

            $this->assertInstanceOf(User::class, $seededUser);
            $this->assertSame($name, $seededUser->name);
            $this->assertFileExists(public_path($seededUser->avatar));
            $this->assertNotNull($seededUser->email_verified_at);
            $this->assertTrue(Hash::check('password', $seededUser->password));
            $this->assertNull($seededUser->two_factor_confirmed_at);
        }
    }

    public function test_it_seeds_the_demo_station_owned_by_the_sample_administrator(): void
    {
        $this->seed();

        $station = Station::query()->where('slug', DemoStationSeeder::STATION_SLUG)->sole();
        $administrator = User::query()->where('email', 'test@example.com')->sole();

        $this->assertSame('Télévision Démo Kizai', $station->name);
        $this->assertSame(9, $station->users()->count());
        $this->assertSame(145, $station->equipmentItems()->count());
        $this->assertSame($station->id, $administrator->current_station_id);
        $this->assertTrue($administrator->managesStation($station));
        $this->assertTrue($administrator->hasRole('Administrator'));
        $this->assertTrue($administrator->hasRole((string) config('stations.team_role')));
    }

    public function test_it_creates_sample_pages(): void
    {
        $this->seed();

        $seededPages = Page::query()->get()->keyBy('slug');

        $this->assertCount(4, $seededPages);
        foreach ($seededPages as $page) {
            $image = $page->attachments()->sole();
            $this->assertSame($page->slug.'.webp', $image->original_name);
            $this->assertSame($page->is_published ? 'public' : 'private', $image->visibility);
            Storage::disk('media')->assertExists([$image->path, $image->thumbnail_path]);
        }
        $this->assertTrue($seededPages->get('a-propos')->is_published);
        $this->assertNotNull($seededPages->get('a-propos')->published_at);
        $this->assertFalse($seededPages->get('services')->is_published);
        $this->assertNull($seededPages->get('services')->published_at);
    }

    public function test_it_grants_user_and_role_management_to_the_sample_administrator(): void
    {
        $this->seed();

        $administrator = User::query()->where('email', 'test@example.com')->sole();

        $this->assertTrue($administrator->hasRole('Administrator'));
        $this->assertTrue($administrator->can('users.view'));
        $this->assertTrue($administrator->can('users.create'));
        $this->assertTrue($administrator->can('users.update'));
        $this->assertTrue($administrator->can('users.delete'));
        $this->assertTrue($administrator->can('roles.view'));
        $this->assertTrue($administrator->can('roles.create'));
        $this->assertTrue($administrator->can('roles.update'));
        $this->assertTrue($administrator->can('roles.delete'));
    }
}
