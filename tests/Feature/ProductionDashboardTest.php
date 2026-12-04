<?php

namespace Tests\Feature;

use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ProductionPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ProductionDashboardTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->member = $this->createStationMember($this->station, userAttributes: ['name' => 'Bruno Emprunteur']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_managers_see_every_current_and_upcoming_production_of_the_next_seven_days(): void
    {
        $current = $this->production('En cours', '2026-12-08', '2026-12-11', ['code' => 'LIVE-1', 'client' => 'RTS', 'location_name' => 'Studio 4', 'lead_user_id' => $this->member->id]);
        $upcoming = $this->production('Bientôt', '2026-12-17', '2026-12-18');
        $startsToday = $this->production('Aujourd’hui', '2026-12-10', '2026-12-10');
        $this->production('Trop loin', '2026-12-18', '2026-12-19');
        $this->production('Terminée hier', '2026-12-01', '2026-12-09');
        Production::factory()->for($this->station)->wrapped()->create(['starts_on' => '2026-12-09', 'ends_on' => '2026-12-12']);
        Production::factory()->for($this->station)->cancelled()->create(['starts_on' => '2026-12-09', 'ends_on' => '2026-12-12']);
        Production::factory()->for($this->station)->archived()->create(['starts_on' => '2026-12-09', 'ends_on' => '2026-12-12']);
        Production::factory()->for($this->createStation())->create(['starts_on' => '2026-12-09', 'ends_on' => '2026-12-12']);
        Reservation::factory()->for($this->station)->approved()->count(2)->create(['production_id' => $current->id]);
        Reservation::factory()->for($this->station)->create(['production_id' => $current->id, 'status' => 'cancelled']);

        $this->actingAs($this->manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('auth.can.viewProductions', true)
                ->has('productionsAgenda', 3)
                ->where('productionsAgenda.0', [
                    'id' => $current->id,
                    'code' => 'LIVE-1',
                    'name' => 'En cours',
                    'client' => 'RTS',
                    'status' => 'planned',
                    'phase' => 'current',
                    'starts_on' => '2026-12-08',
                    'ends_on' => '2026-12-11',
                    'location_name' => 'Studio 4',
                    'lead_user' => ['id' => $this->member->id, 'name' => 'Bruno Emprunteur'],
                    'reservations_count' => 2,
                ])
                ->where('productionsAgenda.1.id', $startsToday->id)
                ->where('productionsAgenda.1.phase', 'current')
                ->where('productionsAgenda.2.id', $upcoming->id)
                ->where('productionsAgenda.2.phase', 'upcoming')
                ->where('productionsAgenda.2.lead_user', null));
    }

    public function test_members_only_see_the_productions_they_created_lead_or_crew(): void
    {
        $created = $this->production('A — créée', '2026-12-10', '2026-12-10', ['created_by_id' => $this->member->id]);
        $led = $this->production('B — dirigée', '2026-12-11', '2026-12-11', ['lead_user_id' => $this->member->id]);
        $crewed = $this->production('C — en équipe', '2026-12-12', '2026-12-12');
        $crewed->crew()->attach($this->member->id, ['role_label' => 'Son']);
        $this->production('D — sans moi', '2026-12-12', '2026-12-12');
        $this->production('E — trop loin', '2026-12-20', '2026-12-21', ['lead_user_id' => $this->member->id]);

        $this->actingAs($this->member)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('productionsAgenda', fn ($productions): bool => collect($productions)->pluck('id')->all() === [$created->id, $led->id, $crewed->id]));

        $this->revokeMaterialPermission($this->member, ProductionPolicy::VIEW);

        $this->actingAs($this->member)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.can.viewProductions', false)
                ->where('productionsAgenda', []));
    }

    public function test_the_window_follows_the_station_timezone_and_the_block_is_capped(): void
    {
        // 23:30 UTC on the 10th is already the 11th in Zurich: a production that ended on the 10th is over.
        Carbon::setTestNow('2026-12-10 23:30:00');
        $this->production('Terminée le 10', '2026-12-09', '2026-12-10');
        $this->production('Dans huit jours à Zurich', '2026-12-18', '2026-12-18');

        $this->actingAs($this->manager)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('productionsAgenda', 1)
                ->where('productionsAgenda.0.name', 'Dans huit jours à Zurich')
                ->where('productionsAgenda.0.phase', 'upcoming'));

        Production::factory()->for($this->station)->count(9)->create(['starts_on' => '2026-12-12', 'ends_on' => '2026-12-12']);

        $this->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->has('productionsAgenda', 8));
    }

    public function test_a_user_without_station_gets_an_empty_block(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('productionsAgenda', []));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function production(string $name, string $startsOn, string $endsOn, array $attributes = []): Production
    {
        return Production::factory()->for($this->station)->create([
            'name' => $name,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'lead_user_id' => null,
            ...$attributes,
        ]);
    }
}
