<?php

namespace Tests\Feature;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Reservations\ReservationConflictService;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Media;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class QrCheckoutFlowTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private Location $location;

    private User $manager;

    private User $trustedMember;

    private User $autoApprovalMember;

    private User $ordinaryMember;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['name' => 'Zurich Studio']);
        $this->location = Location::factory()->for($this->station)->create();
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->trustedMember = $this->createStationMember($this->station, 'member', canAutoApprove: true, canSelfService: true);
        $this->autoApprovalMember = $this->createStationMember($this->station, 'member', canAutoApprove: true);
        $this->ordinaryMember = $this->createStationMember($this->station, 'member');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_scan_links_preserve_the_intended_destination_through_authentication(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->get(route('scan.equipment.show', $equipment))
            ->assertRedirect(route('login'));

        $this->assertSame(route('scan.equipment.show', $equipment), session('url.intended'));
    }

    public function test_equipment_and_kits_use_ulids_for_route_model_binding(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();

        $this->assertTrue(Str::isUlid($equipment->id));
        $this->assertTrue(Str::isUlid($kit->id));
        $this->assertStringEndsWith("/scan/equipment/{$equipment->id}", route('scan.equipment.show', $equipment));
        $this->assertStringEndsWith("/scan/kits/{$kit->id}", route('scan.kits.show', $kit));

        $this->actingAs($this->manager)->get(route('equipment.show', 1))->assertNotFound();
        $this->get(route('scan.equipment.show', 1))->assertNotFound();
        $this->get(route('scan.kits.show', 'not-a-ulid'))->assertNotFound();
    }

    public function test_scan_links_hide_foreign_assets_and_warn_before_switching_a_member_station(): void
    {
        $foreignStation = $this->createStation(['name' => 'Geneva Studio']);
        $foreignEquipment = EquipmentItem::factory()->for($foreignStation)->create(['asset_tag' => 'GVA-001']);

        $this->actingAs($this->ordinaryMember)
            ->get(route('scan.equipment.show', $foreignEquipment))
            ->assertNotFound();

        $this->attachToStation($this->ordinaryMember, $foreignStation);

        $this->get(route('scan.equipment.show', $foreignEquipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('checkouts/Scan')
                ->where('target.id', $foreignEquipment->id)
                ->where('target.type', 'equipment')
                ->where('station.id', $foreignStation->id)
                ->where('requiresStationSwitch', true));
    }

    public function test_scanned_kits_list_their_tracked_equipment_without_switching_inside_the_station(): void
    {
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-001', 'name' => 'Kit reportage']);
        $kit->equipmentItems()->attach(EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-010']));

        $this->actingAs($this->ordinaryMember)
            ->get(route('scan.kits.show', $kit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('checkouts/Scan')
                ->where('target.type', 'kit')
                ->where('target.item_count', 1)
                ->where('target.equipment_items.0.asset_tag', 'CAM-010')
                ->where('requiresStationSwitch', false));
    }

    public function test_scanning_issued_gear_opens_a_partial_return_without_changing_the_cart_or_custody(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['condition' => 'good']);
        $lens = EquipmentItem::factory()->for($this->station)->checkedOut()->create();
        $loan = Reservation::factory()->for($this->station)->checkedOut()->create(['responsible_user_id' => $this->trustedMember->id]);
        $cameraLine = $loan->items()->create(['equipment_item_id' => $camera->id, 'status' => 'issued']);
        $lensLine = $loan->items()->create(['equipment_item_id' => $lens->id, 'status' => 'issued']);

        $cartItem = EquipmentItem::factory()->for($this->station)->create();
        $this->actingAs($this->manager)->post(route('checkouts.cart.equipment.store', $cartItem))->assertSessionHasNoErrors();
        $this->post(route('checkouts.cart.equipment.store', $camera), ['scanned' => true, 'continue_browsing' => true])
            ->assertRedirect(route('scan.equipment.show', $camera))
            ->assertSessionHas('qr_checkout.cart.equipment_item_ids', [$cartItem->id]);
        $this->get(route('scan.equipment.show', $camera))->assertInertia(fn (Assert $page) => $page
            ->where('target.return_reservation_id', $loan->id));
        $this->actingAs($this->ordinaryMember)->get(route('scan.equipment.show', $camera))->assertInertia(fn (Assert $page) => $page
            ->where('target.return_reservation_id', null));

        $this->revokeMaterialPermission($this->trustedMember, ReservationPolicy::CHECKOUTS_CREATE);
        $this->actingAs($this->trustedMember)->get(route('scan.equipment.show', $camera))->assertInertia(fn (Assert $page) => $page
            ->where('target.return_reservation_id', $loan->id));
        $this->get(route('reservations.show', [$loan, 'return_item' => $camera->id]))->assertInertia(fn (Assert $page) => $page
            ->where('returnEquipmentId', $camera->id)
            ->where('permissions.return', true));
        $this->assertSame(ReservationItemStatus::Issued, $cameraLine->refresh()->status);
        $this->post(route('reservations.returns.store', $loan), ['items' => [[
            'reservation_item_id' => $cameraLine->id,
            'condition' => 'good',
            'location_id' => $this->location->id,
            'notes' => 'Retour au magasin.',
        ]]])->assertSessionHasNoErrors();
        $this->assertSame(ReservationItemStatus::ReturnReported, $cameraLine->refresh()->status);
        $this->assertSame(ReservationItemStatus::Issued, $lensLine->refresh()->status);
        $this->actingAs($this->manager)->get(route('scan.equipment.show', $camera))->assertInertia(fn (Assert $page) => $page
            ->where('target.return_reservation_id', null));
    }

    public function test_scan_pages_require_the_checkout_permission_for_members(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $this->revokeMaterialPermission($this->ordinaryMember, ReservationPolicy::CHECKOUTS_CREATE);

        $this->actingAs($this->ordinaryMember)
            ->get(route('scan.equipment.show', $equipment))
            ->assertForbidden();
        $this->post(route('checkouts.cart.equipment.store', $equipment))->assertForbidden();
        $this->get(route('checkouts.create'))->assertForbidden();
    }

    public function test_the_station_cart_deduplicates_assets_and_requires_confirmation_before_replacing_another_station_cart(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $foreignStation = $this->createStation(['name' => 'Geneva Studio']);
        $foreignEquipment = EquipmentItem::factory()->for($foreignStation)->create();
        $this->attachToStation($this->manager, $foreignStation, 'manager');

        $this->actingAs($this->manager)
            ->post(route('checkouts.cart.equipment.store', $equipment))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => "{$equipment->asset_tag} ajouté au panier de sortie.",
            ]);
        $this->post(route('checkouts.cart.equipment.store', $equipment))
            ->assertSessionHasNoErrors();

        $this->assertSame([$equipment->id], session('qr_checkout.cart.equipment_item_ids'));

        $this->delete(route('checkouts.cart.equipment.destroy', $equipment))
            ->assertRedirect(route('checkouts.create'))
            ->assertSessionMissing('qr_checkout.cart')
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => "{$equipment->asset_tag} retiré du panier de sortie.",
            ]);
        $this->post(route('checkouts.cart.equipment.store', $equipment))
            ->assertSessionHasNoErrors();

        $this->post(route('checkouts.cart.equipment.store', $foreignEquipment))
            ->assertSessionHasErrors([
                'station' => 'Passez à Geneva Studio et remplacez le panier de sortie actuel pour ajouter ce matériel.',
            ]);

        $this->assertSame($this->station->id, $this->manager->fresh()?->current_station_id);
        $this->assertSame([$equipment->id], session('qr_checkout.cart.equipment_item_ids'));

        $this->post(route('checkouts.cart.equipment.store', $foreignEquipment), ['replace_station' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame($foreignStation->id, $this->manager->fresh()?->current_station_id);
        $this->assertSame($foreignStation->id, session('qr_checkout.cart.station_id'));
        $this->assertSame([$foreignEquipment->id], session('qr_checkout.cart.equipment_item_ids'));
    }

    public function test_cart_mutations_hide_foreign_assets_and_can_be_cleared(): void
    {
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-CART']);
        $foreignEquipment = EquipmentItem::factory()->create();

        $this->actingAs($this->ordinaryMember)
            ->post(route('checkouts.cart.equipment.store', $foreignEquipment))
            ->assertNotFound();
        $this->delete(route('checkouts.cart.equipment.destroy', $foreignEquipment))->assertNotFound();

        $this->post(route('checkouts.cart.kits.store', $kit))
            ->assertRedirect(route('checkouts.create'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'KIT-CART ajouté au panier de sortie.']);
        $this->assertSame([$kit->id], session('qr_checkout.cart.kit_ids'));

        $this->delete(route('checkouts.cart.destroy'))
            ->assertRedirect(route('checkouts.create'))
            ->assertSessionMissing('qr_checkout.cart')
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Panier de sortie vidé.']);
    }

    public function test_the_equipment_catalog_exposes_the_cart_and_keeps_the_current_browse_filters_when_it_changes(): void
    {
        $selectedEquipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-SELECTED']);
        $addedEquipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-ADDED']);
        $kit = Kit::factory()->for($this->station)->create();
        $cart = $this->cart([$selectedEquipment->id], [$kit->id]);
        $catalogUrl = route('equipment.index', ['search' => 'CAM']);

        $this->actingAs($this->ordinaryMember)
            ->withSession(['qr_checkout.cart' => $cart])
            ->get($catalogUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('equipment/Index')
                ->where('checkoutCart.equipment_item_ids', [$selectedEquipment->id])
                ->where('checkoutCart.kit_ids', [$kit->id])
                ->where('checkoutCart.requires_replacement', false));

        $this->from($catalogUrl)
            ->post(route('checkouts.cart.equipment.store', $addedEquipment), ['continue_browsing' => true])
            ->assertSessionHasNoErrors()
            ->assertRedirect($catalogUrl);

        $this->assertSame([$selectedEquipment->id, $addedEquipment->id], session('qr_checkout.cart.equipment_item_ids'));

        $this->from($catalogUrl)
            ->delete(route('checkouts.cart.equipment.destroy', $selectedEquipment), ['continue_browsing' => true])
            ->assertSessionHasNoErrors()
            ->assertRedirect($catalogUrl);

        $this->assertSame([$addedEquipment->id], session('qr_checkout.cart.equipment_item_ids'));
    }

    public function test_the_cart_summary_hides_another_station_cart_until_it_is_replaced(): void
    {
        $foreignStation = $this->createStation();
        $request = Request::create('/equipment');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('qr_checkout.cart', [
            'station_id' => $foreignStation->id,
            'equipment_item_ids' => ['01jforeign'],
            'kit_ids' => [],
        ]);

        $this->assertSame(
            ['equipment_item_ids' => [], 'kit_ids' => [], 'requires_replacement' => true],
            app(CheckoutCart::class)->summaryFor($request, $this->station),
        );
    }

    public function test_manual_lookup_is_station_scoped_and_returns_both_equipment_and_kits(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-001',
            'name' => 'News camera',
        ]);
        $kit = Kit::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-KIT',
            'name' => 'News camera kit',
        ]);
        $kit->equipmentItems()->attach($equipment);
        EquipmentItem::factory()->create(['asset_tag' => 'CAM-FOREIGN']);

        $this->actingAs($this->ordinaryMember)
            ->getJson(route('checkouts.lookup', ['search' => 'CAM']))
            ->assertOk()
            ->assertJsonCount(2, 'results')
            ->assertJsonPath('results.0.type', 'equipment')
            ->assertJsonPath('results.0.asset_tag', 'CAM-001')
            ->assertJsonPath('results.1.type', 'kit')
            ->assertJsonPath('results.1.asset_tag', 'CAM-KIT')
            ->assertJsonPath('results.1.item_count', 1);

        $this->getJson(route('checkouts.lookup'))->assertUnprocessable()->assertJsonValidationErrors('search');
    }

    public function test_the_checkout_page_reviews_the_cart_for_the_station(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-PAGE']);

        $this->actingAs($this->ordinaryMember)
            ->withSession(['qr_checkout.cart' => $this->cart([$equipment->id])])
            ->get(route('checkouts.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('checkouts/Create')
                ->where('cart.available_count', 1)
                ->where('cart.items.0.asset_tag', 'CAM-PAGE')
                ->where('cart.sources.0.type', 'equipment')
                ->where('defaults.responsible_user_id', $this->ordinaryMember->id)
                ->has('members', 1)
                ->where('canManage', false)
                ->where('canCheckoutImmediately', false)
                ->where('timezone', $this->station->timezone));

        $this->flushSession();
        $this->actingAs($this->manager)
            ->get(route('checkouts.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.available_count', 0)
                ->has('members', 4)
                ->where('canManage', true)
                ->where('canCheckoutImmediately', true));
    }

    public function test_planned_pickups_show_remaining_equipment_and_respect_station_and_member_visibility(): void
    {
        $production = Production::factory()->for($this->station)->create();
        $line = ReservationItem::factory()->for(EquipmentItem::factory()->for($this->station));
        $booking = Reservation::factory()->for($this->station)->approved()->has($line, 'items');

        $partial = $booking->checkedOut()->for($production)->for($this->ordinaryMember, 'responsibleUser')->create();
        ReservationItem::factory()->for($partial)->for(EquipmentItem::factory()->for($this->station))->create(['status' => ReservationItemStatus::Issued]);
        $other = $booking->for($this->manager, 'responsibleUser')->create();
        $booking->draft()->create();
        $booking->create(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);
        Reservation::factory()->for($this->station)->approved()->has($line->state(['status' => ReservationItemStatus::Issued]), 'items')->create();
        Reservation::factory()->approved()->has(ReservationItem::factory(), 'items')->create();

        $this->actingAs($this->manager)->get(route('checkouts.create'))->assertInertia(fn (Assert $page) => $page
            ->has('pickups', 2)
            ->where('pickups.0.id', $partial->id)
            ->where('pickups.0.remaining', 1)
            ->where('pickups.0.production', $production->name)
            ->where('pickups.0.responsible', $this->ordinaryMember->name)
            ->where('pickups.0.can_pack', true)
            ->where('pickups.1.id', $other->id));
        $this->get(route('checkouts.create', ['production' => $production->id]))->assertInertia(fn (Assert $page) => $page
            ->has('pickups', 1)->where('pickups.0.id', $partial->id));

        $this->actingAs($this->ordinaryMember)->get(route('checkouts.create'))->assertInertia(fn (Assert $page) => $page
            ->has('pickups', 1)->where('pickups.0.id', $partial->id)->where('pickups.0.can_pack', false));

        $this->revokeMaterialPermission($this->ordinaryMember, ReservationPolicy::VIEW);
        $this->get(route('checkouts.create'))->assertInertia(fn (Assert $page) => $page->has('pickups', 0));
    }

    public function test_a_walk_up_cart_can_review_a_shorter_period_when_every_item_is_blocked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', $this->station->timezone));
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        Reservation::factory()->for($this->station)->approved()
            ->has(ReservationItem::factory()->for($equipment), 'items')
            ->create(['starts_at' => now()->addHours(4), 'ends_at' => now()->addHours(8)]);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $this->cart([$equipment->id])])
            ->get(route('checkouts.create'))->assertInertia(fn (Assert $page) => $page
            ->where('cart.available_count', 0)->has('cart.sources', 1));

        $review = route('checkouts.create', ['ends_at' => '2026-12-07T10:00']);
        $this->get($review)->assertInertia(fn (Assert $page) => $page
            ->where('defaults.ends_at', '2026-12-07T10:00')
            ->where('cart.available_item_ids', [$equipment->id]));

        $kit = Kit::factory()->for($this->station)->create();
        $this->from($review)->post(route('checkouts.cart.kits.store', $kit), ['continue_browsing' => true])
            ->assertRedirect($review)->assertSessionHasNoErrors();
        $this->get($review)->assertInertia(fn (Assert $page) => $page
            ->has('cart.sources', 2)->where('cart.available_item_ids', [$equipment->id]));
        $this->assertSame(EquipmentCustodyStatus::Available, $equipment->fresh()->custody_status);
    }

    public function test_a_manager_can_issue_equipment_immediately_to_another_station_member(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
        ]);
        $endsAt = $this->endsAt();
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->ordinaryMember, $cart, $endsAt, [$equipment]);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Sortie du matériel enregistrée.']);

        $reservation = Reservation::query()->sole();

        $this->assertSame(ReservationStatus::CheckedOut, $reservation->status);
        $this->assertSame($this->ordinaryMember->id, $reservation->responsible_user_id);
        $this->assertSame('manager', $reservation->handoff_mode->value);
        $this->assertSame(EquipmentCustodyStatus::CheckedOut, $equipment->fresh()?->custody_status);
        $this->assertSame(ReservationItemStatus::Issued, $reservation->items()->sole()->status);
        $this->assertSame(ConditionReportPhase::Checkout, ConditionReport::query()->sole()->phase);
        $this->assertSame('État confirmé lors de la sortie QR.', ConditionReport::query()->sole()->notes);
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::ReservationCreated)->exists());
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentCheckedOut)->exists());
        $this->assertFalse(session()->has('qr_checkout.cart'));
    }

    public function test_immediate_qr_handover_needs_the_approve_and_handoff_permissions(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
        ]);
        $cart = $this->cart([$equipment->id]);
        $this->revokeMaterialPermission($this->manager, ReservationPolicy::HANDOFF);

        $this->actingAs($this->manager)
            ->get(route('checkouts.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canCheckoutImmediately', false));

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->ordinaryMember, $cart, $this->endsAt(), [$equipment]))
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();
        $this->assertSame(ReservationStatus::Approved, $reservation->status);
        $this->assertSame(EquipmentCustodyStatus::Available, $equipment->fresh()?->custody_status);
        $this->assertSame(0, ConditionReport::query()->count());
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentCheckedOut)->exists());

        $other = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $otherCart = $this->cart([$other->id]);
        $this->revokeMaterialPermission($this->trustedMember, ReservationPolicy::APPROVE);

        $this->flushSession();
        $this->actingAs($this->trustedMember)
            ->withSession(['qr_checkout.cart' => $otherCart])
            ->post(route('checkouts.store'), $this->payload($this->trustedMember, $otherCart, $this->endsAt(), []))
            ->assertSessionHasNoErrors();

        $memberReservation = Reservation::query()->where('responsible_user_id', $this->trustedMember->id)->sole();
        $this->assertSame(ReservationStatus::Requested, $memberReservation->status);
        $this->assertSame(EquipmentCustodyStatus::Available, $other->fresh()?->custody_status);
    }

    public function test_checkout_end_time_is_validated_in_the_station_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 23:30:00', 'UTC'));

        $this->station->update(['timezone' => 'America/New_York']);
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
        ]);
        $cart = $this->cart([$equipment->id]);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->ordinaryMember, $cart, '2026-01-15 18:00:00', [$equipment]))
            ->assertSessionHasErrors(['ends_at' => 'La fin de la sortie doit être dans le futur.']);

        $this->post(route('checkouts.store'), $this->payload($this->ordinaryMember, $cart, '2026-01-15 20:00:00', [$equipment]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('2026-01-16T01:00:00+00:00', Reservation::query()->sole()->ends_at->toIso8601String());
    }

    public function test_the_checkout_page_keeps_a_resubmitted_return_time_in_the_station_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 23:30:00', 'UTC'));

        $this->station->update(['timezone' => 'America/New_York']);

        $this->actingAs($this->manager)
            ->get(route('checkouts.create', ['ends_at' => '2026-01-16T20:00']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('defaults.ends_at', '2026-01-16T20:00'));

        $this->get(route('checkouts.create', ['ends_at' => '2026-01-15T17:00']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('defaults.ends_at', '2026-01-16T18:30'));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function selfCheckoutActors(): array
    {
        return [
            'trusted member' => ['trustedMember', 'checked_out', 'self_service', 'checked_out'],
            'auto-approval only member' => ['autoApprovalMember', 'approved', 'manager', 'available'],
            'ordinary member' => ['ordinaryMember', 'requested', 'manager', 'available'],
        ];
    }

    #[DataProvider('selfCheckoutActors')]
    public function test_only_members_with_both_privileges_can_self_checkout_immediately(string $actorProperty, string $expectedStatus, string $expectedHandoff, string $expectedCustody): void
    {
        /** @var User $actor */
        $actor = $this->{$actorProperty};
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $cart = $this->cart([$equipment->id]);
        $items = $actor->is($this->trustedMember) ? [$equipment] : [];

        $this->actingAs($actor)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($actor, $cart, $this->endsAt(), $items))
            ->assertSessionHasNoErrors();

        $reservation = Reservation::query()->sole();

        $this->assertSame($expectedStatus, $reservation->status->value);
        $this->assertSame($expectedHandoff, $reservation->handoff_mode->value);
        $this->assertSame($expectedCustody, $equipment->fresh()?->custody_status->value);
    }

    public function test_members_can_only_create_qr_checkouts_for_themselves(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $cart = $this->cart([$equipment->id]);

        $this->actingAs($this->ordinaryMember)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->trustedMember, $cart, $this->endsAt(), []))
            ->assertSessionHasErrors(['responsible_user_id' => 'Les membres ne peuvent créer une sortie QR que pour eux-mêmes.']);

        $this->actingAs($this->trustedMember)
            ->post(route('checkouts.store'), $this->payload($this->trustedMember, $cart, $this->endsAt(), []))
            ->assertSessionHasErrors(['items' => 'Confirmez l’état de chaque élément disponible.']);

        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_a_kit_checkout_keeps_the_kit_snapshot_while_excluding_visibly_unavailable_members(): void
    {
        $available = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'KIT-AVAILABLE']);
        $blocked = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'KIT-BLOCKED',
            'custody_status' => 'checked_out',
        ]);
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Field camera kit']);
        $kit->equipmentItems()->attach([$available->id, $blocked->id]);
        $endsAt = $this->endsAt();
        $cart = $this->cart(kitIds: [$kit->id]);
        $snapshot = app(CheckoutCart::class)->snapshot($this->station, $cart, Carbon::parse($endsAt, $this->station->timezone)->utc());

        $this->assertSame(1, $snapshot['available_count']);
        $this->assertSame('Déjà sorti.', collect($snapshot['items'])->firstWhere('id', $blocked->id)['unavailable_reason'] ?? null);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->manager, $cart, $endsAt, [$available]))
            ->assertSessionHasNoErrors();

        $line = Reservation::query()->sole()->items()->sole();

        $this->assertSame($available->id, $line->equipment_item_id);
        $this->assertSame($kit->id, $line->source_kit_id);
        $this->assertSame('Field camera kit', $line->source_kit_name);
        $this->assertSame(EquipmentCustodyStatus::CheckedOut, $blocked->fresh()?->custody_status);
    }

    public function test_snapshot_reasons_follow_the_old_precedence(): void
    {
        $maintenance = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $missing = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'missing']);
        $retired = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired']);
        $pending = EquipmentItem::factory()->for($this->station)->create(['custody_status' => 'pending_inspection']);
        $reserved = EquipmentItem::factory()->for($this->station)->create();
        $archivedMember = EquipmentItem::factory()->for($this->station)->create();
        $archivedKit = Kit::factory()->for($this->station)->create(['archived_at' => now()]);
        $archivedKit->equipmentItems()->attach($archivedMember);
        $booking = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->manager->id,
            'responsible_user_id' => $this->manager->id,
            'status' => 'approved',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(3),
        ]);
        $booking->items()->create(['equipment_item_id' => $reserved->id]);

        $snapshot = app(CheckoutCart::class)->snapshot(
            $this->station,
            $this->cart([$maintenance->id, $missing->id, $retired->id, $pending->id, $reserved->id], [$archivedKit->id]),
            now()->addDay(),
        );
        $reasons = collect($snapshot['items'])->pluck('unavailable_reason', 'id');

        $this->assertSame('En maintenance.', $reasons[$maintenance->id]);
        $this->assertSame('Signalé comme manquant.', $reasons[$missing->id]);
        $this->assertSame('Retiré du service.', $reasons[$retired->id]);
        $this->assertSame('Inspection du retour en attente.', $reasons[$pending->id]);
        $this->assertSame('Réservé pendant cette période de sortie.', $reasons[$reserved->id]);
        $this->assertSame('Ce kit est archivé.', $reasons[$archivedMember->id]);
        $this->assertSame(0, $snapshot['available_count']);
        $this->assertSame(64, strlen($snapshot['fingerprint']));
    }

    public function test_an_archived_kit_left_in_the_cart_does_not_block_the_remaining_checkout(): void
    {
        $direct = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-DIRECT']);
        $archivedKit = Kit::factory()->for($this->station)->create(['archived_at' => now()]);
        $archivedKit->equipmentItems()->attach(EquipmentItem::factory()->for($this->station)->create());
        $endsAt = $this->endsAt();
        $cart = $this->cart([$direct->id], [$archivedKit->id]);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->manager, $cart, $endsAt, [$direct]))
            ->assertSessionHasNoErrors();

        $this->assertSame($direct->id, Reservation::query()->sole()->items()->sole()->equipment_item_id);
    }

    public function test_changed_availability_rejects_the_reviewed_manifest_and_leaves_no_transactional_residue(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$equipment]);

        $equipment->update(['custody_status' => 'checked_out']);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors([
                'manifest' => 'Le contenu du kit ou la disponibilité du matériel a changé. Vérifiez le panier mis à jour et confirmez à nouveau.',
            ]);

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, ConditionReport::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame([$equipment->id], session('qr_checkout.cart.equipment_item_ids'));
    }

    public function test_changed_kit_membership_requires_the_user_to_review_the_manifest_again(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create();
        $laterMember = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create();
        $kit->equipmentItems()->attach($first);
        $cart = $this->cart(kitIds: [$kit->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$first]);

        $kit->equipmentItems()->attach($laterMember);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors('manifest');

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_condition_evidence_failures_roll_back_the_reservation_custody_report_and_ledger_together(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$equipment]);
        $payload['items'][$equipment->id]['condition'] = 'damaged_usable';
        $payload['items'][$equipment->id]['notes'] = 'New crack on the body shell.';
        $payload['items'][$equipment->id]['damage_acknowledged'] = true;

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors(["items.{$equipment->id}.photos" => "Une preuve photo est obligatoire pour {$equipment->asset_tag}."]);

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, ConditionReport::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame(EquipmentCustodyStatus::Available, $equipment->fresh()?->custody_status);
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_exceptional_conditions_with_evidence_are_stored_as_private_media(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-DMG']);
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$equipment]);
        $payload['items'][$equipment->id]['condition'] = 'worn';
        $payload['items'][$equipment->id]['photos'] = [UploadedFile::fake()->image('usure.jpg')];

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors(["items.{$equipment->id}.notes" => 'Décrivez toute exception concernant l’état avant la sortie.']);

        $this->assertSame([], Storage::disk('media')->allFiles());

        $payload['items'][$equipment->id]['notes'] = 'Rayures sur la poignée.';
        $this->post(route('checkouts.store'), $payload)->assertSessionHasNoErrors();

        $media = ConditionReport::query()->sole()->attachments()->sole();
        $this->assertInstanceOf(Media::class, $media);
        $this->assertSame('private', $media->visibility);
        $this->assertSame(['preuve'], $media->tags);
        Storage::disk('media')->assertExists($media->path);
    }

    public function test_known_damage_leaves_by_qr_without_a_new_photo_or_note(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-KNOWN',
            'condition' => 'damaged_usable',
            'current_location_id' => $this->location->id,
        ]);
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$equipment]);

        // The recorded damage is confirmed as is: it still has to be acknowledged, nothing else.
        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors(["items.{$equipment->id}.damage_acknowledged" => 'Confirmez les dommages enregistrés avant de remettre CAM-KNOWN.']);
        $this->assertSame(0, Reservation::query()->count());

        $payload['items'][$equipment->id]['damage_acknowledged'] = true;
        $this->post(route('checkouts.store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::CheckedOut, Reservation::query()->sole()->status);
        $this->assertSame(EquipmentCustodyStatus::CheckedOut, $equipment->fresh()?->custody_status);
        $this->assertSame('active', $equipment->fresh()?->lifecycle_status->value);
        $this->assertSame('État confirmé lors de la sortie QR.', ConditionReport::query()->sole()->notes);
        $this->assertSame(0, Media::query()->count());
        $this->assertSame(0, EquipmentIssue::query()->count());
        $this->assertFalse(LedgerEntry::query()->where('event_type', LedgerEventType::IssueOpened)->exists());
    }

    public function test_every_condition_must_be_confirmed_before_an_immediate_qr_checkout(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$equipment]);
        $payload['items'][$equipment->id]['condition_confirmed'] = false;

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors("items.{$equipment->id}.condition_confirmed");

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(EquipmentCustodyStatus::Available, $equipment->fresh()?->custody_status);
    }

    public function test_equipment_still_out_on_an_overdue_loan_is_not_available_in_the_cart(): void
    {
        $overdue = EquipmentItem::factory()->for($this->station)->checkedOut()->create(['asset_tag' => 'CAM-LATE']);
        $free = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-FREE']);
        $loan = Reservation::factory()->for($this->station)->create([
            'status' => 'checked_out',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
        ]);
        $loan->items()->create(['equipment_item_id' => $overdue->id, 'status' => 'issued']);
        $cart = $this->cart([$overdue->id, $free->id]);

        $snapshot = app(CheckoutCart::class)->snapshot($this->station, $cart, now()->addDay());
        $availability = collect($snapshot['items'])->pluck('available', 'id')->all();

        $this->assertFalse($availability[$overdue->id]);
        $this->assertTrue($availability[$free->id]);
    }

    /**
     * The reviewed cart and the save run in one transaction, so this branch needs a booking that the cart review
     * could not see yet: the conflict lookup of the cart (the only one without an excluded reservation) is muted.
     */
    public function test_an_immediate_checkout_that_runs_into_a_new_conflict_is_refused_without_residue(): void
    {
        $this->app->instance(ReservationConflictService::class, new class extends ReservationConflictService
        {
            public function find(Station $station, array $equipmentIds, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $exceptReservationId = null): EloquentCollection
            {
                return $exceptReservationId === null
                    ? new EloquentCollection
                    : parent::find($station, $equipmentIds, $startsAt, $endsAt, $exceptReservationId);
            }
        });
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $competing = Reservation::factory()->for($this->station)->create([
            'status' => 'approved',
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(6),
        ]);
        $competing->items()->create(['equipment_item_id' => $equipment->id]);
        $cart = $this->cart([$equipment->id]);
        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$equipment]);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors([
                'reservation' => 'Cette sortie est désormais en conflit avec une autre réservation et n’a pas pu être remise immédiatement.',
            ]);

        $this->assertSame([$competing->id], Reservation::query()->pluck('id')->all());
        $this->assertSame(0, ConditionReport::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame(EquipmentCustodyStatus::Available, $equipment->fresh()?->custody_status);
        $this->assertSame([$equipment->id], session('qr_checkout.cart.equipment_item_ids'));
    }

    public function test_a_kit_can_be_removed_from_the_cart_within_the_station(): void
    {
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-OUT']);
        $foreignKit = Kit::factory()->create();

        $this->actingAs($this->ordinaryMember)
            ->withSession(['qr_checkout.cart' => $this->cart(kitIds: [$kit->id])])
            ->delete(route('checkouts.cart.kits.destroy', $foreignKit))
            ->assertNotFound();
        $this->assertSame([$kit->id], session('qr_checkout.cart.kit_ids'));

        $this->delete(route('checkouts.cart.kits.destroy', $kit))
            ->assertRedirect(route('checkouts.create'))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'KIT-OUT retiré du panier de sortie.']);
        $this->assertSame([], session('qr_checkout.cart.kit_ids', []));

        $this->revokeMaterialPermission($this->ordinaryMember, ReservationPolicy::CHECKOUTS_CREATE);
        $this->actingAs($this->ordinaryMember->fresh())
            ->delete(route('checkouts.cart.kits.destroy', $kit))
            ->assertForbidden();
    }

    public function test_member_requests_and_immediate_checkouts_report_every_reviewed_cart_error_in_french(): void
    {
        $first = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-A']);
        $second = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-B']);
        $blocked = EquipmentItem::factory()->for($this->station)->create(['custody_status' => 'checked_out']);

        $blockedCart = $this->cart([$blocked->id]);
        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $blockedCart])
            ->post(route('checkouts.store'), $this->payload($this->manager, $blockedCart, $this->endsAt(), [$blocked]))
            ->assertSessionHasErrors(['items' => 'Aucun matériel de ce panier n’est disponible pour la période sélectionnée.']);

        $cart = $this->cart([$first->id, $second->id]);
        $this->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->manager, $cart, $this->endsAt(), [$first]))
            ->assertSessionHasErrors(['items' => 'Confirmez l’état de chaque élément disponible dans le panier vérifié.']);

        $payload = $this->payload($this->manager, $cart, $this->endsAt(), [$first, $second]);
        $payload['items'][$second->id]['condition'] = 'damaged_usable';
        $payload['items'][$second->id]['notes'] = 'Bosse sur le boîtier.';
        $payload['items'][$second->id]['photos'] = [UploadedFile::fake()->image('bosse.jpg')];
        $this->post(route('checkouts.store'), $payload)
            ->assertSessionHasErrors(["items.{$second->id}.damage_acknowledged" => 'Confirmez les dommages enregistrés avant de remettre CAM-B.']);

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame([], Storage::disk('media')->allFiles());

        $this->flushSession();
        $this->actingAs($this->ordinaryMember)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $this->payload($this->ordinaryMember, $cart, $this->endsAt(), []))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('reservations.show', Reservation::query()->sole()))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Réservation créée pour approbation et remise.']);

        $this->assertSame(ReservationStatus::Requested, Reservation::query()->sole()->status);
        $this->assertFalse(session()->has('qr_checkout.cart'));
    }

    public function test_a_second_checkout_using_the_same_reviewed_state_cannot_issue_the_item_or_create_residue(): void
    {
        $secondManager = $this->createStationMember($this->station, 'manager');
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $endsAt = $this->endsAt();
        $cart = $this->cart([$equipment->id]);
        $firstPayload = $this->payload($this->manager, $cart, $endsAt, [$equipment]);
        $secondPayload = $this->payload($secondManager, $cart, $endsAt, [$equipment]);

        $this->actingAs($this->manager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $firstPayload)
            ->assertSessionHasNoErrors();

        $this->actingAs($secondManager)
            ->withSession(['qr_checkout.cart' => $cart])
            ->post(route('checkouts.store'), $secondPayload)
            ->assertSessionHasErrors('manifest');

        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(1, ConditionReport::query()->count());
        $this->assertSame(1, LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentCheckedOut)->count());
    }

    /**
     * @param  list<string>  $equipmentIds
     * @param  list<string>  $kitIds
     * @return array{station_id: int, equipment_item_ids: list<string>, kit_ids: list<string>}
     */
    private function cart(array $equipmentIds = [], array $kitIds = []): array
    {
        return [
            'station_id' => $this->station->id,
            'equipment_item_ids' => $equipmentIds,
            'kit_ids' => $kitIds,
        ];
    }

    private function endsAt(): string
    {
        return now($this->station->timezone)->addDay()->format('Y-m-d H:i:s');
    }

    /**
     * @param  array{station_id: int|null, equipment_item_ids: list<string>, kit_ids: list<string>}  $cart
     * @param  array<int, EquipmentItem>  $conditionItems
     * @return array<string, mixed>
     */
    private function payload(User $responsibleUser, array $cart, string $endsAt, array $conditionItems): array
    {
        $station = $this->station->fresh() ?? $this->station;
        $snapshot = app(CheckoutCart::class)->snapshot($station, $cart, Carbon::parse($endsAt, $station->timezone)->utc());
        $items = [];

        foreach ($conditionItems as $equipment) {
            $items[$equipment->id] = [
                'equipment_item_id' => $equipment->id,
                'condition' => $equipment->condition->value,
                'condition_confirmed' => true,
                'notes' => '',
                'damage_acknowledged' => false,
            ];
        }

        return [
            'purpose' => 'Mobile QR checkout test',
            'destination' => 'Studio floor',
            'ends_at' => $endsAt,
            'responsible_user_id' => $responsibleUser->id,
            'manifest_fingerprint' => $snapshot['fingerprint'],
            'items' => $items,
        ];
    }
}
