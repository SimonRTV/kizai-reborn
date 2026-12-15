<?php

namespace Tests\Feature;

use App\Actions\Checkouts\CheckoutCart;
use App\Enums\ReservationStatus;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

/**
 * A van leaves without its blocked FITTED items (maintenance, missing, retired, waiting for inspection) instead of
 * staying at the depot; only its chassis, or a booking conflict on any member, keeps it back. Flight cases and
 * other indivisible kits stay all-or-none.
 */
class VehicleLoadoutLeftOutTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private const SAFE_KEYS = ['asset_tag', 'equipment_item_id', 'expected_back_on', 'name', 'reason', 'reason_label', 'vehicle_plate'];

    private Station $station;

    private User $manager;

    private User $crew;

    private User $otherCrew;

    private Location $garage;

    private Vehicle $van;

    private EquipmentItem $camera;

    private EquipmentItem $microphone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Notification::fake();
        $this->setUpStationPermissions();
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->station = $this->createStation(['name' => 'Studio Nord', 'timezone' => 'Europe/Zurich']);
        $this->manager = $this->createStationMember($this->station, 'manager', userAttributes: ['name' => 'Manon Responsable']);
        $this->crew = $this->createStationMember($this->station, canAutoApprove: true, canSelfService: true, userAttributes: ['name' => 'Équipe A']);
        $this->otherCrew = $this->createStationMember($this->station, canSelfService: true, userAttributes: ['name' => 'Équipe B']);
        $this->garage = Location::factory()->for($this->station)->create(['name' => 'Garage']);
        $this->van = Vehicle::factory()->for($this->station)->withLoadout(2)->create(['plate' => 'VD 100']);
        $this->van->load(['kit.equipmentItems', 'equipmentItem']);
        $this->van->equipmentItem->update(['asset_tag' => 'VAN-01', 'name' => 'Car régie']);
        $fitted = $this->van->kit?->equipmentItems->reject(fn (EquipmentItem $item): bool => $item->id === $this->van->equipment_item_id)->values();
        $this->assertCount(2, $fitted ?? []);
        $this->camera = $fitted[0];
        $this->camera->update(['asset_tag' => 'CAM-VAN', 'name' => 'Caméra HDC-3500']);
        $this->microphone = $fitted[1];
        $this->microphone->update(['asset_tag' => 'MIC-VAN', 'name' => 'Micro plateau']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_search_offers_a_van_whose_fitted_item_is_in_maintenance_with_a_warning(): void
    {
        $this->sendToMaintenance($this->camera, '2026-12-15');

        $response = $this->actingAs($this->crew)
            ->getJson(route('reservations.availability', [
                'starts_at' => '2026-12-12 08:00',
                'ends_at' => '2026-12-12 18:00',
                'kit_ids' => [$this->van->kit_id],
            ]))
            ->assertOk();

        $van = collect($response->json('vehicles'))->firstWhere('plate', 'VD 100');
        $this->assertTrue($van['available']);
        $this->assertNull($van['reason']);
        $this->assertSame('Dotation incomplète : CAM-VAN Caméra HDC-3500 en maintenance (retour prévu le 15.12.2026) — le véhicule partira sans.', $van['warning']);
        $this->assertSame([[
            'equipment_item_id' => $this->camera->id,
            'asset_tag' => 'CAM-VAN',
            'name' => 'Caméra HDC-3500',
            'reason' => 'maintenance',
            'reason_label' => 'en maintenance',
            'expected_back_on' => '2026-12-15',
            'vehicle_plate' => 'VD 100',
        ]], $van['left_out_fitted_items']);
        $this->assertSame([], $response->json('unavailable_kits'));
        $this->assertStringNotContainsString('Capteur fissuré', $response->getContent() ?: '');
        $this->assertStringNotContainsString('Sony Service', $response->getContent() ?: '');
    }

    public function test_a_blocked_chassis_still_keeps_the_van_at_the_depot(): void
    {
        $this->van->equipmentItem->update(['lifecycle_status' => 'maintenance']);

        $van = collect($this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00']))
            ->json('vehicles'))->firstWhere('plate', 'VD 100');
        $this->assertFalse($van['available']);
        $this->assertSame('En maintenance.', $van['reason']);
        $this->assertSame([], $van['left_out_fitted_items']);

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasErrors(['equipment_item_ids' => "Le matériel VAN-01 (kit « {$this->van->kit?->name} ») ne peut pas être réservé pour cette période : en maintenance."]);
        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_a_booking_conflict_on_a_fitted_item_still_keeps_the_van_at_the_depot(): void
    {
        // Older data: the fitted camera booked on its own by another crew.
        $other = $this->reservation($this->otherCrew, 'approved', ['title' => 'Autre tournage']);
        $other->items()->create(['equipment_item_id' => $this->camera->id]);

        $van = collect($this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00']))
            ->json('vehicles'))->firstWhere('plate', 'VD 100');
        $this->assertFalse($van['available']);
        $this->assertSame('Dotation incomplète : CAM-VAN est réservé ailleurs.', $van['reason']);

        // The conflict leaves the booking waiting for a manager's override.
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->where('title', 'Match de samedi')->sole();
        $this->assertSame(ReservationStatus::Requested, $reservation->status);
        $this->assertContains($this->camera->id, $reservation->items()->pluck('equipment_item_id')->all());
        $this->actingAs($this->manager)->post(route('reservations.approve', $reservation))
            ->assertSessionHasErrors('conflict_override_reason');
    }

    public function test_a_fitted_item_both_booked_elsewhere_and_in_maintenance_is_left_out(): void
    {
        // It cannot travel whoever booked it: the van leaves without it instead of the booking being refused.
        $other = $this->reservation($this->otherCrew, 'approved', ['title' => 'Autre tournage']);
        $other->items()->create(['equipment_item_id' => $this->camera->id]);
        $this->sendToMaintenance($this->camera);

        $van = collect($this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00']))
            ->json('vehicles'))->firstWhere('plate', 'VD 100');
        $this->assertTrue($van['available']);
        $this->assertSame(['CAM-VAN'], array_column($van['left_out_fitted_items'], 'asset_tag'));

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->where('title', 'Match de samedi')->sole();
        $this->assertSame(ReservationStatus::Approved, $reservation->status);
        $this->assertEqualsCanonicalizing([$this->van->equipment_item_id, $this->microphone->id], $reservation->items()->pluck('equipment_item_id')->all());
    }

    public function test_flight_cases_stay_all_or_none(): void
    {
        $case = Kit::factory()->for($this->station)->indivisible()->create(['name' => 'Valise drone']);
        $drone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'DRN-01', 'lifecycle_status' => 'maintenance']);
        $battery = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'BAT-01']);
        $case->equipmentItems()->attach([$drone->id, $battery->id]);

        $response = $this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00', 'kit_ids' => [$case->id]]));
        $this->assertSame([$case->id], $response->json('unavailable_kit_ids'));

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$case->id]]))
            ->assertSessionHasErrors(['equipment_item_ids' => 'Le matériel DRN-01 (kit « Valise drone ») ne peut pas être réservé pour cette période : en maintenance.']);

        $cart = app(CheckoutCart::class);
        $snapshot = $cart->snapshot($this->station, ['station_id' => $this->station->id, 'equipment_item_ids' => [], 'kit_ids' => [$case->id]], now()->addDay());
        $this->assertSame(0, $snapshot['available_count']);
        $this->assertFalse(collect($snapshot['items'])->firstWhere('id', $drone->id)['left_out']);
        $this->assertSame([$case->id], $cart->incompleteIndivisibleKitIds($snapshot, $this->station));
    }

    public function test_booking_a_van_leaves_its_blocked_fitted_items_out_and_records_them(): void
    {
        $this->sendToMaintenance($this->camera);

        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Réservation enregistrée. Le véhicule VD 100 part sans : CAM-VAN Caméra HDC-3500 en maintenance.']);

        $reservation = Reservation::query()->sole();
        $this->assertSame(ReservationStatus::Approved, $reservation->status);
        $this->assertSame($this->van->id, $reservation->vehicle_id);
        $this->assertEqualsCanonicalizing([$this->van->equipment_item_id, $this->microphone->id], $reservation->items()->pluck('equipment_item_id')->all());
        $leftOut = LedgerEntry::query()->where('event_type', 'reservation.created')->sole()->payload['left_out_fitted_items'];
        $this->assertSame([[
            'equipment_item_id' => $this->camera->id,
            'asset_tag' => 'CAM-VAN',
            'name' => 'Caméra HDC-3500',
            'reason' => 'maintenance',
            'reason_label' => 'en maintenance',
            'expected_back_on' => null,
            'vehicle_plate' => 'VD 100',
        ]], $leftOut);

        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.left_out_fitted_items.0.asset_tag', 'CAM-VAN')
                ->where('reservation.left_out_fitted_items.0.reason_label', 'en maintenance')
                ->count('reservation.left_out_fitted_items', 1));
    }

    public function test_editing_a_van_booking_adds_back_an_available_item_and_drops_a_newly_blocked_one(): void
    {
        $this->sendToMaintenance($this->camera);
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();
        $microphoneLineId = $reservation->items()->where('equipment_item_id', $this->microphone->id)->value('id');

        // The camera is back from maintenance: the next save books it again.
        $this->camera->update(['lifecycle_status' => 'active']);
        EquipmentIssue::query()->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->actingAs($this->manager)
            ->put(route('reservations.update', $reservation), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Réservation mise à jour.']);
        $this->assertEqualsCanonicalizing($this->van->kit?->equipmentItems->modelKeys(), $reservation->items()->pluck('equipment_item_id')->all());
        $this->assertSame($microphoneLineId, $reservation->items()->where('equipment_item_id', $this->microphone->id)->value('id'));
        $this->assertArrayNotHasKey('left_out_fitted_items', LedgerEntry::query()->where('event_type', 'reservation.updated')->latest('sequence')->firstOrFail()->payload);
        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('reservation.left_out_fitted_items', []));

        // The microphone went missing meanwhile: saving does not fail, it is dropped and recorded.
        $this->microphone->update(['lifecycle_status' => 'missing']);
        $this->actingAs($this->manager)
            ->put(route('reservations.update', $reservation), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Réservation mise à jour. Le véhicule VD 100 part sans : MIC-VAN Micro plateau manquant.']);
        $this->assertNotContains($this->microphone->id, $reservation->items()->pluck('equipment_item_id')->all());
        $payload = LedgerEntry::query()->where('event_type', 'reservation.updated')->latest('sequence')->firstOrFail()->payload;
        $this->assertSame(['MIC-VAN'], array_column($payload['left_out_fitted_items'], 'asset_tag'));
        $this->assertSame('missing', $payload['left_out_fitted_items'][0]['reason']);
    }

    public function test_the_approval_request_tells_the_managers_what_the_van_leaves_without(): void
    {
        $this->sendToMaintenance($this->camera, '2026-12-15');

        $this->actingAs($this->otherCrew)
            ->post(route('reservations.store'), $this->payload(['responsible_user_id' => $this->otherCrew->id, 'kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Requested, Reservation::query()->sole()->status);
        $this->assertSame(
            ['[Studio Nord] Équipe B demande « Match de samedi ». Le véhicule VD 100 part sans : CAM-VAN Caméra HDC-3500 en maintenance (retour prévu le 15.12.2026).'],
            $this->notificationsFor($this->manager)->pluck('data.body')->all(),
        );
    }

    public function test_a_van_booking_stays_approvable_when_a_booked_fitted_item_broke_since(): void
    {
        $this->actingAs($this->otherCrew)
            ->post(route('reservations.store'), $this->payload(['responsible_user_id' => $this->otherCrew->id, 'kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();
        $this->assertSame(ReservationStatus::Requested, $reservation->status);
        $this->sendToMaintenance($this->camera, '2026-12-20');

        $this->actingAs($this->manager)
            ->post(route('reservations.approve', $reservation))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Réservation approuvée. Le véhicule VD 100 part sans : CAM-VAN Caméra HDC-3500 en maintenance (retour prévu le 20.12.2026).']);

        // Kept and flagged: the camera may still be repaired before the handover.
        $this->assertSame(ReservationStatus::Approved, $reservation->fresh()?->status);
        $this->assertSame('reserved', $reservation->items()->where('equipment_item_id', $this->camera->id)->sole()->status->value);
        $approval = LedgerEntry::query()->where('event_type', 'reservation.approved')->sole();
        $this->assertSame(['CAM-VAN'], array_column($approval->payload['left_out_fitted_items'], 'asset_tag'));
        $this->assertSame('2026-12-20', $approval->payload['left_out_fitted_items'][0]['expected_back_on']);
        $this->assertSame(
            ['[Studio Nord] Manon Responsable a approuvé « Match de samedi ». Le véhicule VD 100 part sans : CAM-VAN Caméra HDC-3500 en maintenance (retour prévu le 20.12.2026).'],
            $this->notificationsFor($this->otherCrew)->filter(fn (DatabaseNotification $notification): bool => $notification->data['kind'] === 'reservation_status_changed')->pluck('data.body')->values()->all(),
        );
        $this->actingAs($this->otherCrew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('reservation.left_out_fitted_items.0.asset_tag', 'CAM-VAN'));
    }

    public function test_the_van_is_handed_over_without_a_fitted_item_that_cannot_leave(): void
    {
        $reservation = $this->reservation($this->crew, 'approved', ['vehicle_id' => $this->van->id]);
        $lines = $this->vanLines($reservation);
        $this->sendToMaintenance($this->camera);
        $handover = fn (array $lineIds): array => ['items' => array_map(fn (int $id): array => ['reservation_item_id' => $id, 'condition' => 'good', 'notes' => 'OK'], $lineIds)];

        $this->actingAs($this->manager)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('reservation.items', fn (Collection $items): bool => $items
                ->firstWhere('id', $lines[$this->camera->id]->id)['left_behind_reason'] === 'Laissé au dépôt, le véhicule part sans : en maintenance.'
                && $items->firstWhere('id', $lines[$this->microphone->id]->id)['left_behind_reason'] === null));

        // The rest of the loadout still moves whole.
        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $handover([$lines[$this->van->equipment_item_id]->id]))
            ->assertSessionHasErrors(['items' => 'La dotation du véhicule VD 100 se remet en entier : enregistrez aussi l’état de MIC-VAN (déclarez inutilisable ou manquant ce qui ne part pas).']);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), $handover([$lines[$this->van->equipment_item_id]->id, $lines[$this->microphone->id]->id]))
            ->assertSessionHasNoErrors();

        $cameraLine = $lines[$this->camera->id]->fresh();
        $this->assertSame('not_issued', $cameraLine?->status->value);
        $this->assertSame('Laissé au dépôt, le véhicule part sans : en maintenance.', $cameraLine?->not_issued_reason);
        $this->assertSame('maintenance', $this->camera->fresh()?->lifecycle_status->value);
        $this->assertSame('issued', $lines[$this->van->equipment_item_id]->fresh()?->status->value);
        $this->assertSame('issued', $lines[$this->microphone->id]->fresh()?->status->value);
        $this->assertSame(ReservationStatus::CheckedOut, $reservation->fresh()?->status);
        $notIssued = LedgerEntry::query()->where('event_type', 'equipment.updated')->where('reservation_id', $reservation->id)->sole();
        $this->assertSame(['CAM-VAN'], array_column($notIssued->payload['left_out_fitted_items'], 'asset_tag'));

        // The return (and its inspection) is all-or-none over the lines actually issued.
        $this->actingAs($this->crew)->post(route('reservations.returns.store', $reservation), ['items' => array_map(fn (int $id): array => [
            'reservation_item_id' => $id, 'condition' => 'good', 'notes' => 'Retour', 'location_id' => $this->garage->id,
        ], [$lines[$this->van->equipment_item_id]->id, $lines[$this->microphone->id]->id])])
            ->assertSessionHasNoErrors();
        $this->assertSame('return_reported', $lines[$this->microphone->id]->fresh()?->status->value);
        $this->assertSame('not_issued', $cameraLine?->fresh()?->status->value);

        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('reservation.left_out_fitted_items.0.asset_tag', 'CAM-VAN'));
    }

    public function test_a_qr_checkout_takes_the_van_without_its_fitted_item_in_maintenance(): void
    {
        $this->sendToMaintenance($this->camera);
        $reservation = $this->qrCheckout();

        $this->assertSame(ReservationStatus::CheckedOut, $reservation->status);
        $this->assertSame($this->van->id, $reservation->vehicle_id);
        // In maintenance with no expected return: left out of the booking itself.
        $this->assertEqualsCanonicalizing([$this->van->equipment_item_id, $this->microphone->id], $reservation->items()->pluck('equipment_item_id')->all());
        $this->assertSame(['issued'], $reservation->items()->distinct()->pluck('status')->map(fn ($status) => $status->value)->all());
    }

    public function test_a_qr_checkout_records_a_fitted_item_overdue_from_maintenance_as_not_issued(): void
    {
        // Expected back yesterday, still in maintenance: bookable for the period, but it cannot leave now.
        $this->sendToMaintenance($this->camera, '2026-12-09');
        $reservation = $this->qrCheckout();

        $this->assertSame(ReservationStatus::CheckedOut, $reservation->status);
        $cameraLine = $reservation->items()->where('equipment_item_id', $this->camera->id)->sole();
        $this->assertSame('not_issued', $cameraLine->status->value);
        $this->assertSame('Laissé au dépôt, le véhicule part sans : en maintenance (retour prévu le 09.12.2026).', $cameraLine->not_issued_reason);
        $this->assertSame('issued', $reservation->items()->where('equipment_item_id', $this->microphone->id)->sole()->status->value);
    }

    public function test_members_only_learn_the_tag_the_name_and_a_generic_reason(): void
    {
        $this->sendToMaintenance($this->camera, '2026-12-15');
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();

        $pages = [
            $this->actingAs($this->otherCrew)->get(route('vehicles.index')),
            $this->actingAs($this->otherCrew)->get(route('kits.index')),
            $this->actingAs($this->crew)->get(route('reservations.show', $reservation)),
        ];

        foreach ($pages as $page) {
            $page->assertOk();
            $this->assertStringNotContainsString('Capteur fissuré', (string) $page->getContent());
            $this->assertStringNotContainsString('Sony Service', (string) $page->getContent());
        }

        $pages[2]->assertInertia(fn (Assert $page) => $page->where('reservation.left_out_fitted_items.0', fn (Collection $item): bool => $item->keys()->sort()->values()->all() === self::SAFE_KEYS));
    }

    public function test_the_fleet_board_and_the_kits_list_show_the_van_available_without_its_blocked_fitted_items(): void
    {
        $this->sendToMaintenance($this->camera, '2026-12-15');
        $this->microphone->update(['custody_status' => 'pending_inspection']);

        $this->actingAs($this->manager)->get(route('vehicles.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicles.0.status', 'available')
                ->where('vehicles.0.left_out_fitted_items.0.asset_tag', 'CAM-VAN')
                ->where('vehicles.0.left_out_fitted_items.0.expected_back_on', '2026-12-15')
                ->where('vehicles.0.left_out_fitted_items.1.asset_tag', 'MIC-VAN')
                ->where('vehicles.0.left_out_fitted_items.1.reason_label', 'en attente d’inspection'));
        $this->actingAs($this->manager)->get(route('vehicles.show', $this->van))
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicle.status', 'available')
                ->count('vehicle.left_out_fitted_items', 2));
        $this->actingAs($this->crew)->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kits.0.id', $this->van->kit_id)
                ->where('kits.0.left_out_fitted_items', fn (Collection $items): bool => $items->pluck('asset_tag')->all() === ['CAM-VAN', 'MIC-VAN']));

        $snapshot = app(CheckoutCart::class)->snapshot($this->station, ['station_id' => $this->station->id, 'equipment_item_ids' => [], 'kit_ids' => [$this->van->kit_id]], now()->addDay());
        $this->assertSame([$this->van->equipment_item_id], $snapshot['available_item_ids']);
        $this->assertSame('Reste au dépôt : en attente d’inspection — le véhicule part sans.', collect($snapshot['items'])->firstWhere('id', $this->microphone->id)['unavailable_reason']);
        $this->assertSame([], app(CheckoutCart::class)->incompleteIndivisibleKitIds($snapshot, $this->station));
    }

    public function test_competing_van_requests_stay_overridable_when_a_fitted_item_goes_into_maintenance(): void
    {
        foreach (['Tournage A', 'Tournage B'] as $title) {
            $this->actingAs($this->otherCrew)
                ->post(route('reservations.store'), $this->payload(['title' => $title, 'responsible_user_id' => $this->otherCrew->id, 'kit_ids' => [$this->van->kit_id]]))
                ->assertSessionHasNoErrors();
        }
        $first = Reservation::query()->where('title', 'Tournage A')->sole();
        $this->sendToMaintenance($this->camera);

        // The chassis conflict still needs a manager's reason, the camera in maintenance no longer gets in the way.
        $this->actingAs($this->manager)->post(route('reservations.approve', $first))
            ->assertSessionHasErrors('conflict_override_reason');
        $this->actingAs($this->manager)->post(route('reservations.approve', $first), ['conflict_override_reason' => 'Tournage B se partagera le véhicule'])
            ->assertSessionHasNoErrors();
        $this->assertSame(ReservationStatus::Approved, $first->fresh()?->status);

        // A further request for the same van and period is filed, waiting for an override, without the camera.
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['title' => 'Tournage C', 'kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $third = Reservation::query()->where('title', 'Tournage C')->sole();
        $this->assertSame(ReservationStatus::Requested, $third->status);
        $this->assertEqualsCanonicalizing([$this->van->equipment_item_id, $this->microphone->id], $third->items()->pluck('equipment_item_id')->all());

        $van = collect($this->actingAs($this->crew)
            ->getJson(route('reservations.availability', ['starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-12 18:00']))
            ->json('vehicles'))->firstWhere('plate', 'VD 100');
        $this->assertFalse($van['available']);
        $this->assertSame('Déjà réservé pour cette période.', $van['reason']);
    }

    public function test_the_qr_cart_keeps_the_van_back_when_a_fitted_item_waiting_for_inspection_is_booked_elsewhere(): void
    {
        $this->microphone->update(['custody_status' => 'pending_inspection']);
        $other = $this->reservation($this->otherCrew, 'approved', ['starts_at' => now()->addHours(2), 'ends_at' => now()->addHours(8)]);
        $other->items()->create(['equipment_item_id' => $this->microphone->id]);

        $cart = app(CheckoutCart::class);
        $snapshot = $cart->snapshot($this->station, ['station_id' => $this->station->id, 'equipment_item_ids' => [], 'kit_ids' => [$this->van->kit_id]], now()->addDay());
        $microphone = collect($snapshot['items'])->firstWhere('id', $this->microphone->id);
        $this->assertFalse($microphone['left_out']);
        $this->assertSame('Inspection du retour en attente.', $microphone['unavailable_reason']);
        $this->assertSame([$this->van->kit_id], $cart->incompleteIndivisibleKitIds($snapshot, $this->station));
    }

    public function test_packing_a_van_by_its_loadout_code_skips_the_fitted_items_that_stay_at_the_depot(): void
    {
        $this->sendToMaintenance($this->camera);
        $this->actingAs($this->manager)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();
        $this->assertSame(ReservationStatus::Approved, $reservation->status);
        $kitTag = (string) $this->van->kit?->asset_tag;

        // Left out of the booking: no line to prepare.
        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $reservation), ['code' => $kitTag])
            ->assertOk()
            ->assertJsonPath('prepared_count', 2)
            ->assertJsonPath('remaining_count', 0);

        // Booked, then blocked since: its line is not prepared, the rest of the van is.
        $reservation->items()->update(['prepared_at' => null, 'prepared_by_id' => null]);
        $this->microphone->update(['lifecycle_status' => 'missing']);
        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $reservation), ['code' => $kitTag])
            ->assertOk()
            ->assertJsonPath('prepared_count', 1)
            ->assertJsonPath('remaining_count', 1);
        $this->assertNull($reservation->items()->where('equipment_item_id', $this->microphone->id)->value('prepared_at'));

        // The chassis cannot be skipped.
        $this->microphone->update(['lifecycle_status' => 'active']);
        $this->van->equipmentItem->update(['lifecycle_status' => 'maintenance']);
        $reservation->items()->update(['prepared_at' => null, 'prepared_by_id' => null]);
        $this->actingAs($this->manager)
            ->postJson(route('reservations.packing.scans.store', $reservation), ['code' => $kitTag])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'Le matériel VAN-01 est en maintenance : il doit être remis en service avant de sortir.']);
    }

    public function test_a_left_out_fitted_item_repaired_before_the_approval_is_booked_again(): void
    {
        $this->sendToMaintenance($this->camera);
        $this->actingAs($this->otherCrew)
            ->post(route('reservations.store'), $this->payload(['responsible_user_id' => $this->otherCrew->id, 'kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();
        $this->assertNotContains($this->camera->id, $reservation->items()->pluck('equipment_item_id')->all());

        $this->camera->update(['lifecycle_status' => 'active']);
        EquipmentIssue::query()->update(['status' => 'resolved', 'resolved_at' => now()]);

        // Before the approval, the page no longer tells a stale reason: it asks for the item to be added back.
        $this->actingAs($this->otherCrew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.left_out_fitted_items', [])
                ->where('reservation.fitted_items_available_again.0.asset_tag', 'CAM-VAN'));

        $this->actingAs($this->manager)->post(route('reservations.approve', $reservation))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Réservation approuvée.']);

        $cameraLine = $reservation->items()->where('equipment_item_id', $this->camera->id)->sole();
        $this->assertSame($this->van->kit_id, $cameraLine->source_kit_id);
        $this->assertSame('reserved', $cameraLine->status->value);
        $approval = LedgerEntry::query()->where('event_type', 'reservation.approved')->sole();
        $this->assertContains($this->camera->id, $approval->items->pluck('equipment_item_id')->all());
        $this->assertSame(['CAM-VAN'], array_column($approval->payload['added_back_fitted_items'], 'asset_tag'));
        $this->actingAs($this->otherCrew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.left_out_fitted_items', [])
                ->where('reservation.fitted_items_available_again', []));
    }

    public function test_the_handover_warns_when_a_fitted_item_handed_in_could_no_longer_leave(): void
    {
        $reservation = $this->reservation($this->crew, 'approved', ['vehicle_id' => $this->van->id]);
        $lines = $this->vanLines($reservation);
        // The page was loaded with every line able to leave; the camera went into maintenance before the submit.
        $this->sendToMaintenance($this->camera);

        $this->actingAs($this->manager)->post(route('reservations.checkout', $reservation), ['items' => $lines->map(fn (ReservationItem $line): array => [
            'reservation_item_id' => $line->id, 'condition' => 'good', 'notes' => 'OK',
        ])->values()->all()])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Sortie du matériel enregistrée. Le véhicule VD 100 est parti sans : CAM-VAN Caméra HDC-3500 en maintenance.']);
        $this->assertSame('not_issued', $lines[$this->camera->id]->fresh()?->status->value);
    }

    public function test_a_van_that_cannot_leave_does_not_claim_to_leave_without_its_fitted_items(): void
    {
        $this->sendToMaintenance($this->camera);
        // Back from a trip, waiting for the inspection: the whole loadout is pending inspection.
        foreach ([$this->van->equipmentItem, $this->microphone] as $item) {
            $item->update(['custody_status' => 'pending_inspection']);
        }

        $this->actingAs($this->manager)->get(route('vehicles.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicles.0.status', 'pending_inspection')
                ->where('vehicles.0.left_out_fitted_items', []));
        $this->actingAs($this->crew)->get(route('kits.index'))
            ->assertInertia(fn (Assert $page) => $page->where('kits.0.left_out_fitted_items', []));

        $this->van->equipmentItem->update(['custody_status' => 'available', 'lifecycle_status' => 'maintenance']);
        $this->actingAs($this->manager)->get(route('vehicles.show', $this->van))
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicle.status', 'maintenance')
                ->where('vehicle.left_out_fitted_items', []));
    }

    public function test_the_van_crew_learns_that_the_van_leaves_without_a_fitted_item_sent_to_maintenance(): void
    {
        $reservation = $this->reservation($this->otherCrew, 'approved', ['title' => 'Tournage Vevey', 'vehicle_id' => $this->van->id]);
        $this->vanLines($reservation);

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $this->camera), ['description' => 'Capteur fissuré', 'expected_back_on' => '2026-12-15'])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['[Studio Nord] CAM-VAN · Caméra HDC-3500, réservé pour « Tournage Vevey », est parti en maintenance. Retour prévu le 15.12.2026. Le véhicule VD 100 partira sans.'],
            $this->notificationsFor($this->otherCrew)->pluck('data.body')->all(),
        );
    }

    public function test_the_reservation_page_only_warns_about_a_departure_still_to_come(): void
    {
        $this->sendToMaintenance($this->camera);
        $this->actingAs($this->crew)
            ->post(route('reservations.store'), $this->payload(['kit_ids' => [$this->van->kit_id]]))
            ->assertSessionHasNoErrors();
        $reservation = Reservation::query()->sole();

        $reservation->update(['status' => 'cancelled']);
        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page->where('reservation.left_out_fitted_items', []));
    }

    public function test_the_reservation_page_lists_a_booked_fitted_item_that_cannot_leave_on_the_morning_of_departure(): void
    {
        // Expected back before the start, but the repair is late on the day of departure.
        $this->sendToMaintenance($this->camera, '2026-12-09');
        $reservation = $this->reservation($this->crew, 'approved', [
            'vehicle_id' => $this->van->id,
            'starts_at' => Carbon::parse('2026-12-10 14:00', 'Europe/Zurich')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 20:00', 'Europe/Zurich')->utc(),
        ]);
        $this->vanLines($reservation);

        $this->actingAs($this->crew)->get(route('reservations.show', $reservation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reservation.left_out_fitted_items', fn (Collection $items): bool => $items->pluck('asset_tag')->all() === ['CAM-VAN'])
                ->where('reservation.items', fn (Collection $items): bool => $items->firstWhere('equipment_item_id', $this->camera->id)['left_behind_label'] === 'en maintenance (retour prévu le 09.12.2026)'));
    }

    private function sendToMaintenance(EquipmentItem $item, ?string $expectedBackOn = null): void
    {
        $item->update(['lifecycle_status' => 'maintenance']);
        EquipmentIssue::factory()->for($this->station)->create([
            'equipment_item_id' => $item->id,
            'opened_by_id' => $this->manager->id,
            'description' => 'Capteur fissuré',
            'vendor' => 'Sony Service',
            'cost_cents' => 125000,
            'expected_back_on' => $expectedBackOn,
        ]);
    }

    /**
     * Check the van out through the QR cart, confirming the condition of every item the reviewed cart offers.
     */
    private function qrCheckout(): Reservation
    {
        $cart = ['station_id' => $this->station->id, 'equipment_item_ids' => [], 'kit_ids' => [$this->van->kit_id]];
        $endsAt = now($this->station->timezone)->addDay()->format('Y-m-d H:i:s');
        $snapshot = app(CheckoutCart::class)->snapshot($this->station, $cart, Carbon::parse($endsAt, $this->station->timezone)->utc());
        $this->assertSame([], app(CheckoutCart::class)->incompleteIndivisibleKitIds($snapshot, $this->station));
        $this->assertTrue(collect($snapshot['items'])->firstWhere('id', $this->camera->id)['left_out']);
        $items = collect($snapshot['items'])
            ->where('available', true)
            ->mapWithKeys(fn (array $item): array => [$item['id'] => [
                'equipment_item_id' => $item['id'],
                'condition' => $item['condition'],
                'condition_confirmed' => true,
                'notes' => '',
                'damage_acknowledged' => false,
            ]])
            ->all();

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), [
                'purpose' => 'Reportage',
                'destination' => 'Studio',
                'ends_at' => $endsAt,
                'responsible_user_id' => $this->crew->id,
                'manifest_fingerprint' => $snapshot['fingerprint'],
                'items' => $items,
            ])
            ->assertSessionHasNoErrors();

        return Reservation::query()->sole();
    }

    /**
     * @return Collection<string, ReservationItem> Keyed by equipment id.
     */
    private function vanLines(Reservation $reservation): Collection
    {
        return collect($this->van->kit?->equipmentItems)
            ->mapWithKeys(fn (EquipmentItem $item): array => [$item->id => $reservation->items()->create(['equipment_item_id' => $item->id, 'source_kit_id' => $this->van->kit_id])]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Match de samedi',
            'purpose' => 'Captation',
            'destination' => 'Stade',
            'handoff_mode' => 'manager',
            'responsible_user_id' => $this->crew->id,
            'starts_at' => '2026-12-12 08:00',
            'ends_at' => '2026-12-12 18:00',
            'submit' => true,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(User $responsible, string $status, array $attributes = []): Reservation
    {
        $startsAt = Carbon::parse('2026-12-12 08:00', 'Europe/Zurich')->utc();

        return Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $responsible->id,
            'responsible_user_id' => $responsible->id,
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(10),
            ...$attributes,
        ]);
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    private function notificationsFor(User $user): Collection
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->where('type', 'workspace')
            ->get()
            ->toBase();
    }
}
