<?php

namespace Tests\Feature;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Productions\ExportProductionManifestCsv;
use App\Actions\Productions\ExportProductionManifestPdf;
use App\Actions\Productions\ProductionManifest;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\EquipmentItemPolicy;
use App\Policies\ProductionPolicy;
use App\Policies\ReservationPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ProductionReservationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $borrower;

    private User $crewMember;

    private User $outsider;

    private Production $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->station = $this->createStation(['timezone' => 'Europe/Zurich', 'currency' => 'CHF']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->borrower = $this->createStationMember($this->station, userAttributes: ['name' => 'Bruno Emprunteur']);
        $this->crewMember = $this->createStationMember($this->station, userAttributes: ['name' => 'Chloé Cadreuse']);
        $this->outsider = $this->createStationMember($this->station, userAttributes: ['name' => 'Olivier Autre']);
        $this->production = Production::factory()->for($this->station)->confirmed()->create([
            'created_by_id' => $this->manager->id,
            'code' => 'MATCH-12',
            'name' => 'Match de samedi',
            'starts_on' => '2026-12-12',
            'ends_on' => '2026-12-13',
            'location_name' => 'Stade de Genève',
            'location_address' => 'Route des Jeunes 16',
        ]);
        $this->production->crew()->attach($this->crewMember->id, ['role_label' => 'Cadreuse']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_reservation_is_linked_to_a_production_and_the_ledger_records_it(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment, ['production_id' => $this->production->id]))
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame($this->production->id, $reservation->production_id);
        $this->assertTrue($this->production->reservations()->whereKey($reservation->id)->exists());

        $created = LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCreated)->sole();
        $this->assertSame($this->production->id, $created->payload['production_id']);
        $this->assertSame('Match de samedi', $created->payload['production_name']);
        $this->assertArrayNotHasKey('previous_production_id', $created->payload);

        // A request without the field leaves the link untouched.
        $this->put(route('reservations.update', $reservation), $this->reservationPayload($equipment, ['title' => 'Renommée']))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->production->id, $reservation->fresh()?->production_id);

        // An empty value unlinks the production and the ledger keeps the previous one.
        $this->put(route('reservations.update', $reservation), $this->reservationPayload($equipment, ['production_id' => '']))
            ->assertSessionHasNoErrors();
        $this->assertNull($reservation->fresh()?->production_id);

        $updated = LedgerEntry::query()->where('event_type', LedgerEventType::ReservationUpdated)->latest('sequence')->firstOrFail();
        $this->assertNull($updated->payload['production_id']);
        $this->assertNull($updated->payload['production_name']);
        $this->assertSame($this->production->id, $updated->payload['previous_production_id']);
    }

    public function test_reservations_without_a_production_keep_a_plain_ledger_payload(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($this->borrower)
            ->post(route('reservations.store'), $this->reservationPayload($equipment))
            ->assertSessionHasNoErrors();

        $this->assertNull(Reservation::query()->sole()->production_id);
        $this->assertSame(['before', 'after'], array_keys(LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCreated)->sole()->payload));
    }

    public function test_only_available_productions_of_the_station_can_be_linked(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $unavailable = [
            'other station' => Production::factory()->for($this->createStation())->create()->id,
            'archived' => Production::factory()->for($this->station)->archived()->create()->id,
            'cancelled' => Production::factory()->for($this->station)->cancelled()->create()->id,
            'not a ulid' => 'match-12',
        ];

        foreach ($unavailable as $case => $productionId) {
            $this->actingAs($this->borrower)
                ->post(route('reservations.store'), $this->reservationPayload($equipment, ['production_id' => $productionId]))
                ->assertSessionHasErrors(['production_id' => 'Cette production n’est pas disponible dans cette station.'], null, 'default');
            $this->assertSame(0, Reservation::query()->count(), $case);
        }

        // A reservation keeps the production it is already linked to once that production is archived.
        $reservation = Reservation::factory()->for($this->station)->draft()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'production_id' => $unavailable['archived'],
        ]);

        $this->put(route('reservations.update', $reservation), $this->reservationPayload($equipment, ['production_id' => $unavailable['archived']]))
            ->assertSessionHasNoErrors();
        $this->assertSame($unavailable['archived'], $reservation->fresh()?->production_id);

        $this->put(route('reservations.update', $reservation), $this->reservationPayload($equipment, ['production_id' => $unavailable['cancelled']]))
            ->assertSessionHasErrors('production_id');
    }

    public function test_a_draft_linked_to_an_archived_or_cancelled_production_cannot_be_submitted(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $unavailable = [
            'archived' => Production::factory()->for($this->station)->archived()->create(),
            'cancelled' => Production::factory()->for($this->station)->cancelled()->create(),
        ];

        foreach ($unavailable as $case => $production) {
            $draft = Reservation::factory()->for($this->station)->draft()->create([
                'requested_by_id' => $this->borrower->id,
                'responsible_user_id' => $this->borrower->id,
                'production_id' => $production->id,
            ]);

            // Neither with the production sent again nor without the field.
            foreach ([['production_id' => $production->id], []] as $fields) {
                $this->actingAs($this->borrower)
                    ->put(route('reservations.update', $draft), $this->reservationPayload($equipment, [...$fields, 'submit' => true]))
                    ->assertSessionHasErrors(['production_id' => 'Cette production est archivée ou annulée : retirez-la de la réservation avant de la soumettre.']);
                $this->assertSame(ReservationStatus::Draft, $draft->fresh()?->status, $case);
                $this->assertSame($production->id, $draft->fresh()?->production_id, $case);
            }

            // Without the production, the draft is submitted.
            $this->put(route('reservations.update', $draft), $this->reservationPayload($equipment, ['production_id' => '', 'submit' => true]))
                ->assertSessionHasNoErrors();
            $this->assertSame(ReservationStatus::Requested, $draft->fresh()?->status, $case);
            $this->assertNull($draft->fresh()?->production_id, $case);
        }

        // A reservation submitted before its production was cancelled keeps it when edited.
        $requested = $this->reservation($this->borrower, 'requested', ['production_id' => $unavailable['cancelled']->id], [$equipment]);

        $this->put(route('reservations.update', $requested), $this->reservationPayload($equipment, ['production_id' => $unavailable['cancelled']->id, 'submit' => true, 'title' => 'Renommée']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renommée', $requested->fresh()?->title);
        $this->assertSame($unavailable['cancelled']->id, $requested->fresh()?->production_id);
    }

    public function test_the_booking_form_offers_productions_and_honours_the_production_query_parameter(): void
    {
        $archived = Production::factory()->for($this->station)->archived()->create(['name' => 'Archivée']);
        Production::factory()->for($this->station)->cancelled()->create();
        $foreign = Production::factory()->for($this->createStation())->create();

        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['production' => $this->production->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Form')
                ->where('defaults.production_id', $this->production->id)
                ->has('productions', 1)
                ->where('productions.0', [
                    'id' => $this->production->id,
                    'code' => 'MATCH-12',
                    'name' => 'Match de samedi',
                    'status' => 'confirmed',
                    'starts_on' => '2026-12-12',
                    'ends_on' => '2026-12-13',
                    'location_name' => 'Stade de Genève',
                    'location_address' => 'Route des Jeunes 16',
                ]));

        foreach ([$archived->id, $foreign->id, 'n-importe-quoi', [$this->production->id]] as $unavailable) {
            $this->get(route('reservations.create', ['production' => $unavailable]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('defaults.production_id', null));
        }

        $this->get(route('reservations.create'))
            ->assertInertia(fn (Assert $page) => $page->where('defaults.production_id', null));

        // Editing a reservation of an archived production still offers that production.
        $reservation = Reservation::factory()->for($this->station)->draft()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'production_id' => $archived->id,
        ]);

        $this->get(route('reservations.edit', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.production_id', $archived->id)
                ->where('productions', fn ($productions): bool => collect($productions)->pluck('id')->sort()->values()->all()
                    === collect([$archived->id, $this->production->id])->sort()->values()->all()));

        // Without the permission to see productions nothing is offered.
        $this->revokeMaterialPermission($this->borrower, ProductionPolicy::VIEW);
        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['production' => $this->production->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaults.production_id', null)
                ->where('productions', []));
    }

    public function test_booking_again_keeps_the_production(): void
    {
        $source = Reservation::factory()->for($this->station)->completed()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'production_id' => $this->production->id,
        ]);
        $source->items()->create(['equipment_item_id' => EquipmentItem::factory()->for($this->station)->create()->id]);

        $this->actingAs($this->borrower)
            ->get(route('reservations.create', ['copy' => $source->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('copySource.id', $source->id)
                ->where('defaults.production_id', $this->production->id));

        $this->production->update(['archived_at' => now()]);

        $this->get(route('reservations.create', ['copy' => $source->id]))
            ->assertInertia(fn (Assert $page) => $page->where('defaults.production_id', null));
    }

    public function test_the_planning_filters_by_production_and_shows_it_on_each_entry(): void
    {
        $other = Production::factory()->for($this->station)->create(['name' => 'Autre tournage']);
        $linked = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id, 'title' => 'Unité caméra']);
        $this->reservation($this->borrower, 'approved', ['production_id' => $other->id]);
        $this->reservation($this->borrower, 'approved');

        $this->actingAs($this->manager)
            ->get(route('reservations.index', ['view' => 'list', 'production' => $this->production->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Index')
                ->where('filters.production', $this->production->id)
                ->has('reservations.data', 1)
                ->where('reservations.data.0.id', $linked->id)
                ->where('reservations.data.0.production.name', 'Match de samedi')
                ->where('reservations.data.0.production.code', 'MATCH-12')
                ->has('productions', 2)
                ->where('reservations.next_page_url', null));

        $this->get(route('reservations.index', ['view' => 'list', 'production' => 'pas-un-ulid']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.production', null)
                ->has('reservations.data', 3));

        $this->get(route('reservations.index', ['month' => '2026-12', 'production' => $this->production->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations', 1)
                ->where('reservations.0.production.id', $this->production->id));
    }

    public function test_the_reservation_page_links_its_production_and_keeps_values_for_managers(): void
    {
        $priced = EquipmentItem::factory()->for($this->station)->create(['replacement_value_cents' => 1_250_000, 'purchase_price_cents' => 990_000, 'supplier' => 'Visuals SA']);
        $unpriced = EquipmentItem::factory()->for($this->station)->create();
        $vehicle = Vehicle::factory()->for($this->station)->create(['plate' => 'GE 123 456']);
        $reservation = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id, 'vehicle_id' => $vehicle->id], [$priced, $unpriced]);

        $this->actingAs($this->borrower)
            ->get(route('reservations.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reservations/Show')
                ->where('reservation.production.id', $this->production->id)
                ->where('reservation.production.name', 'Match de samedi')
                ->where('reservation.vehicle.plate', 'GE 123 456')
                ->where('reservation.vehicle.equipment_item.id', $vehicle->equipment_item_id)
                ->where('permissions.viewProduction', true)
                ->where('permissions.cancel', true)
                ->where('permissions.update', false)
                ->where('totals', null)
                ->missing('reservation.items.0.equipment_item.replacement_value_cents')
                ->missing('reservation.items.0.equipment_item.purchase_price_cents')
                ->missing('reservation.items.0.equipment_item.supplier'));

        $this->actingAs($this->manager)
            ->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('totals', ['replacement_value_cents' => 1_250_000, 'without_value' => 1, 'currency' => 'CHF'])
                ->missing('reservation.items.0.equipment_item.purchase_price_cents')
                ->missing('reservation.items.0.equipment_item.supplier'));

        $this->revokeMaterialPermission($this->borrower, ProductionPolicy::VIEW);
        $this->actingAs($this->borrower)
            ->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.viewProduction', false));
    }

    public function test_the_production_page_aggregates_reservations_manifest_vehicles_and_issues(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $camera = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-01', 'name' => 'Caméra A', 'manufacturer' => 'Sony', 'model' => 'FX9',
            'serial_number' => 'SN-0001', 'equipment_category_id' => $category->id, 'replacement_value_cents' => 1_250_000,
        ]);
        $micro = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'MIC-02', 'name' => 'Micro HF', 'serial_number' => null]);
        $cancelledOnly = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'ZZZ-99']);
        $vehicle = Vehicle::factory()->for($this->station)->create(['plate' => 'GE 123 456']);

        $first = $this->reservation($this->borrower, 'approved', [
            'production_id' => $this->production->id, 'title' => 'Unité caméra', 'vehicle_id' => $vehicle->id,
            'starts_at' => '2026-12-12 07:00:00', 'ends_at' => '2026-12-12 20:00:00',
        ], [$camera]);
        $first->items()->update(['source_kit_name' => 'Kit ENG']);
        $second = $this->reservation($this->outsider, 'checked_out', [
            'production_id' => $this->production->id, 'title' => 'Unité son',
            'starts_at' => '2026-12-13 07:00:00', 'ends_at' => '2026-12-13 20:00:00',
        ], [$camera, $micro]);
        $this->reservation($this->borrower, 'cancelled', ['production_id' => $this->production->id], [$cancelledOnly]);
        $this->reservation($this->borrower, 'rejected', ['production_id' => $this->production->id], [$cancelledOnly]);
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $micro->id, 'reservation_id' => $second->id, 'type' => 'damage',
            'description' => 'Bonnette déchirée', 'expected_back_on' => '2026-12-20', 'cost_cents' => 12_000,
        ]);
        EquipmentIssue::factory()->for($this->station)->create(['equipment_item_id' => $camera->id, 'status' => 'resolved']);
        EquipmentIssue::factory()->for($this->station)->create(['equipment_item_id' => $cancelledOnly->id]);

        $this->actingAs($this->manager)
            ->get(route('productions.show', $this->production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('productions/Show')
                ->where('production.code', 'MATCH-12')
                ->where('production.phase', 'upcoming')
                ->where('production.status', 'confirmed')
                ->where('production.starts_on', '2026-12-12')
                ->where('production.crew', [[
                    'id' => $this->crewMember->id,
                    'name' => 'Chloé Cadreuse',
                    'email' => $this->crewMember->email,
                    'role_label' => 'Cadreuse',
                ]])
                ->has('reservations', 2)
                ->where('reservations.0.id', $first->id)
                ->where('reservations.0.status', 'approved')
                ->where('reservations.0.items_count', 1)
                ->where('reservations.0.responsible_user.name', 'Bruno Emprunteur')
                ->where('reservations.0.can_view', true)
                ->where('reservations.1.id', $second->id)
                ->where('hiddenReservationsCount', 0)
                ->has('manifest', 2)
                ->where('manifest.0.asset_tag', 'CAM-01')
                ->where('manifest.0.model', 'FX9')
                ->where('manifest.0.manufacturer', 'Sony')
                ->where('manifest.0.serial_number', 'SN-0001')
                ->where('manifest.0.category', 'Caméras')
                ->where('manifest.0.kits', ['Kit ENG'])
                ->where('manifest.0.reservation_ids', [$first->id, $second->id])
                ->where('manifest.0.replacement_value_cents', 1_250_000)
                ->where('manifest.1.asset_tag', 'MIC-02')
                ->where('manifest.1.custody_status', 'checked_out')
                ->where('manifest.1.replacement_value_cents', null)
                ->where('totals', ['replacement_value_cents' => 1_250_000, 'without_value' => 1, 'currency' => 'CHF', 'issue_cost_cents' => 12_000])
                ->where('vehicles', [[
                    'id' => $vehicle->id,
                    'plate' => 'GE 123 456',
                    'asset_tag' => $vehicle->equipmentItem->asset_tag,
                    'name' => $vehicle->equipmentItem->name,
                    'reservation_ids' => [$first->id],
                ]])
                ->has('openIssues', 1)
                ->where('openIssues.0.type', 'damage')
                ->where('openIssues.0.description', 'Bonnette déchirée')
                ->where('openIssues.0.expected_back_on', '2026-12-20')
                ->where('openIssues.0.equipment_item.asset_tag', 'MIC-02')
                ->where('permissions', ['update' => true, 'archive' => true, 'restore' => false, 'createReservation' => true, 'viewIssues' => true])
                ->where('timezone', 'Europe/Zurich'));

        // The crew follows the whole production, opens its reservations, without values and without issue descriptions.
        $this->actingAs($this->crewMember)
            ->get(route('productions.show', $this->production))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations', 2)
                ->where('reservations.0.can_view', true)
                ->where('reservations.1.can_view', true)
                ->has('manifest', 2)
                ->missing('manifest.0.replacement_value_cents')
                ->where('totals', null)
                ->has('openIssues', 1)
                ->where('openIssues.0.description', null)
                ->where('permissions.update', false)
                ->where('permissions.viewIssues', false));

        // Other members only see the reservations that concern them.
        $this->actingAs($this->borrower)
            ->get(route('productions.show', $this->production))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations', 1)
                ->where('reservations.0.id', $first->id)
                ->where('reservations.0.can_view', true)
                ->where('hiddenReservationsCount', 1)
                ->has('manifest', 1)
                ->where('manifest.0.asset_tag', 'CAM-01')
                ->where('totals', null)
                ->where('openIssues', []));
    }

    public function test_the_lead_and_the_crew_open_the_reservations_of_their_production_only(): void
    {
        $lead = $this->createStationMember($this->station, userAttributes: ['name' => 'Lara Réalisatrice']);
        $this->production->update(['lead_user_id' => $lead->id]);
        $otherProduction = Production::factory()->for($this->station)->confirmed()->create(['created_by_id' => $this->manager->id]);
        $otherCrew = $this->createStationMember($this->station);
        $otherProduction->crew()->attach($otherCrew->id);
        $camera = EquipmentItem::factory()->for($this->station)->create();
        $reservation = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$camera]);
        $withoutProduction = $this->reservation($this->borrower, 'approved', [], [$camera]);

        foreach ([$lead, $this->crewMember] as $member) {
            $this->actingAs($member)
                ->get(route('reservations.show', $reservation))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('reservations/Show')
                    ->where('permissions.update', false)
                    ->where('permissions.cancel', false)
                    ->where('permissions.extend', false)
                    ->where('permissions.checkout', false)
                    ->where('totals', null));
            $this->get(route('reservations.manifest', $reservation))->assertOk();
            $this->get(route('reservations.show', $withoutProduction))->assertForbidden();
        }

        // Crew of another production and members outside the crew still only open their own reservations.
        $this->actingAs($otherCrew)->get(route('reservations.show', $reservation))->assertForbidden();
        $this->actingAs($this->outsider)->get(route('reservations.show', $reservation))->assertForbidden();
        $this->actingAs($otherCrew)
            ->get(route('productions.show', $this->production))
            ->assertInertia(fn (Assert $page) => $page->where('reservations', [])->where('hiddenReservationsCount', 1));

        // The permission to consult reservations is still required.
        $this->revokeMaterialPermission($this->crewMember, ReservationPolicy::VIEW);
        $this->actingAs($this->crewMember)->get(route('reservations.show', $reservation))->assertForbidden();

        // And so is the station: from another active station the reservation is not found.
        $elsewhere = $this->createStation();
        $this->attachToStation($lead, $elsewhere);
        $lead->update(['current_station_id' => $elsewhere->id]);
        $this->assertFalse($lead->fresh()->can('view', $reservation));
        $this->actingAs($lead->fresh())->get(route('reservations.show', $reservation))->assertNotFound();
    }

    public function test_the_production_page_hides_reservations_without_the_permission_to_consult_them(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01']);
        $this->reservation($this->crewMember, 'approved', ['production_id' => $this->production->id], [$camera]);
        EquipmentIssue::factory()->for($this->station)->create(['equipment_item_id' => $camera->id]);

        $this->revokeMaterialPermission($this->crewMember, ReservationPolicy::VIEW);

        $this->actingAs($this->crewMember)
            ->get(route('productions.show', $this->production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('production.name', 'Match de samedi')
                ->where('reservations', [])
                ->where('manifest', [])
                ->where('vehicles', [])
                ->where('openIssues', [])
                ->where('totals', null));

        $rows = $this->csvRows($this->get(route('productions.manifest', $this->production))->streamedContent());
        $this->assertSame([ExportProductionManifestCsv::HEADERS], $rows);

        // A member outside the crew without the permission is not told about reservations of other people either.
        $this->revokeMaterialPermission($this->outsider, ReservationPolicy::VIEW);

        $this->actingAs($this->outsider)
            ->get(route('productions.show', $this->production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservations', [])
                ->where('hiddenReservationsCount', 0));
    }

    public function test_the_production_manifest_downloads_as_a_pdf(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01']);
        $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$camera]);

        $response = $this->actingAs($this->manager)->get(route('productions.manifest.pdf', $this->production));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="manifeste-match-12.pdf"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_pdf_manifest_lists_submitted_equipment_without_any_value(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        $camera = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-01', 'name' => 'Caméra d’épaule', 'manufacturer' => 'Sony', 'model' => 'FX9',
            'serial_number' => 'SN-0001', 'equipment_category_id' => $category->id, 'replacement_value_cents' => 1_250_000,
        ]);
        $microphone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-02', 'serial_number' => null, 'replacement_value_cents' => null]);
        $leftBehind = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'TRI-03', 'replacement_value_cents' => 90_000]);
        $drafted = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'ZZZ-99']);
        $reservation = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$camera, $microphone, $leftBehind]);
        $reservation->items()->where('equipment_item_id', $leftBehind->id)->update(['status' => ReservationItemStatus::NotIssued]);
        $this->reservation($this->borrower, 'draft', ['production_id' => $this->production->id], [$drafted]);

        $data = $this->pdfData($this->manager);

        $this->assertSame('MATCH-12 · Match de samedi', $data['title']);
        $this->assertSame('12.12.2026 – 13.12.2026', $data['days']);
        $this->assertSame('Stade de Genève', $data['location']);
        $this->assertSame('10.12.2026 à 11:00', $data['generated_at']);
        $this->assertSame('Manon Responsable', $data['generated_by']);
        $this->assertSame(['CAM-01', 'MIC-02', 'TRI-03'], array_column($data['rows'], 'asset_tag'));
        $this->assertSame('Sony FX9', $data['rows'][0]['model']);
        $this->assertSame('Caméras', $data['rows'][0]['category']);
        $this->assertArrayNotHasKey('value', $data['rows'][0]);
        $this->assertSame('—', $data['rows'][1]['serial_number']);
        $this->assertTrue($data['rows'][2]['not_issued']);
        $this->assertSame(1, $data['reservations_count']);
        $this->assertSame(1, $data['not_issued_count']);
        $this->assertArrayNotHasKey('total', $data);

        $html = view(ExportProductionManifestPdf::VIEW, $data)->render();
        $this->assertStringContainsString('Caméra d’épaule', $html);
        $this->assertStringContainsString('Non remis</div>', $html);
        $this->assertStringNotContainsString('Valeur', $html);
        $this->assertStringNotContainsString('CHF', $html);
        $this->assertStringNotContainsString('ZZZ-99', $html);
    }

    public function test_the_pdf_manifest_hides_other_people_s_reservations(): void
    {
        $mine = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'replacement_value_cents' => 1_250_000]);
        $theirs = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-02']);
        $this->reservation($this->outsider, 'approved', ['production_id' => $this->production->id], [$mine]);
        $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$theirs]);

        $data = $this->pdfData($this->outsider);

        $this->assertSame(['CAM-01'], array_column($data['rows'], 'asset_tag'));

        $this->actingAs($this->outsider)->get(route('productions.manifest.pdf', $this->production))->assertOk();
    }

    public function test_the_pdf_manifest_of_a_production_without_equipment_says_so(): void
    {
        $data = $this->pdfData($this->manager);

        $this->assertSame([], $data['rows']);
        $this->assertStringContainsString('Aucun matériel réservé pour cette production.', view(ExportProductionManifestPdf::VIEW, $data)->render());
        $this->actingAs($this->manager)->get(route('productions.manifest.pdf', $this->production))->assertOk();
    }

    public function test_a_single_reservation_manifest_downloads_as_a_pdf(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'name' => 'Caméra d’épaule', 'replacement_value_cents' => 1_250_000]);
        $reservation = $this->reservation($this->borrower, 'approved', [
            'production_id' => $this->production->id,
            'title' => 'Plateau samedi',
            'destination' => 'Stade de Genève',
        ], [$camera]);

        $response = $this->actingAs($this->borrower)->get(route('reservations.manifest.pdf', $reservation));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="manifeste-plateau-samedi.pdf"');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        $reservation->load(['station', 'production', 'items.equipmentItem.category']);
        $data = app(ExportProductionManifestPdf::class)->reservationData($reservation, $this->borrower);

        $this->assertSame('Plateau samedi', $data['title']);
        $this->assertSame('Match de samedi', $data['client']);
        $this->assertSame('12.12.2026', $data['days']);
        $this->assertSame('Stade de Genève', $data['location']);
        $this->assertSame(['CAM-01'], array_column($data['rows'], 'asset_tag'));
        $this->assertSame(1, $data['reservations_count']);
        $this->assertStringNotContainsString('CHF', view(ExportProductionManifestPdf::VIEW, $data)->render());

        $empty = $this->reservation($this->borrower, 'approved');
        $empty->load(['station', 'production', 'items.equipmentItem.category']);
        $this->assertStringContainsString('Aucun matériel dans cette réservation.', view(ExportProductionManifestPdf::VIEW, app(ExportProductionManifestPdf::class)->reservationData($empty, $this->borrower))->render());
    }

    public function test_the_reservation_pdf_manifest_respects_access(): void
    {
        $reservation = $this->reservation($this->borrower, 'approved');
        $foreign = Reservation::factory()->for($this->createStation())->create();

        $this->actingAs($this->outsider)->get(route('reservations.manifest.pdf', $reservation))->assertForbidden();
        $this->actingAs($this->borrower)->get(route('reservations.manifest.pdf', $foreign))->assertNotFound();
    }

    public function test_the_pdf_manifest_route_only_exports_what_the_user_may_see(): void
    {
        $mine = EquipmentItem::factory()->for($this->station)->create(['replacement_value_cents' => 1_250_000]);
        $theirs = EquipmentItem::factory()->for($this->station)->create();
        $own = $this->reservation($this->outsider, 'approved', ['production_id' => $this->production->id], [$mine]);
        $other = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$theirs]);
        $this->reservation($this->outsider, 'draft', ['production_id' => $this->production->id], [$theirs]);

        /** @var list<array{keys: list<string>, user_id: int}> $calls */
        $calls = [];
        $this->mock(ExportProductionManifestPdf::class)
            ->shouldReceive('handle')
            ->twice()
            ->andReturnUsing(function (Production $production, $reservations, string $filename, User $user) use (&$calls) {
                $keys = $reservations->modelKeys();
                sort($keys);
                $calls[] = ['keys' => $keys, 'user_id' => $user->id];

                return response('pdf');
            });

        $this->actingAs($this->outsider)->get(route('productions.manifest.pdf', $this->production))->assertOk();
        $this->actingAs($this->manager)->get(route('productions.manifest.pdf', $this->production))->assertOk();

        $both = [$own->id, $other->id];
        sort($both);
        $this->assertSame([
            ['keys' => [$own->id], 'user_id' => $this->outsider->id],
            ['keys' => $both, 'user_id' => $this->manager->id],
        ], $calls);
    }

    public function test_the_production_page_does_not_query_once_per_reservation(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->manager)->get(route('productions.show', $this->production))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [EquipmentItem::factory()->for($this->station)->create()]);
        $queries(); // Warm the permission and settings caches.
        $withOne = $queries();

        foreach (range(1, 4) as $index) {
            $this->reservation($this->outsider, 'approved', ['production_id' => $this->production->id], [EquipmentItem::factory()->for($this->station)->create()]);
        }

        $this->assertSame($withOne, $queries());
    }

    public function test_the_production_of_an_edited_reservation_is_always_offered(): void
    {
        $old = Production::factory()->for($this->station)->create(['created_by_id' => null, 'starts_on' => '2020-01-01', 'ends_on' => '2020-01-02']);
        Production::factory()->for($this->station)->count(300)->create(['created_by_id' => null]);
        $reservation = Reservation::factory()->for($this->station)->draft()->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'production_id' => $old->id,
        ]);

        $this->actingAs($this->borrower)
            ->get(route('reservations.edit', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('productions', 301)
                ->where('productions.300.id', $old->id));

        $this->get(route('reservations.create'))
            ->assertInertia(fn (Assert $page) => $page->has('productions', 300));
    }

    public function test_the_production_manifest_is_exported_as_csv_with_values_for_managers_only(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-01', 'name' => '=Caméra A', 'manufacturer' => 'Sony', 'model' => 'FX9',
            'serial_number' => 'SN-0001', 'replacement_value_cents' => 1_250_050,
        ]);
        $micro = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-02', 'name' => 'Micro HF']);
        $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id, 'title' => 'Unité caméra'], [$camera]);
        $this->reservation($this->outsider, 'approved', ['production_id' => $this->production->id, 'title' => 'Unité son'], [$camera, $micro]);
        $this->reservation($this->borrower, 'cancelled', ['production_id' => $this->production->id], [EquipmentItem::factory()->for($this->station)->create()]);

        $response = $this->actingAs($this->manager)->get(route('productions.manifest', $this->production));
        $response->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('manifeste-match-12.csv');
        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $rows = $this->csvRows($content);

        $this->assertSame([...ExportProductionManifestCsv::HEADERS, ...ExportProductionManifestCsv::VALUE_HEADERS], $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertSame(
            ['CAM-01', "'=Caméra A", 'Sony', 'FX9', 'SN-0001', '', '', 'Bon', 'Disponible', 'Réservé', 'Unité caméra | Unité son', '12500.50', 'CHF'],
            $rows[1],
        );
        $this->assertSame(['MIC-02', 'Micro HF'], array_slice($rows[2], 0, 2));
        $this->assertSame(['', ''], array_slice($rows[2], -2));

        // The crew gets the whole manifest without the value columns.
        $rows = $this->csvRows($this->actingAs($this->crewMember)->get(route('productions.manifest', $this->production))->streamedContent());
        $this->assertSame(ExportProductionManifestCsv::HEADERS, $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertNotContains('12500.50', $rows[1]);

        // Other members only export the equipment of their own reservations.
        $rows = $this->csvRows($this->actingAs($this->borrower)->get(route('productions.manifest', $this->production))->streamedContent());
        $this->assertCount(2, $rows);
        $this->assertSame('CAM-01', $rows[1][0]);
        $this->assertSame('Unité caméra', $rows[1][10]);
    }

    public function test_the_manifest_leaves_out_drafts_and_values_of_equipment_that_was_not_issued(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'replacement_value_cents' => 1_000_000]);
        $monitor = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MON-02', 'replacement_value_cents' => 300_000]);
        $lens = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'OBJ-03', 'replacement_value_cents' => 4_000_000]);
        $first = $this->reservation($this->borrower, 'checked_out', [
            'production_id' => $this->production->id, 'title' => 'Jour 1',
            'starts_at' => '2026-12-12 07:00:00', 'ends_at' => '2026-12-12 20:00:00',
        ], [$camera]);
        $first->items()->update(['status' => 'issued']);
        $second = $this->reservation($this->borrower, 'checked_out', [
            'production_id' => $this->production->id, 'title' => 'Jour 2',
            'starts_at' => '2026-12-13 07:00:00', 'ends_at' => '2026-12-13 20:00:00',
        ], [$camera, $monitor]);
        $second->items()->update(['status' => 'not_issued']);
        $draft = $this->reservation($this->outsider, 'draft', ['production_id' => $this->production->id, 'title' => 'Brouillon'], [$lens]);

        $this->actingAs($this->manager)
            ->get(route('productions.show', $this->production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations', 3)
                ->where('reservations.1.id', $draft->id)
                ->has('manifest', 2)
                ->where('manifest.0.asset_tag', 'CAM-01')
                ->where('manifest.0.line_status', 'issued')
                ->where('manifest.1.asset_tag', 'MON-02')
                ->where('manifest.1.line_status', 'not_issued')
                ->where('totals.replacement_value_cents', 1_000_000)
                ->where('totals.without_value', 0));

        $rows = $this->csvRows($this->get(route('productions.manifest', $this->production))->streamedContent());
        $this->assertCount(3, $rows);
        $this->assertSame(['CAM-01', 'Remis', '10000.00'], [$rows[1][0], $rows[1][9], $rows[1][11]]);
        $this->assertSame(['MON-02', 'Non remis', ''], [$rows[2][0], $rows[2][9], $rows[2][11]]);

        // The draft's own manifest still lists what it asks for.
        $rows = $this->csvRows($this->actingAs($this->outsider)->get(route('reservations.manifest', $draft))->streamedContent());
        $this->assertSame('OBJ-03', $rows[1][0]);
    }

    public function test_replacement_values_follow_the_financials_gate(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'replacement_value_cents' => 1_000_000]);
        $reservation = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$camera]);
        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::VIEW);

        $this->actingAs($this->manager)
            ->get(route('productions.show', $this->production))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('manifest', 1)
                ->missing('manifest.0.replacement_value_cents')
                ->where('totals', null));

        $this->assertSame(ExportProductionManifestCsv::HEADERS, $this->csvRows($this->get(route('productions.manifest', $this->production))->streamedContent())[0]);
        $this->assertSame(ExportProductionManifestCsv::HEADERS, $this->csvRows($this->get(route('reservations.manifest', $reservation))->streamedContent())[0]);
    }

    public function test_the_reservation_totals_follow_the_financials_gate(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'replacement_value_cents' => 1_000_000]);
        $reservation = $this->reservation($this->borrower, 'approved', ['production_id' => $this->production->id], [$camera]);

        $this->actingAs($this->manager)
            ->get(route('reservations.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('totals.replacement_value_cents', 1_000_000));

        $this->actingAs($this->borrower)
            ->get(route('reservations.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('totals', null));

        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::VIEW);

        $this->actingAs($this->manager)
            ->get(route('reservations.show', $reservation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.overrideConflicts', true)
                ->where('totals', null));
    }

    public function test_a_single_reservation_manifest_is_exported_for_those_who_may_see_it(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-01', 'serial_number' => 'SN-0001', 'replacement_value_cents' => 80_000]);
        $reservation = $this->reservation($this->borrower, 'approved', ['title' => 'Interview du maire'], [$camera]);
        $foreign = Reservation::factory()->for($this->createStation())->create();

        $response = $this->actingAs($this->borrower)->get(route('reservations.manifest', $reservation));
        $response->assertOk()->assertDownload('manifeste-interview-du-maire.csv');
        $rows = $this->csvRows($response->streamedContent());
        $this->assertSame(ExportProductionManifestCsv::HEADERS, $rows[0]);
        $this->assertSame(['CAM-01', 'SN-0001', 'Interview du maire'], [$rows[1][0], $rows[1][4], $rows[1][10]]);

        $rows = $this->csvRows($this->actingAs($this->manager)->get(route('reservations.manifest', $reservation))->streamedContent());
        $this->assertSame(['800.00', 'CHF'], array_slice($rows[1], -2));

        $unnamed = $this->reservation($this->borrower, 'approved', ['title' => '東京'], [$camera]);
        $this->actingAs($this->borrower)
            ->get(route('reservations.manifest', $unnamed))
            ->assertDownload('manifeste-'.strtolower($unnamed->id).'.csv');

        $this->actingAs($this->outsider)->get(route('reservations.manifest', $reservation))->assertForbidden();
        $this->actingAs($this->manager)->get(route('reservations.manifest', $foreign))->assertNotFound();
        $this->get('/reservations/1/manifest')->assertNotFound();
    }

    public function test_manifest_exports_are_throttled(): void
    {
        $this->actingAs($this->manager);

        foreach (range(1, 10) as $attempt) {
            $this->get(route('productions.manifest', $this->production))->assertOk();
        }

        $this->get(route('productions.manifest', $this->production))->assertTooManyRequests();
    }

    public function test_a_qr_checkout_can_be_linked_to_a_production(): void
    {
        $location = Location::factory()->for($this->station)->create();
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $location->id]);
        $cart = ['station_id' => $this->station->id, 'equipment_item_ids' => [$equipment->id], 'kit_ids' => []];
        $endsAt = now($this->station->timezone)->addDay()->format('Y-m-d H:i:s');
        $payload = [
            'purpose' => 'Sortie pour le match',
            'destination' => 'Stade de Genève',
            'ends_at' => $endsAt,
            'responsible_user_id' => $this->borrower->id,
            'manifest_fingerprint' => app(CheckoutCart::class)->snapshot($this->station, $cart, Carbon::parse($endsAt, $this->station->timezone)->utc())['fingerprint'],
            'items' => [$equipment->id => [
                'equipment_item_id' => $equipment->id,
                'condition' => 'good',
                'condition_confirmed' => true,
                'notes' => '',
                'damage_acknowledged' => false,
            ]],
        ];

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->get(route('checkouts.create', ['production' => $this->production->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('checkouts/Create')
                ->where('defaults.production_id', $this->production->id)
                ->has('productions', 1)
                ->where('productions.0.location_name', 'Stade de Genève'));

        $this->get(route('checkouts.create', ['production' => Production::factory()->for($this->createStation())->create()->id]))
            ->assertInertia(fn (Assert $page) => $page->where('defaults.production_id', null));

        $archived = Production::factory()->for($this->station)->archived()->create();
        $this->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), [...$payload, 'production_id' => $archived->id])
            ->assertSessionHasErrors(['production_id' => 'Cette production n’est pas disponible dans cette station.']);
        $this->assertSame(0, Reservation::query()->count());

        $this->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), [...$payload, 'production_id' => $this->production->id])
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame($this->production->id, $reservation->production_id);
        $this->assertSame(ReservationStatus::CheckedOut, $reservation->status);
        $this->assertSame(
            'Match de samedi',
            LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCreated)->sole()->payload['production_name'],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<EquipmentItem>  $equipment
     */
    private function reservation(User $user, string $status, array $attributes = [], array $equipment = []): Reservation
    {
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $user->id,
            'responsible_user_id' => $user->id,
            'status' => $status,
            'starts_at' => '2026-12-12 08:00:00',
            'ends_at' => '2026-12-12 18:00:00',
            ...$attributes,
        ]);

        foreach ($equipment as $item) {
            $reservation->items()->create(['equipment_item_id' => $item->id]);
        }

        return $reservation;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function reservationPayload(EquipmentItem $equipment, array $overrides = []): array
    {
        return [
            'title' => 'Unité caméra',
            'purpose' => 'Captation du match',
            'destination' => 'Stade de Genève',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $this->borrower->id,
            'starts_at' => '2026-12-12 08:00',
            'ends_at' => '2026-12-12 18:00',
            'equipment_item_ids' => [$equipment->id],
            'submit' => false,
            ...$overrides,
        ];
    }

    /**
     * What the PDF manifest shows to the given user, built from the reservations they may see.
     *
     * @return array<string, mixed>
     */
    private function pdfData(User $user): array
    {
        $manifest = app(ProductionManifest::class);
        $production = $this->production->fresh();
        $reservations = $manifest->submitted($manifest->visibleReservations($production, $user)
            ->with('items.equipmentItem.category:id,name')
            ->get());

        return app(ExportProductionManifestPdf::class)->data($production, $reservations, $user);
    }

    /**
     * @return list<list<string>>
     */
    private function csvRows(string $content): array
    {
        $lines = preg_split('/\r\n|\n/', trim(substr($content, 3))) ?: [];

        return array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
    }
}
