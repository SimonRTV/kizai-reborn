<?php

namespace Tests\Feature;

use App\Actions\Equipment\QrCodeGenerator;
use App\Actions\Equipment\RetireEquipmentItem;
use App\Actions\Equipment\SaveEquipmentItem;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Stations\AssignStationTeamRole;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\LedgerEventType;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Media;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\EquipmentIssuePolicy;
use App\Policies\EquipmentItemPolicy;
use App\Policies\ReservationPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Head\HeadManager;
use LogicException;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentCatalogTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->location = Location::factory()->for($this->station)->create(['name' => 'Main cage']);
    }

    public function test_catalog_pages_render_for_owners_managers_and_members(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-ROLE']);
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-ROLE']);
        $kit->equipmentItems()->attach($equipment);

        $users = [
            'manager' => [$this->createStationMember($this->station, 'manager'), true],
            'manager' => [$this->manager, true],
            'member' => [$this->createStationMember($this->station), false],
        ];

        foreach ($users as $role => [$user, $managesStation]) {
            $this->actingAs($user)->get(route('equipment.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('equipment/Index')
                    ->has('equipment.data', 1)
                    ->where('canManage', $managesStation)
                    ->where('canPrintLabels', $managesStation)
                    ->etc());

            $this->actingAs($user)->get(route('equipment.show', $equipment))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('equipment/Show')
                    ->where('equipmentItem.asset_tag', 'CAM-ROLE')
                    ->where('canManage', $managesStation)
                    ->where('permissions.update', $managesStation)
                    ->etc());

            $this->actingAs($user)->get(route('kits.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('kits/Index')
                    ->has('kits', 1)
                    ->where('canManage', $managesStation)
                    ->etc());

            $this->actingAs($user)->get(route('equipment.create'))
                ->assertStatus($managesStation ? 200 : 403);

            $this->actingAs($user)->get(route('qr-labels.index'))
                ->assertStatus($managesStation ? 200 : 403, "Unexpected QR label access for the {$role} role.");
        }
    }

    public function test_equipment_mutations_allocate_an_ordered_append_only_ledger(): void
    {
        $response = $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-001',
            'name' => 'Sony FX9',
            'current_location_id' => $this->location->id,
            'condition' => 'good',
        ]);
        $equipment = EquipmentItem::query()->where('asset_tag', 'CAM-001')->firstOrFail();
        $response->assertRedirect(route('equipment.show', $equipment))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Matériel créé.']);

        $this->actingAs($this->manager)->put(route('equipment.update', $equipment), [
            'asset_tag' => 'CAM-001',
            'name' => 'Sony FX9 package',
            'current_location_id' => $this->location->id,
            'condition' => 'worn',
            'lifecycle_status' => 'active',
        ])->assertRedirect(route('equipment.show', $equipment))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Matériel mis à jour.']);

        $entries = LedgerEntry::query()->with('items')->orderBy('sequence')->get();

        $this->assertCount(2, $entries);
        $this->assertSame([1, 2], $entries->pluck('sequence')->all());
        $this->assertSame(['equipment.created', 'equipment.updated'], $entries->map(fn (LedgerEntry $entry): string => $entry->event_type->value)->all());
        $this->assertSame('Matériel CAM-001 créé', $entries->first()?->summary);
        $this->assertSame('Matériel CAM-001 mis à jour', $entries->last()?->summary);
        $this->assertNull($entries->first()?->items->sole()->before_state);
        $this->assertSame('good', $entries->last()?->items->sole()->before_state['condition']);
        $this->assertSame('worn', $entries->last()?->items->sole()->after_state['condition']);
        $this->assertSame($this->manager->name, $entries->last()?->actor_name);
        $this->assertArrayNotHasKey('image_path', (array) $entries->last()?->items->sole()->after_state);

        $this->expectException(LogicException::class);
        $entries->first()?->update(['summary' => 'rewritten']);
    }

    public function test_equipment_acquisition_dates_are_stored_audited_and_cannot_be_in_the_future(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-AGE',
            'name' => 'Sony FX6',
            'acquired_on' => '2022-05-10',
            'condition' => 'good',
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->where('asset_tag', 'CAM-AGE')->firstOrFail();

        $this->assertSame('2022-05-10', $equipment->acquired_on?->toDateString());
        $this->assertSame('2022-05-10', LedgerEntry::query()->sole()->items->sole()->after_state['acquired_on']);

        $this->actingAs($this->manager)->put(route('equipment.update', $equipment), [
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'acquired_on' => '2021-04-03',
            'condition' => 'good',
        ])->assertSessionHasNoErrors();

        $updatedLedgerItem = LedgerEntry::query()->latest('sequence')->firstOrFail()->items->sole();

        $this->assertSame('2021-04-03', $equipment->fresh()?->acquired_on?->toDateString());
        $this->assertSame('2022-05-10', $updatedLedgerItem->before_state['acquired_on']);
        $this->assertSame('2021-04-03', $updatedLedgerItem->after_state['acquired_on']);

        $this->post(route('equipment.store'), [
            'asset_tag' => 'CAM-FUTURE',
            'name' => 'Future camera',
            'acquired_on' => now($this->station->timezone)->addDay()->toDateString(),
            'condition' => 'good',
        ])->assertSessionHasErrors('acquired_on');

        $this->assertFalse(EquipmentItem::query()->where('asset_tag', 'CAM-FUTURE')->exists());
    }

    public function test_equipment_rented_from_outside_is_flagged_with_its_due_back_date(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'LOC-01',
            'name' => 'Objectif loué',
            'condition' => 'good',
            'is_external_rental' => '1',
            'rental_due_back_on' => '2026-12-20',
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->where('asset_tag', 'LOC-01')->firstOrFail();
        $this->assertTrue($equipment->is_external_rental);
        $this->assertSame('2026-12-20', $equipment->rental_due_back_on?->toDateString());
        $this->assertTrue(LedgerEntry::query()->latest('sequence')->firstOrFail()->items->sole()->after_state['is_external_rental']);

        $this->actingAs($this->createStationMember($this->station))->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('equipmentItem.is_external_rental', true)
                ->where('equipmentItem.rental_due_back_on', '2026-12-20'));

        $this->actingAs($this->manager)->put(route('equipment.update', $equipment), [
            'asset_tag' => 'LOC-01',
            'name' => 'Objectif acheté',
            'condition' => 'good',
            'is_external_rental' => '0',
            'rental_due_back_on' => '2026-12-20',
        ])->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertFalse($equipment->is_external_rental);
        $this->assertNull($equipment->rental_due_back_on);

        $this->post(route('equipment.store'), [
            'asset_tag' => 'LOC-02',
            'name' => 'Date invalide',
            'condition' => 'good',
            'is_external_rental' => '1',
            'rental_due_back_on' => '20.12.2026',
        ])->assertSessionHasErrors('rental_due_back_on');
    }

    public function test_ordinary_equipment_edits_cannot_mutate_workflow_owned_state(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-STATE',
            'current_location_id' => $this->location->id,
            'lifecycle_status' => 'active',
            'custody_status' => 'checked_out',
        ]);

        $this->actingAs($this->manager)->put(route('equipment.update', $equipment), [
            'asset_tag' => $equipment->asset_tag,
            'name' => 'Updated camera metadata',
            'current_location_id' => $this->location->id,
            'condition' => 'good',
            'lifecycle_status' => 'retired',
            'custody_status' => 'available',
            'retired_at' => now()->toDateTimeString(),
        ])->assertSessionHasNoErrors();

        $fresh = $equipment->fresh();

        $this->assertSame('Updated camera metadata', $fresh?->name);
        $this->assertSame('active', $fresh?->lifecycle_status->value);
        $this->assertSame('checked_out', $fresh?->custody_status->value);
        $this->assertNull($fresh?->retired_at);
        $this->assertStringNotContainsString('name="lifecycle_status"', (string) file_get_contents(resource_path('js/pages/equipment/Form.vue')));
    }

    public function test_retirement_reloads_and_locks_equipment_before_checking_custody(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'custody_status' => EquipmentCustodyStatus::Available,
        ]);
        $staleEquipment = $equipment->fresh();
        $equipment->update(['custody_status' => EquipmentCustodyStatus::CheckedOut]);

        try {
            app(RetireEquipmentItem::class)->handle($staleEquipment, $this->manager);
            $this->fail('Retiring checked-out equipment should fail.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Un matériel sorti ou en attente de retour ne peut pas être retiré du service.'],
                $exception->errors()['equipment'],
            );
        }

        $this->assertNull($equipment->fresh()?->retired_at);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_a_manager_retires_available_equipment_from_the_detail_page(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-RET']);

        $this->actingAs($this->manager)
            ->from(route('equipment.show', $equipment))
            ->delete(route('equipment.destroy', $equipment))
            ->assertRedirect(route('equipment.index'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Matériel retiré du service.']);

        $fresh = $equipment->fresh();
        $entry = LedgerEntry::query()->sole();

        $this->assertSame('retired', $fresh?->lifecycle_status->value);
        $this->assertNotNull($fresh?->retired_at);
        $this->assertSame('equipment.retired', $entry->event_type->value);
        $this->assertSame('Matériel retiré du service : CAM-RET', $entry->summary);
        $this->assertSame('active', $entry->items->sole()->before_state['lifecycle_status']);
        $this->assertSame('retired', $entry->items->sole()->after_state['lifecycle_status']);

        $this->from(route('equipment.show', $equipment))
            ->delete(route('equipment.destroy', $equipment))
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasErrors(['equipment' => 'Ce matériel est déjà retiré du service.']);

        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_retire_errors_are_displayed_on_the_detail_page(): void
    {
        $show = (string) file_get_contents(resource_path('js/pages/equipment/Show.vue'));

        $this->assertStringContainsString('errors.equipment', $show);
        $this->assertStringContainsString('ConfirmationAction', $show);
    }

    public function test_members_without_retire_permission_cannot_retire_equipment(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $member = $this->createStationMember($this->station);

        $this->actingAs($member)->delete(route('equipment.destroy', $equipment))->assertForbidden();

        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::RETIRE);
        $this->actingAs($this->manager)->delete(route('equipment.destroy', $equipment))->assertForbidden();

        $this->assertSame('active', $equipment->fresh()?->lifecycle_status->value);
    }

    public function test_equipment_detail_provides_its_reservation_windows_to_a_booking_calendar(): void
    {
        $this->station->update(['timezone' => 'Europe/Zurich']);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'acquired_on' => '2021-08-10',
        ]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'title' => 'Documentary shoot',
            'starts_at' => now()->addWeek()->startOfHour(),
            'ends_at' => now()->addWeek()->startOfHour()->addHours(6),
        ]);
        $reservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)
            ->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('equipment/Show')
                ->where('timezone', 'Europe/Zurich')
                ->where('canManage', true)
                ->where('equipmentItem.acquired_on', '2021-08-10')
                ->where('qrCode', app(QrCodeGenerator::class)->dataUri(route('scan.equipment.show', $equipment)))
                ->where('permissions.update', true)
                ->where('permissions.retire', true)
                ->where('permissions.startMaintenance', true)
                ->has('bookingReservations', 1, fn (Assert $booking) => $booking
                    ->where('id', $reservation->id)
                    ->where('title', 'Documentary shoot')
                    ->where('can_view_details', true)
                    ->etc())
                ->has('equipmentItem.reservation_items', 1, fn (Assert $item) => $item
                    ->where('reservation.id', $reservation->id)
                    ->where('reservation.title', 'Documentary shoot')
                    ->where('reservation.status', $reservation->status->value)
                    ->etc())
                ->has('ledger')
                ->etc());

        $this->assertStringStartsWith('data:image/svg+xml;base64,', app(QrCodeGenerator::class)->dataUri('https://example.test'));

        $form = (string) file_get_contents(resource_path('js/pages/equipment/Form.vue'));
        $show = (string) file_get_contents(resource_path('js/pages/equipment/Show.vue'));

        $this->assertStringContainsString('Date d’acquisition', $form);
        $this->assertStringContainsString('name="acquired_on"', $form);

        foreach ([
            '<FullCalendar',
            'Calendrier des réservations',
            'kizaiFullCalendarTheme',
            'role="tablist"',
            'href="#calendar"',
            'href="#history"',
            'href="#ledger"',
            'Acquis le {{ acquisitionDateLabel }}',
            ':src="qrCode"',
            'Code QR de ${equipmentItem.asset_tag}',
            "window.addEventListener('hashchange'",
            '<EquipmentLedgerPanel',
            '<StartMaintenanceDialog',
        ] as $needle) {
            $this->assertStringContainsString($needle, $show);
        }

        $this->assertStringNotContainsString('JSON.stringify', $show);
    }

    public function test_the_ledger_tab_lists_only_this_items_entries_for_ledger_viewers(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-LEDGER',
            'name' => 'Ledger camera',
            'condition' => 'good',
        ])->assertSessionHasNoErrors();
        $this->post(route('equipment.store'), [
            'asset_tag' => 'CAM-OTHER',
            'name' => 'Other camera',
            'condition' => 'good',
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->where('asset_tag', 'CAM-LEDGER')->firstOrFail();

        $this->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('ledger.data', 1)
                ->where('ledger.data.0.sequence', 1)
                ->where('ledger.data.0.event_type', 'equipment.created')
                ->where('ledger.data.0.items.0.equipment_item_id', $equipment->id)
                ->where('ledger.total', 1)
                ->where('permissions.exportLedger', true)
                ->etc());
    }

    public function test_updates_snapshot_the_locked_row_rather_than_a_stale_model(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['condition' => 'good', 'name' => 'Caméra']);
        EquipmentItem::query()->whereKey($equipment->id)->update(['custody_status' => 'checked_out', 'condition' => 'damaged_usable']);

        app(SaveEquipmentItem::class)->handle($this->station, $this->manager, [
            'asset_tag' => $equipment->asset_tag,
            'name' => 'Caméra renommée',
        ], $equipment);

        $entry = LedgerEntry::query()->with('items')->sole();
        $this->assertSame('damaged_usable', $entry->items->sole()->before_state['condition']);
        $this->assertSame('checked_out', $entry->items->sole()->before_state['custody_status']);
        $this->assertSame('damaged_usable', $equipment->fresh()?->condition->value);
        $this->assertSame('Caméra renommée', $equipment->fresh()?->name);
    }

    public function test_the_ledger_tab_paginates_the_full_history_of_the_item(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        foreach (range(1, 65) as $index) {
            app(RecordLedgerEntry::class)->handle($this->station, $this->manager, LedgerEventType::EquipmentUpdated, "Écriture {$index}", [
                ['equipment_item_id' => $equipment->id, 'before' => null, 'after' => ['condition' => 'good']],
            ]);
        }

        $this->actingAs($this->manager)
            ->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('ledger.data', 30)
                ->where('ledger.data.0.summary', 'Écriture 65')
                ->where('ledger.total', 65)
                ->where('ledger.last_page', 3)
                ->where('ledger.prev_page_url', null)
                ->where('ledger.next_page_url', route('equipment.show', ['equipment_item' => $equipment, 'ledger_page' => 2]))
                ->etc());

        $this->get(route('equipment.show', ['equipment_item' => $equipment, 'ledger_page' => 3]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('ledger.data', 5)
                ->where('ledger.current_page', 3)
                ->where('ledger.data.4.summary', 'Écriture 1')
                ->etc());
    }

    public function test_equipment_availability_hides_unrelated_booking_and_operational_history_from_members(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $startsAt = now()->addDay()->startOfHour();
        $ownReservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $member->id,
            'responsible_user_id' => $member->id,
            'title' => 'Member interview',
            'status' => 'approved',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(2),
        ]);
        $ownReservation->items()->create(['equipment_item_id' => $equipment->id]);
        $externalReservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'title' => 'Confidential external production',
            'status' => 'approved',
            'starts_at' => $startsAt->addDays(2),
            'ends_at' => $startsAt->addDays(2)->addHours(2),
        ]);
        $externalReservation->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($member)
            ->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('ledger', null)
                ->where('permissions.update', false)
                ->where('permissions.retire', false)
                ->where('permissions.startMaintenance', false)
                ->missing('equipmentItem.issues')
                ->missing('equipmentItem.reservation_items')
                ->has('bookingReservations', 2)
                ->where('bookingReservations.0.id', $ownReservation->id)
                ->where('bookingReservations.0.title', 'Member interview')
                ->where('bookingReservations.0.can_view_details', true)
                ->where('bookingReservations.1.id', $externalReservation->id)
                ->where('bookingReservations.1.title', 'Réservé')
                ->where('bookingReservations.1.can_view_details', false)
                ->where('bookingReservations.1.responsible_user', null)
                ->etc());
    }

    public function test_a_manager_without_the_manage_permission_cannot_create_equipment(): void
    {
        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::MANAGE);

        $this->actingAs($this->manager)->get(route('equipment.create'))->assertForbidden();
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-DENIED',
            'name' => 'Denied camera',
            'condition' => 'good',
        ])->assertForbidden();

        $this->assertFalse(EquipmentItem::query()->exists());
    }

    public function test_members_cannot_create_or_edit_equipment(): void
    {
        $member = $this->createStationMember($this->station);
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->actingAs($member)->get(route('equipment.index'))->assertOk();
        $this->actingAs($member)->get(route('equipment.show', $equipment))->assertOk();
        $this->actingAs($member)->get(route('equipment.create'))->assertForbidden();
        $this->actingAs($member)->get(route('equipment.edit', $equipment))->assertForbidden();
        $this->actingAs($member)->put(route('equipment.update', $equipment), [
            'asset_tag' => $equipment->asset_tag,
            'name' => 'Hijacked',
            'condition' => 'good',
        ])->assertForbidden();

        $this->assertNotSame('Hijacked', $equipment->fresh()?->name);
    }

    public function test_members_without_the_view_permission_cannot_open_the_catalog(): void
    {
        $member = $this->createStationMember($this->station);
        $this->revokeMaterialPermission($member, EquipmentItemPolicy::VIEW);

        $this->actingAs($member)->get(route('equipment.index'))->assertForbidden();
    }

    public function test_cross_station_equipment_identifiers_are_hidden(): void
    {
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)->get(route('equipment.show', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->get(route('equipment.edit', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->put(route('equipment.update', $foreign), [])->assertNotFound();
        $this->actingAs($this->manager)->delete(route('equipment.destroy', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->get(route('equipment.show', '1'))->assertNotFound();
    }

    public function test_station_less_users_are_sent_to_station_creation_or_the_dashboard_onboarding(): void
    {
        $stationLess = User::factory()->create();
        app(AssignStationTeamRole::class)->handle($stationLess);

        // A station already exists: station-less users join it by invitation, they do not open another one.
        $this->actingAs($stationLess)
            ->get(route('equipment.index'))
            ->assertRedirect(route('dashboard'));

        // Without any active station, a user holding the permission creates the very first one.
        $this->station->update(['archived_at' => now()]);

        $this->actingAs($stationLess->fresh() ?? $stationLess)
            ->get(route('equipment.index'))
            ->assertRedirect(route('stations.create'));

        $this->actingAs(User::factory()->create())
            ->get(route('equipment.index'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_the_index_filters_and_paginates_the_station_catalog(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Caméras']);
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-100', 'name' => 'Sony', 'manufacturer' => 'Sony', 'model' => 'FX9',
            'equipment_category_id' => $category->id, 'current_location_id' => $this->location->id,
        ]);
        EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'AUD-100', 'name' => 'Micro', 'manufacturer' => 'Sennheiser', 'model' => 'MKE',
            'serial_number' => 'SN-FINDME', 'custody_status' => 'checked_out',
        ]);
        EquipmentItem::factory()->for($this->createStation())->create(['asset_tag' => 'CAM-FOREIGN']);
        EquipmentItem::factory()->for($this->station)->count(24)->create(['lifecycle_status' => 'maintenance']);

        $this->actingAs($this->manager)->get(route('equipment.index', ['search' => 'findme']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('equipment/Index')
                ->has('equipment.data', 1)
                ->where('equipment.data.0.asset_tag', 'AUD-100')
                ->where('filters.search', 'findme')
                ->where('canManage', true)
                ->where('checkoutCart.requires_replacement', false)
                ->etc());

        $this->get(route('equipment.index', ['category' => $category->id]))
            ->assertInertia(fn (Assert $page) => $page->has('equipment.data', 1)->where('equipment.data.0.asset_tag', 'CAM-100')->etc());
        $this->get(route('equipment.index', ['location' => $this->location->id]))
            ->assertInertia(fn (Assert $page) => $page->has('equipment.data', 1)->where('equipment.data.0.category.name', 'Caméras')->etc());
        $this->get(route('equipment.index', ['custody' => 'checked_out']))
            ->assertInertia(fn (Assert $page) => $page->has('equipment.data', 1)->where('equipment.data.0.asset_tag', 'AUD-100')->etc());
        $this->get(route('equipment.index', ['lifecycle' => 'maintenance']))
            ->assertInertia(fn (Assert $page) => $page->has('equipment.data', 24)->where('equipment.total', 24)->etc());
        $this->get(route('equipment.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('equipment.data', 24)
                ->where('equipment.total', 26)
                ->where('equipment.last_page', 2)
                ->etc());
    }

    public function test_index_filters_are_validated_against_the_station_and_the_enums(): void
    {
        $foreignCategory = EquipmentCategory::factory()->for($this->createStation())->create();
        $this->actingAs($this->manager)->from(route('equipment.index'));

        $this->get(route('equipment.index', ['lifecycle' => 'exploded', 'custody' => 'lost']))
            ->assertRedirect(route('equipment.index'))
            ->assertSessionHasErrors(['lifecycle', 'custody']);
        $this->get(route('equipment.index', ['category' => $foreignCategory->id]))
            ->assertSessionHasErrors('category');
        $this->get(route('equipment.index', ['location' => 'nowhere']))
            ->assertSessionHasErrors('location');
        $this->get(route('equipment.index', ['search' => str_repeat('a', 256)]))
            ->assertSessionHasErrors('search');

        $this->get(route('equipment.index', ['search' => '  sony  ', 'location' => $this->location->id, 'custody' => 'available']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters', [
                'search' => 'sony',
                'category' => null,
                'location' => (string) $this->location->id,
                'lifecycle' => null,
                'custody' => 'available',
                'without' => null,
                'view' => 'cards',
            ])->etc());
    }

    public function test_equipment_pages_have_server_owned_titles(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['name' => 'Sony FX9']);

        $this->actingAs($this->manager);

        $this->assertStringContainsString('>Matériel - ', $this->headFor(route('equipment.index')));
        $this->assertStringContainsString('>Nouveau matériel - ', $this->headFor(route('equipment.create')));
        $this->assertStringContainsString('>Sony FX9 - ', $this->headFor(route('equipment.show', $equipment)));
        $this->assertStringContainsString('>Modifier Sony FX9 - ', $this->headFor(route('equipment.edit', $equipment)));
        $this->assertStringContainsString('name="robots" content="none"', $this->headFor(route('equipment.index')));
    }

    private function headFor(string $url): string
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));
        $response = $this->get($url, [Header::INERTIA => 'true', Header::VERSION => $version ?? ''])->assertOk();

        return implode("\n", $response->json('props.'.HeadManager::INERTIA_PROP));
    }

    public function test_kit_membership_is_shown_on_catalog_cards(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit caméra ENG']);
        $kit->equipmentItems()->attach($equipment);

        $this->actingAs($this->manager)->get(route('equipment.index'))
            ->assertInertia(fn (Assert $page) => $page->where('equipment.data.0.kits.0.name', 'Kit caméra ENG')->etc());
    }

    public function test_catalog_pages_eager_load_images_kits_and_history_without_lazy_loading(): void
    {
        $kits = Kit::factory()->for($this->station)->count(2)->create();
        $items = EquipmentItem::factory()->for($this->station)->count(3)->create();
        $kits[0]->equipmentItems()->attach([$items[0]->id, $items[1]->id]);
        $kits[1]->equipmentItems()->attach($items[2]->id);

        foreach ([...$items, ...$kits] as $owner) {
            $owner->attachments()->attach(Media::factory()->create([
                'uploaded_by' => $this->manager->id,
                'mime_type' => 'image/jpeg',
            ])->id);
        }

        $startsAt = now()->addDay()->startOfHour();

        foreach (range(1, 2) as $offset) {
            Reservation::factory()->for($this->station)->create([
                'requested_by_id' => $this->manager->id,
                'responsible_user_id' => $this->manager->id,
                'status' => 'approved',
                'starts_at' => $startsAt->addDays($offset * 3),
                'ends_at' => $startsAt->addDays($offset * 3)->addHours(2),
            ])->items()->create(['equipment_item_id' => $items[0]->id]);
        }

        Model::preventLazyLoading();

        try {
            $this->actingAs($this->manager);

            $this->get(route('equipment.index'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('equipment.data', 3)
                    ->whereNot('equipment.data.0.image_url', null)
                    ->whereNot('equipment.data.0.kits.0.image_url', null)
                    ->etc());
            $this->get(route('equipment.show', $items[0]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('bookingReservations', 2)
                    ->has('equipmentItem.reservation_items', 2)
                    ->etc());
            $this->get(route('kits.index'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('kits', 2)
                    ->whereNot('kits.0.equipment_items.0.image_url', null)
                    ->has('equipment', 3)
                    ->etc());
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_history_tabs_respect_the_issue_and_reservation_permissions(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
        ]);
        Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
        ])->items()->create(['equipment_item_id' => $equipment->id]);

        $this->actingAs($this->manager)->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('equipmentItem.issues', 1)
                ->has('equipmentItem.reservation_items', 1)
                ->where('permissions.viewIssues', true)
                ->etc());

        $this->revokeMaterialPermission($this->manager, EquipmentIssuePolicy::VIEW);

        $this->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', true)
                ->missing('equipmentItem.issues')
                ->has('equipmentItem.reservation_items', 1)
                ->where('permissions.viewIssues', false)
                ->etc());

        $planner = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($planner, ReservationPolicy::VIEW);

        $this->actingAs($planner)->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', true)
                ->has('equipmentItem.issues', 1)
                ->missing('equipmentItem.reservation_items')
                ->etc());
    }

    public function test_value_and_warranty_fields_are_stored_in_cents_and_audited(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-VAL',
            'name' => 'Caméra',
            'condition' => 'good',
            'purchase_price' => "9'500,50",
            'replacement_value' => '10500',
            'warranty_until' => '2031-03-15',
            'supplier' => 'Visuals SA',
            'invoice_reference' => 'F-2024-0042',
        ])->assertSessionHasNoErrors();

        $equipment = EquipmentItem::query()->where('asset_tag', 'CAM-VAL')->sole();

        $this->assertSame(950050, $equipment->purchase_price_cents);
        $this->assertSame(1050000, $equipment->replacement_value_cents);
        $this->assertSame('2031-03-15', $equipment->warranty_until?->toDateString());
        $this->assertSame('Visuals SA', $equipment->supplier);
        $this->assertSame('F-2024-0042', $equipment->invoice_reference);

        $created = LedgerEntry::query()->sole()->items->sole()->after_state;
        $this->assertSame(950050, $created['purchase_price_cents']);
        $this->assertSame('2031-03-15', $created['warranty_until']);
        $this->assertSame('Visuals SA', $created['supplier']);

        $this->put(route('equipment.update', $equipment), [
            'asset_tag' => 'CAM-VAL',
            'name' => 'Caméra',
            'condition' => 'good',
            'purchase_price' => '',
            'replacement_value' => '12 000.00',
            'warranty_until' => '',
            'supplier' => '',
            'invoice_reference' => 'F-2024-0042',
        ])->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertNull($equipment->purchase_price_cents);
        $this->assertSame(1200000, $equipment->replacement_value_cents);
        $this->assertNull($equipment->warranty_until);
        $this->assertNull($equipment->supplier);

        $updated = LedgerEntry::query()->latest('sequence')->firstOrFail()->items->sole();
        $this->assertSame(950050, $updated->before_state['purchase_price_cents']);
        $this->assertNull($updated->after_state['purchase_price_cents']);
        $this->assertSame(1200000, $updated->after_state['replacement_value_cents']);

        // A save that does not mention the value fields leaves them untouched.
        $this->put(route('equipment.update', $equipment), [
            'asset_tag' => 'CAM-VAL', 'name' => 'Caméra renommée', 'condition' => 'good',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1200000, $equipment->fresh()?->replacement_value_cents);
    }

    public function test_value_and_warranty_fields_are_validated_in_french(): void
    {
        $this->actingAs($this->manager)->post(route('equipment.store'), [
            'asset_tag' => 'CAM-BAD',
            'name' => 'Caméra',
            'condition' => 'good',
            'purchase_price' => '-5',
            'replacement_value' => '12.345',
            'warranty_until' => '15.03.2031',
            'supplier' => str_repeat('a', 161),
            'invoice_reference' => str_repeat('a', 121),
        ])->assertSessionHasErrors(['purchase_price', 'replacement_value', 'warranty_until', 'supplier', 'invoice_reference']);

        $this->post(route('equipment.store'), [
            'asset_tag' => 'CAM-BAD', 'name' => 'Caméra', 'condition' => 'good', 'purchase_price' => 'cher',
        ])->assertSessionHasErrors('purchase_price');

        $this->assertStringContainsString('prix d’achat', (string) session('errors')->first('purchase_price'));
        $this->assertDatabaseMissing('equipment_items', ['asset_tag' => 'CAM-BAD']);
    }

    public function test_value_fields_are_sent_to_station_managers_only(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-SECRET', 'current_location_id' => $this->location->id,
            'purchase_price_cents' => 950050, 'replacement_value_cents' => 1050000,
            'warranty_until' => '2031-03-15', 'supplier' => 'Visuals SA', 'invoice_reference' => 'F-42',
        ]);
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($equipment);
        $member = $this->createStationMember($this->station, canSelfService: true);
        $fields = EquipmentItem::MANAGER_ONLY_FIELDS;

        $this->assertSame(['purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference'], $fields);
        $this->assertSame([], array_intersect($fields, array_keys($equipment->fresh()?->toArray() ?? [])));

        $this->actingAs($this->manager)->get(route('equipment.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('equipment.data.0.purchase_price_cents', 950050)
                ->where('equipment.data.0.warranty_until', '2031-03-15')
                ->etc());
        $this->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('equipmentItem.purchase_price_cents', 950050)
                ->where('equipmentItem.replacement_value_cents', 1050000)
                ->where('equipmentItem.warranty_until', '2031-03-15')
                ->where('equipmentItem.supplier', 'Visuals SA')
                ->where('equipmentItem.invoice_reference', 'F-42')
                ->etc());
        $this->get(route('equipment.edit', $equipment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('equipmentItem.purchase_price_cents', 950050)
                ->where('currency', 'CHF')
                ->etc());

        $memberPages = [
            route('equipment.index') => 'equipment.data.0',
            route('equipment.index', ['view' => 'list']) => 'equipment.data.0',
            route('equipment.show', $equipment) => 'equipmentItem',
            route('kits.index') => 'kits.0.equipment_items.0',
            route('kits.show', $kit) => 'kit.equipment_items.0',
        ];

        foreach ($memberPages as $url => $path) {
            $response = $this->actingAs($member)->get($url)->assertOk();
            $response->assertInertia(function (Assert $page) use ($fields, $path): void {
                $page->where("{$path}.asset_tag", 'CAM-SECRET');

                foreach ($fields as $field) {
                    $page->missing("{$path}.{$field}");
                }

                $page->etc();
            });
        }

        $jsonEndpoints = [
            route('reservations.availability', [
                'starts_at' => now()->addDay()->toIso8601String(),
                'ends_at' => now()->addDays(2)->toIso8601String(),
            ]),
        ];

        foreach ([$member, $this->manager] as $user) {
            foreach ($jsonEndpoints as $url) {
                $body = (string) $this->actingAs($user)->getJson($url)->assertOk()->getContent();

                $this->assertStringContainsString('CAM-SECRET', $body);

                foreach ([...$fields, 'Visuals SA', 'F-42', '950050', '1050000'] as $needle) {
                    $this->assertStringNotContainsString($needle, $body);
                }
            }
        }

        $scan = (string) $this->actingAs($member)->get(route('scan.equipment.show', $equipment), [
            Header::INERTIA => 'true',
            Header::VERSION => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
        ])->assertOk()->getContent();

        foreach ([...$fields, 'Visuals SA', 'F-42', '950050'] as $needle) {
            $this->assertStringNotContainsString($needle, $scan);
        }
    }

    public function test_the_form_cannot_set_unusable_or_missing_conditions(): void
    {
        $this->actingAs($this->manager);

        foreach (['unusable', 'missing'] as $condition) {
            $this->post(route('equipment.store'), ['asset_tag' => 'CAM-'.$condition, 'name' => 'Caméra', 'condition' => $condition])
                ->assertSessionHasErrors(['condition' => 'Choisissez un état utilisable. Un matériel inutilisable ou manquant se déclare en signalant un problème.']);
        }

        $equipment = EquipmentItem::factory()->for($this->station)->create(['condition' => 'good']);
        $this->put(route('equipment.update', $equipment), ['asset_tag' => $equipment->asset_tag, 'name' => 'Caméra', 'condition' => 'unusable'])
            ->assertSessionHasErrors('condition');
        $this->assertSame('good', $equipment->fresh()?->condition->value);

        $this->get(route('equipment.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conditions', [
                    ['value' => 'good', 'label' => 'Bon'],
                    ['value' => 'worn', 'label' => 'Usé mais utilisable'],
                    ['value' => 'damaged_usable', 'label' => 'Endommagé mais utilisable'],
                ])
                ->etc());

        // An item the issue workflow already marked unusable can still be edited without changing its condition.
        $broken = EquipmentItem::factory()->for($this->station)->inMaintenance()->create(['condition' => 'unusable']);
        $this->get(route('equipment.edit', $broken))
            ->assertInertia(fn (Assert $page) => $page->has('conditions', 4)->where('conditions.3.value', 'unusable')->etc());
        $this->put(route('equipment.update', $broken), ['asset_tag' => $broken->asset_tag, 'name' => 'Renommé', 'condition' => 'unusable'])
            ->assertSessionHasNoErrors();
        $this->put(route('equipment.update', $broken), ['asset_tag' => $broken->asset_tag, 'name' => 'Renommé', 'condition' => 'missing'])
            ->assertSessionHasErrors('condition');
        $this->assertSame('Renommé', $broken->fresh()?->name);
        $this->assertSame('unusable', $broken->fresh()?->condition->value);
    }

    public function test_retiring_an_item_detaches_it_from_its_kit(): void
    {
        [$retiring, $staying] = EquipmentItem::factory()->for($this->station)->count(2)->create()->all();
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit ENG']);
        $kit->equipmentItems()->attach([$retiring->id, $staying->id]);

        $this->actingAs($this->manager)->delete(route('equipment.destroy', $retiring))->assertSessionHasNoErrors();

        $this->assertSame([$staying->id], $kit->equipmentItems()->pluck('equipment_items.id')->all());
        $this->assertSame('retired', $retiring->fresh()?->lifecycle_status->value);

        $entries = LedgerEntry::query()->orderBy('sequence')->get();
        $this->assertSame(['equipment.retired', 'kit.membership_changed'], $entries->map(fn (LedgerEntry $entry): string => $entry->event_type->value)->all());
        $this->assertSame($kit->id, $entries[1]->kit_id);
        $this->assertSame('Matériel retiré du service, sorti du kit : Kit ENG', $entries[1]->summary);
        $this->assertSame($retiring->id, $entries[1]->items->sole()->equipment_item_id);
        $this->assertSame(['kit_id' => $kit->id], $entries[1]->items->sole()->before_state);
        $this->assertSame(['kit_id' => null], $entries[1]->items->sole()->after_state);
    }

    public function test_the_chassis_of_a_vehicle_in_service_cannot_be_retired(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->withLoadout(1)->create(['plate' => 'VD 123 456']);
        $chassis = $vehicle->equipmentItem;

        $this->actingAs($this->manager)->delete(route('equipment.destroy', $chassis))
            ->assertSessionHasErrors(['equipment' => 'Ce matériel est le châssis du véhicule VD 123 456 : archivez le véhicule plutôt que de retirer son châssis.']);

        $this->assertSame('active', $chassis->fresh()?->lifecycle_status->value);
        $this->assertTrue($vehicle->kit()->sole()->equipmentItems()->whereKey($chassis->id)->exists());
        $this->assertSame(0, LedgerEntry::query()->count());

        // Once the vehicle is archived, its chassis can be retired like any other item.
        $vehicle->update(['archived_at' => now()]);

        $this->delete(route('equipment.destroy', $chassis))->assertSessionHasNoErrors();
        $this->assertSame('retired', $chassis->fresh()?->lifecycle_status->value);
    }

    public function test_retirement_is_refused_while_upcoming_reservations_expect_the_item(): void
    {
        $this->station->update(['timezone' => 'Europe/Zurich']);
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($equipment);
        $reservation = Reservation::factory()->for($this->station)->approved()->create([
            'title' => 'Match de samedi',
            'starts_at' => '2031-06-14 08:00:00',
            'ends_at' => '2031-06-15 18:00:00',
        ]);
        $reservation->items()->create(['equipment_item_id' => $equipment->id]);
        $finished = Reservation::factory()->for($this->station)->completed()->create();
        $finished->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'returned']);

        $this->actingAs($this->manager)->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page
                ->has('retirementBlockers', 1)
                ->where('retirementBlockers.0.id', $reservation->id)
                ->where('retirementBlockers.0.title', 'Match de samedi')
                ->etc());

        $this->from(route('equipment.show', $equipment))
            ->delete(route('equipment.destroy', $equipment))
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasErrors(['equipment' => 'Ce matériel est encore prévu dans 1 réservation à venir : « Match de samedi » (du 14.06.2031). Retirez-le de ces réservations ou annulez-les avant de le retirer du service.']);

        $this->assertSame('active', $equipment->fresh()?->lifecycle_status->value);
        $this->assertTrue($kit->equipmentItems()->exists());
        $this->assertSame(0, LedgerEntry::query()->count());

        $reservation->update(['status' => 'cancelled']);

        $this->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page->where('retirementBlockers', [])->etc());
        $this->delete(route('equipment.destroy', $equipment))->assertSessionHasNoErrors();
        $this->assertSame('retired', $equipment->fresh()?->lifecycle_status->value);

        // Colleagues who cannot retire never receive the list.
        $other = EquipmentItem::factory()->for($this->station)->create();
        $pending = Reservation::factory()->for($this->station)->create();
        $pending->items()->create(['equipment_item_id' => $other->id]);
        $this->actingAs($this->createStationMember($this->station))->get(route('equipment.show', $other))
            ->assertInertia(fn (Assert $page) => $page->where('retirementBlockers', [])->where('permissions.retire', false)->etc());

        $show = (string) file_get_contents(resource_path('js/pages/equipment/Show.vue'));
        $this->assertStringContainsString('Retrait impossible : ce matériel est encore réservé', $show);
        $this->assertStringContainsString('v-for="blocker in retirementBlockers"', $show);
    }

    public function test_a_manager_reactivates_a_retired_item(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->retired()->create(['asset_tag' => 'CAM-BACK']);
        $member = $this->createStationMember($this->station);

        $this->actingAs($member)->post(route('equipment.reactivate', $equipment))->assertForbidden();
        $this->actingAs($this->manager)->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.reactivate', true)->where('retirementBlockers', [])->etc());

        $this->from(route('equipment.show', $equipment))
            ->post(route('equipment.reactivate', $equipment))
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Matériel réactivé.']);

        $fresh = $equipment->fresh();
        $entry = LedgerEntry::query()->sole();

        $this->assertSame('active', $fresh?->lifecycle_status->value);
        $this->assertNull($fresh?->retired_at);
        $this->assertSame('equipment.returned_to_service', $entry->event_type->value);
        $this->assertSame('Matériel réactivé : CAM-BACK', $entry->summary);
        $this->assertSame('retired', $entry->items->sole()->before_state['lifecycle_status']);
        $this->assertSame('active', $entry->items->sole()->after_state['lifecycle_status']);
        $this->assertNull($entry->items->sole()->after_state['retired_at']);

        $this->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page->where('permissions.reactivate', false)->etc());
        $this->from(route('equipment.show', $equipment))
            ->post(route('equipment.reactivate', $equipment))
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasErrors(['equipment' => 'Seul un matériel retiré du service peut être réactivé.']);
        $this->assertSame(1, LedgerEntry::query()->count());

        $foreign = EquipmentItem::factory()->for($this->createStation())->retired()->create();
        $this->post(route('equipment.reactivate', $foreign))->assertNotFound();
        $this->assertSame('retired', $foreign->fresh()?->lifecycle_status->value);

        $retired = EquipmentItem::factory()->for($this->station)->retired()->create();
        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::RETIRE);
        $this->actingAs($this->manager)->post(route('equipment.reactivate', $retired))->assertForbidden();

        $show = (string) file_get_contents(resource_path('js/pages/equipment/Show.vue'));
        $this->assertStringContainsString('EquipmentItemController.reactivate(', $show);
        $this->assertStringContainsString('Réactiver le', $show);
    }

    public function test_an_item_retired_as_unusable_needs_a_usable_condition_before_reactivation(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->retired()->create(['condition' => 'unusable']);

        $this->actingAs($this->manager)
            ->from(route('equipment.show', $equipment))
            ->post(route('equipment.reactivate', $equipment))
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasErrors(['equipment' => 'Ce matériel est marqué inutilisable ou manquant : corrigez d’abord son état (« Modifier ») avant de le réactiver.']);

        $this->assertSame('retired', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame(0, LedgerEntry::query()->count());

        // The edit form keeps the current condition and offers the usable ones, so the manager can fix it first.
        $this->put(route('equipment.update', $equipment), [
            'asset_tag' => $equipment->asset_tag, 'name' => $equipment->name, 'condition' => 'worn',
        ])->assertSessionHasNoErrors();
        $this->post(route('equipment.reactivate', $equipment))->assertSessionHasNoErrors();

        $this->assertSame('active', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame('worn', $equipment->fresh()?->condition->value);
    }

    public function test_asset_tags_are_unique_across_the_equipment_and_the_kits_of_the_station(): void
    {
        Kit::factory()->for($this->station)->create(['asset_tag' => 'TAG-KIT']);
        Kit::factory()->for($this->createStation())->create(['asset_tag' => 'TAG-FOREIGN']);
        $this->actingAs($this->manager);

        $this->post(route('equipment.store'), ['asset_tag' => 'TAG-KIT', 'name' => 'Caméra', 'condition' => 'good'])
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par un kit de la station.']);
        $this->post(route('equipment.store'), ['asset_tag' => 'TAG-FOREIGN', 'name' => 'Caméra', 'condition' => 'good'])
            ->assertSessionHasNoErrors();

        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-1']);
        $this->put(route('equipment.update', $equipment), ['asset_tag' => 'TAG-KIT', 'name' => 'Caméra', 'condition' => 'good'])
            ->assertSessionHasErrors('asset_tag');
        $this->assertSame('CAM-1', $equipment->fresh()?->asset_tag);

        // A collision that predates the rule does not lock the item: it stays editable until its tag changes.
        $legacy = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LEGACY']);
        Kit::factory()->for($this->station)->create(['asset_tag' => 'LEGACY']);
        $this->put(route('equipment.update', $legacy), ['asset_tag' => 'LEGACY', 'name' => 'Toujours modifiable', 'condition' => 'good'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Toujours modifiable', $legacy->fresh()?->name);
    }

    public function test_asset_tags_are_unique_regardless_of_case(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001']);
        Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-ENG']);
        $this->actingAs($this->manager);

        $this->post(route('equipment.store'), ['asset_tag' => 'cam-001', 'name' => 'Caméra', 'condition' => 'good'])
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par le matériel CAM-001 de la station (majuscules et minuscules ne sont pas distinguées).']);
        $this->post(route('equipment.store'), ['asset_tag' => 'Kit-Eng', 'name' => 'Caméra', 'condition' => 'good'])
            ->assertSessionHasErrors(['asset_tag' => 'Cet identifiant est déjà utilisé par un kit de la station.']);
        $this->assertSame(1, EquipmentItem::query()->count());

        // An item may change the case of its own tag.
        $this->put(route('equipment.update', $camera), ['asset_tag' => 'Cam-001', 'name' => 'Caméra', 'condition' => 'good'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Cam-001', $camera->fresh()?->asset_tag);
    }

    public function test_form_options_keep_the_inactive_category_and_location_of_the_item(): void
    {
        $active = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Audio']);
        $inactiveCategory = EquipmentCategory::factory()->for($this->station)->create(['name' => 'Bandes', 'is_active' => false]);
        EquipmentCategory::factory()->for($this->station)->create(['name' => 'Zip', 'is_active' => false]);
        $inactiveLocation = Location::factory()->for($this->station)->create(['name' => 'Ancien dépôt', 'is_active' => false]);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'equipment_category_id' => $inactiveCategory->id,
            'current_location_id' => $inactiveLocation->id,
        ]);

        $this->actingAs($this->manager)->get(route('equipment.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories', [['id' => $active->id, 'name' => 'Audio', 'is_active' => true]])
                ->where('locations', [['id' => $this->location->id, 'name' => 'Main cage', 'is_active' => true]])
                ->etc());

        $this->get(route('equipment.edit', $equipment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories', [
                    ['id' => $active->id, 'name' => 'Audio', 'is_active' => true],
                    ['id' => $inactiveCategory->id, 'name' => 'Bandes', 'is_active' => false],
                ])
                ->where('locations', [
                    ['id' => $inactiveLocation->id, 'name' => 'Ancien dépôt', 'is_active' => false],
                    ['id' => $this->location->id, 'name' => 'Main cage', 'is_active' => true],
                ])
                ->etc());

        // The catalogue filters list every category and location so that such items can still be found.
        $this->get(route('equipment.index', ['category' => $inactiveCategory->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories', 3)
                ->where('categories.1', ['id' => $inactiveCategory->id, 'name' => 'Bandes', 'is_active' => false])
                ->has('equipment.data', 1)
                ->etc());

        $form = (string) file_get_contents(resource_path('js/pages/equipment/Form.vue'));
        $this->assertStringContainsString('(inactif)', $form);
        $this->assertStringContainsString('Valeur et garantie', $form);
        $this->assertStringContainsString('name="purchase_price"', $form);
    }

    public function test_the_index_hides_retired_equipment_and_filters_items_without_category_or_location(): void
    {
        $category = EquipmentCategory::factory()->for($this->station)->create();
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'A-FULL', 'equipment_category_id' => $category->id, 'current_location_id' => $this->location->id]);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'B-NOCAT', 'current_location_id' => $this->location->id]);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'C-NOLOC', 'equipment_category_id' => $category->id]);
        EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'D-NONE']);
        EquipmentItem::factory()->for($this->station)->retired()->create(['asset_tag' => 'E-RETIRED']);
        $tags = fn (array $query): array => $this->get(route('equipment.index', $query))
            ->assertOk()
            ->viewData('page')['props']['equipment']['data'];
        $this->actingAs($this->manager);

        $this->assertSame(['A-FULL', 'B-NOCAT', 'C-NOLOC', 'D-NONE'], array_column($tags([]), 'asset_tag'));
        $this->assertSame(['A-FULL', 'B-NOCAT', 'C-NOLOC', 'D-NONE', 'E-RETIRED'], array_column($tags(['lifecycle' => 'all']), 'asset_tag'));
        $this->assertSame(['E-RETIRED'], array_column($tags(['lifecycle' => 'retired']), 'asset_tag'));
        $this->assertSame(['B-NOCAT', 'D-NONE'], array_column($tags(['without' => 'category']), 'asset_tag'));
        $this->assertSame(['C-NOLOC', 'D-NONE'], array_column($tags(['without' => 'location']), 'asset_tag'));
        $this->assertSame(['D-NONE'], array_column($tags(['without' => 'both']), 'asset_tag'));
        $this->assertSame(['B-NOCAT', 'D-NONE'], array_column($tags(['without' => 'category', 'category' => $category->id]), 'asset_tag'));

        $this->get(route('equipment.index', ['without' => 'category', 'view' => 'list', 'lifecycle' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('without', 'category')
                ->where('filters.without', 'category')
                ->where('filters.view', 'list')
                ->where('filters.lifecycle', 'all')
                ->where('filters.category', null)
                ->etc());

        $this->from(route('equipment.index'))->get(route('equipment.index', ['view' => 'mosaic']))
            ->assertSessionHasErrors('view');

        // An unknown "without" value is ignored, so an outdated link still opens the catalogue.
        $this->get(route('equipment.index', ['without' => 'everything']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('without', null)
                ->where('filters.without', null)
                ->where('equipment.total', 4)
                ->etc());

        $page = (string) file_get_contents(resource_path('js/pages/equipment/Index.vue'));

        foreach (['Sans catégorie', 'Sans emplacement', 'En service (hors retirés)', 'Tout, retirés inclus', "changeView('list')", 'Liste compacte du matériel', '<SimplePagination'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
    }

    public function test_the_list_view_is_paginated_and_keeps_its_filters(): void
    {
        EquipmentItem::factory()->for($this->station)->count(30)->create(['lifecycle_status' => 'maintenance']);

        $this->actingAs($this->manager)->get(route('equipment.index', ['view' => 'list', 'lifecycle' => 'maintenance']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('equipment.data', 24)
                ->where('equipment.last_page', 2)
                ->where('equipment.next_page_url', fn (string $url): bool => str_contains($url, 'view=list') && str_contains($url, 'lifecycle=maintenance') && str_contains($url, 'page=2'))
                ->etc());
    }

    public function test_the_detail_page_offers_return_to_service_for_unavailable_equipment(): void
    {
        $inMaintenance = EquipmentItem::factory()->for($this->station)->inMaintenance()->create();
        $active = EquipmentItem::factory()->for($this->station)->create();
        Location::factory()->for($this->station)->create(['name' => 'Fermé', 'is_active' => false]);

        $this->actingAs($this->manager)->get(route('equipment.show', $inMaintenance))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.returnToService', Gate::forUser($this->manager)->allows('returnToService', [EquipmentIssue::class, $inMaintenance]))
                ->where('permissions.returnToService', true)
                ->where('serviceLocations', [['id' => $this->location->id, 'name' => 'Main cage']])
                ->etc());
        $this->get(route('equipment.show', $active))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.returnToService', Gate::forUser($this->manager)->allows('returnToService', [EquipmentIssue::class, $active]))
                ->where('serviceLocations', [])
                ->etc());
        $this->actingAs($this->createStationMember($this->station))->get(route('equipment.show', $inMaintenance))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.returnToService', false)
                ->where('serviceLocations', [])
                ->etc());

        $show = (string) file_get_contents(resource_path('js/pages/equipment/Show.vue'));
        $this->assertStringContainsString('<ReturnToServiceDialog', $show);
        $this->assertStringContainsString('v-if="permissions.returnToService"', $show);
        $this->assertStringContainsString('<WarrantyBadge', $show);
    }
}
