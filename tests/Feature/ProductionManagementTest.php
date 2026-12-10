<?php

namespace Tests\Feature;

use App\Actions\Navigation\BuildMaterialNavigation;
use App\Actions\Productions\SaveProduction;
use App\Enums\ProductionStatus;
use App\Enums\ReservationStatus;
use App\Models\LedgerEntry;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ProductionPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ProductionManagementTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $creator;

    private User $lead;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpStationPermissions();
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->creator = $this->createStationMember($this->station, userAttributes: ['name' => 'Camille Créatrice']);
        $this->lead = $this->createStationMember($this->station, userAttributes: ['name' => 'Léa Cheffe']);
        $this->member = $this->createStationMember($this->station, userAttributes: ['name' => 'Marc Membre']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_productions_use_ulids_and_appear_in_the_navigation(): void
    {
        $production = Production::factory()->for($this->station)->create();

        $this->assertTrue(Str::isUlid($production->id));
        $this->actingAs($this->member)->get('/productions/1')->assertNotFound();

        $navigation = app(BuildMaterialNavigation::class)->handle($this->member);
        $item = collect($navigation)->firstWhere('key', 'productions');

        $this->assertSame(['key' => 'productions', 'title' => 'Productions', 'href' => '/productions', 'icon' => 'clapperboard', 'group' => 'workspace'], $item);
    }

    public function test_any_member_creates_a_production_with_a_lead_and_a_crew(): void
    {
        $this->actingAs($this->creator)
            ->get(route('productions.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('productions/Form')
                ->has('members', 4)
                ->where('statuses.0', ['value' => 'planned', 'label' => 'Planifiée'])
                ->missing('production'));

        $this->post(route('productions.store'), $this->payload([
            'code' => ' MATCH-12 ',
            'lead_user_id' => $this->lead->id,
            'crew' => [
                ['user_id' => $this->member->id, 'role_label' => 'Cadreur'],
                ['user_id' => $this->lead->id, 'role_label' => ''],
            ],
        ]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Production créée.']);

        $production = Production::query()->sole();

        $this->assertSame($this->station->id, $production->station_id);
        $this->assertSame($this->creator->id, $production->created_by_id);
        $this->assertSame($this->lead->id, $production->lead_user_id);
        $this->assertSame('MATCH-12', $production->code);
        $this->assertSame('Match de samedi', $production->name);
        $this->assertSame(ProductionStatus::Confirmed, $production->status);
        $this->assertSame('2026-12-12', $production->starts_on->toDateString());
        $this->assertSame('2026-12-13', $production->ends_on->toDateString());
        $this->assertSame('Stade de Genève', $production->location_name);
        $this->assertSame(
            [$this->lead->id => null, $this->member->id => 'Cadreur'],
            $production->crew()->orderBy('users.id')->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->pivot->role_label])->all(),
        );
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_production_validation_refuses_bad_dates_duplicate_codes_and_people_outside_the_station(): void
    {
        Production::factory()->for($this->station)->create(['code' => 'DOUBLON']);
        Production::factory()->for($this->createStation())->create(['code' => 'AILLEURS']);
        $outsider = $this->createStationMember($this->createStation());

        $this->actingAs($this->creator)
            ->post(route('productions.store'), $this->payload([
                'name' => '',
                'code' => 'DOUBLON',
                'status' => 'inconnu',
                'starts_on' => '2026-12-12',
                'ends_on' => '2026-12-11',
                'lead_user_id' => $outsider->id,
                'crew' => [
                    ['user_id' => $outsider->id, 'role_label' => 'Cadreur'],
                    ['user_id' => $this->member->id, 'role_label' => str_repeat('a', 81)],
                    ['user_id' => $this->member->id],
                ],
            ]))
            ->assertSessionHasErrors([
                'name',
                'status',
                'code' => 'Ce code est déjà utilisé par une autre production de la station.',
                'ends_on' => 'La production ne peut pas se terminer avant son début.',
                'lead_user_id' => 'La personne responsable de la production doit être membre de la station.',
                'crew.0.user_id' => 'Chaque membre de l’équipe doit être membre de la station.',
                'crew.1.role_label',
                'crew.2.user_id' => 'Une même personne ne peut figurer qu’une fois dans l’équipe.',
            ]);

        $this->assertSame(2, Production::query()->count());

        $this->post(route('productions.store'), $this->payload(['code' => 'AILLEURS', 'ends_on' => '2026-12-12']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Production::query()->where('code', 'AILLEURS')->count());
    }

    public function test_the_action_itself_enforces_station_membership_dates_and_unique_codes(): void
    {
        Production::factory()->for($this->station)->create(['code' => 'DOUBLON']);
        $outsider = User::factory()->create();
        $save = app(SaveProduction::class);
        $data = [
            'code' => null, 'name' => 'Direct', 'client' => null, 'status' => 'planned',
            'starts_on' => '2026-12-12', 'ends_on' => '2026-12-12', 'location_name' => null,
            'location_address' => null, 'lead_user_id' => null, 'notes' => null, 'crew' => [],
        ];

        foreach ([
            'lead_user_id' => ['lead_user_id' => $outsider->id],
            'crew' => ['crew' => [['user_id' => $outsider->id, 'role_label' => null]]],
            'ends_on' => ['ends_on' => '2026-12-11'],
            'code' => ['code' => 'DOUBLON'],
        ] as $key => $overrides) {
            try {
                $save->handle($this->station, $this->creator, [...$data, ...$overrides]);
                $this->fail("No validation error for {$key}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($key, $exception->errors());
            }
        }

        $this->assertSame(1, Production::query()->count());
    }

    public function test_the_creator_the_lead_and_managers_edit_a_production_but_other_members_do_not(): void
    {
        $production = Production::factory()->for($this->station)->create([
            'created_by_id' => $this->creator->id,
            'lead_user_id' => $this->lead->id,
            'code' => 'EDIT-1',
        ]);
        $production->crew()->attach($this->member->id, ['role_label' => 'Ingénieur du son']);

        $this->actingAs($this->member)->get(route('productions.edit', $production))->assertForbidden();
        $this->actingAs($this->member)->put(route('productions.update', $production), $this->payload())->assertForbidden();
        $this->actingAs($this->member)->delete(route('productions.destroy', $production))->assertForbidden();

        $this->actingAs($this->lead)
            ->get(route('productions.edit', $production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('productions/Form')
                ->where('production.id', $production->id)
                ->where('production.code', 'EDIT-1')
                ->where('production.lead_user_id', $this->lead->id)
                ->where('production.crew', [['user_id' => $this->member->id, 'role_label' => 'Ingénieur du son']]));

        foreach ([$this->creator, $this->lead, $this->manager] as $index => $editor) {
            $this->actingAs($editor)
                ->put(route('productions.update', $production), $this->payload([
                    'code' => 'EDIT-1',
                    'name' => "Version {$index}",
                    'lead_user_id' => $this->lead->id,
                    'crew' => [],
                ]))
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('productions.show', $production))
                ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Production mise à jour.']);

            $this->assertSame("Version {$index}", $production->fresh()?->name);
        }

        $this->assertSame($this->creator->id, $production->fresh()?->created_by_id);
        $this->assertSame(0, $production->crew()->count());
    }

    public function test_productions_of_another_station_are_not_found(): void
    {
        $foreign = Production::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager);
        $this->get(route('productions.show', $foreign))->assertNotFound();
        $this->get(route('productions.edit', $foreign))->assertNotFound();
        $this->put(route('productions.update', $foreign), $this->payload())->assertNotFound();
        $this->delete(route('productions.destroy', $foreign))->assertNotFound();
        $this->post(route('productions.restore', $foreign))->assertNotFound();
        $this->get(route('productions.manifest', $foreign))->assertNotFound();
        $this->get(route('productions.manifest.pdf', $foreign))->assertNotFound();
    }

    public function test_productions_need_their_permissions(): void
    {
        $production = Production::factory()->for($this->station)->create(['created_by_id' => $this->creator->id]);

        $this->revokeMaterialPermission($this->creator, ProductionPolicy::MANAGE);
        $this->actingAs($this->creator)->get(route('productions.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canCreate', false));
        $this->get(route('productions.create'))->assertForbidden();
        $this->post(route('productions.store'), $this->payload())->assertForbidden();
        $this->put(route('productions.update', $production), $this->payload())->assertForbidden();

        $this->revokeMaterialPermission($this->member, ProductionPolicy::VIEW);
        $this->actingAs($this->member)->get(route('productions.index'))->assertForbidden();
        $this->get(route('productions.show', $production))->assertForbidden();
        $this->get(route('productions.manifest', $production))->assertForbidden();
        $this->get(route('productions.manifest.pdf', $production))->assertForbidden();

        auth()->logout();
        $this->get(route('productions.index'))->assertRedirect(route('login'));
    }

    public function test_archived_productions_are_read_only_until_restored(): void
    {
        $production = Production::factory()->for($this->station)->create(['created_by_id' => $this->creator->id, 'name' => 'À archiver']);
        $open = Reservation::factory()->for($this->station)->approved()->create(['production_id' => $production->id]);

        $this->actingAs($this->creator)
            ->delete(route('productions.destroy', $production))
            ->assertSessionHasErrors(['production' => 'Cette production a encore des réservations en cours : terminez-les ou annulez-les avant de l’archiver.']);
        $this->assertNull($production->fresh()?->archived_at);

        $open->update(['status' => 'completed']);

        $this->delete(route('productions.destroy', $production))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('productions.show', $production))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Production archivée.']);
        $this->assertNotNull($production->fresh()?->archived_at);

        $this->get(route('productions.show', $production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('production.phase', 'archived')
                ->where('permissions.update', false)
                ->where('permissions.archive', false)
                ->where('permissions.restore', true)
                ->where('permissions.createReservation', false));
        $this->get(route('productions.edit', $production))->assertRedirect(route('productions.show', $production));
        $this->put(route('productions.update', $production), $this->payload(['name' => 'Modifiée']))
            ->assertSessionHasErrors(['production' => 'Cette production est archivée : restaurez-la avant de la modifier.']);
        $this->assertSame('À archiver', $production->fresh()?->name);

        $this->actingAs($this->member)->post(route('productions.restore', $production))->assertForbidden();

        $this->actingAs($this->creator)
            ->post(route('productions.restore', $production))
            ->assertRedirect(route('productions.show', $production))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Production restaurée.']);
        $this->assertNull($production->fresh()?->archived_at);

        $this->put(route('productions.update', $production), $this->payload(['name' => 'Modifiée']))->assertSessionHasNoErrors();
        $this->assertSame('Modifiée', $production->fresh()?->name);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_a_production_with_open_reservations_cannot_be_cancelled(): void
    {
        $production = Production::factory()->for($this->station)->confirmed()->create(['created_by_id' => $this->creator->id, 'name' => 'Match annulé']);
        $open = Reservation::factory()->for($this->station)->approved()->create(['production_id' => $production->id]);
        Reservation::factory()->for($this->station)->draft()->create(['production_id' => $production->id]);
        Reservation::factory()->for($this->station)->create(['production_id' => $production->id, 'status' => 'completed']);

        $this->actingAs($this->creator)
            ->put(route('productions.update', $production), $this->payload(['name' => 'Match annulé', 'status' => 'cancelled']))
            ->assertSessionHasErrors(['status' => 'Cette production a encore des réservations en cours : terminez-les ou annulez-les avant d’annuler la production.']);
        $this->assertSame(ProductionStatus::Confirmed, $production->fresh()?->status);
        $this->assertSame(ReservationStatus::Approved, $open->fresh()?->status);

        // Other changes stay possible while reservations are open, wrapping up included.
        $this->put(route('productions.update', $production), $this->payload(['name' => 'Match reporté', 'status' => 'wrapped']))
            ->assertSessionHasNoErrors();
        $this->assertSame(ProductionStatus::Wrapped, $production->fresh()?->status);

        // Drafts and closed reservations do not hold the production back.
        $open->update(['status' => 'cancelled']);

        $this->put(route('productions.update', $production), $this->payload(['name' => 'Match annulé', 'status' => 'cancelled']))
            ->assertSessionHasNoErrors();
        $this->assertSame(ProductionStatus::Cancelled, $production->fresh()?->status);

        // A production already cancelled can still be edited.
        $open->update(['status' => 'approved']);

        $this->put(route('productions.update', $production), $this->payload(['name' => 'Match annulé (pluie)', 'status' => 'cancelled']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Match annulé (pluie)', $production->fresh()?->name);
    }

    public function test_the_list_filters_by_period_and_search_and_is_paginated(): void
    {
        $upcoming = Production::factory()->for($this->station)->create(['name' => 'Gala de Noël', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21', 'lead_user_id' => $this->lead->id]);
        $current = Production::factory()->for($this->station)->confirmed()->create(['name' => 'Journal du soir', 'code' => 'JDS', 'starts_on' => '2026-12-09', 'ends_on' => '2026-12-10']);
        $past = Production::factory()->for($this->station)->create(['name' => 'Tournage passé', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-09']);
        $cancelled = Production::factory()->for($this->station)->cancelled()->create(['name' => 'Annulée', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21']);
        $archived = Production::factory()->for($this->station)->archived()->create(['name' => 'Vieille émission', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21']);
        Production::factory()->for($this->createStation())->create(['name' => 'Autre station', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-10']);
        Reservation::factory()->for($this->station)->approved()->create(['production_id' => $current->id]);
        Reservation::factory()->for($this->station)->create(['production_id' => $current->id, 'status' => 'cancelled']);

        $ids = fn (string $period, array $query = []): array => array_column($this->actingAs($this->member)
            ->get(route('productions.index', ['period' => $period, ...$query]))
            ->assertOk()
            ->inertiaProps('productions.data'), 'id');

        $this->assertSame([$current->id, $upcoming->id], $ids('open'));
        $this->assertSame([$current->id, $upcoming->id], $ids('n-importe-quoi'));
        $this->assertSame([$upcoming->id], $ids('upcoming'));
        $this->assertSame([$current->id], $ids('current'));
        $this->assertEqualsCanonicalizing([$past->id, $cancelled->id], $ids('finished'));
        $this->assertSame([$archived->id], $ids('archived'));
        $this->assertSame([$current->id], $ids('open', ['search' => 'jds']));
        $this->assertSame([], $ids('open', ['search' => 'Autre station']));

        $this->get(route('productions.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('productions/Index')
                ->where('filters', ['period' => 'open', 'search' => null])
                ->where('counts', ['open' => 2, 'upcoming' => 1, 'current' => 1, 'finished' => 2, 'archived' => 1])
                ->where('canCreate', true)
                ->where('productions.data.0.phase', 'current')
                ->where('productions.data.0.reservations_count', 1)
                ->where('productions.data.1.phase', 'upcoming')
                ->where('productions.data.1.lead_user.name', 'Léa Cheffe')
                ->where('productions.total', 2));

        Production::factory()->for($this->station)->count(24)->create(['starts_on' => '2026-12-25', 'ends_on' => '2026-12-26']);

        $this->get(route('productions.index', ['period' => 'upcoming']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('productions.data', 24)
                ->where('productions.last_page', 2)
                ->where('productions.next_page_url', fn (string $url): bool => str_contains($url, 'period=upcoming')));
    }

    public function test_the_period_follows_the_station_timezone(): void
    {
        $production = Production::factory()->for($this->station)->create(['starts_on' => '2026-12-11', 'ends_on' => '2026-12-11']);

        Carbon::setTestNow('2026-12-10 23:30:00');

        $this->actingAs($this->member)
            ->get(route('productions.index', ['period' => 'current']))
            ->assertInertia(fn (Assert $page) => $page->where('productions.data.0.id', $production->id));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'code' => '',
            'name' => 'Match de samedi',
            'client' => 'Sport régional',
            'status' => 'confirmed',
            'starts_on' => '2026-12-12',
            'ends_on' => '2026-12-13',
            'location_name' => 'Stade de Genève',
            'location_address' => 'Route des Jeunes 16',
            'lead_user_id' => '',
            'notes' => 'Accès par la porte C.',
            'crew' => [],
            ...$overrides,
        ];
    }
}
