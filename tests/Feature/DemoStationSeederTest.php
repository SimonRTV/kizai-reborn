<?php

namespace Tests\Feature;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Maintenance\MaintenanceOverview;
use App\Actions\Maintenance\MaintenancePlanSchedule;
use App\Actions\Vehicles\SaveVehicle;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\HandoffMode;
use App\Enums\LedgerEventType;
use App\Enums\LocationType;
use App\Enums\ProductionStatus;
use App\Enums\ReservationStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Media;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\DemoStationSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class DemoStationSeederTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_it_seeds_a_large_coherent_television_operations_workspace(): void
    {
        $station = $this->seedDemoStation();
        $owner = User::query()->where('email', 'test@example.com')->firstOrFail();

        $this->assertSame('Télévision Démo Kizai', $station->name);
        $this->assertSame('CHF', $station->currency);
        $this->assertSame(9, $station->users()->count());
        $this->assertSame(12, $station->equipmentCategories()->count());
        $this->assertSame(9, $station->locations()->count());
        $this->assertSame(145, $station->equipmentItems()->count());
        $this->assertSame(15, $station->kits()->count());
        $this->assertSame(65, $station->reservations()->count());
        $this->assertSame(4, $station->invitations()->count());
        $this->assertGreaterThan(400, $station->ledgerEntries()->count());
        $this->assertSame($station->id, $owner->current_station_id);
        $this->assertSame('manager', $owner->membershipFor($station)?->getAttribute('role'));

        $expectedStatuses = [
            ReservationStatus::Completed->value => 30,
            ReservationStatus::CheckedOut->value => 5,
            ReservationStatus::ReturnPending->value => 2,
            ReservationStatus::Approved->value => 14,
            ReservationStatus::Requested->value => 5,
            ReservationStatus::Draft->value => 3,
            ReservationStatus::Rejected->value => 3,
            ReservationStatus::Cancelled->value => 3,
        ];

        foreach ($expectedStatuses as $status => $count) {
            $this->assertSame($count, $station->reservations()->where('status', $status)->count(), "Reservations with status {$status}");
        }

        $this->assertGreaterThan(10, $station->equipmentItems()->where('custody_status', EquipmentCustodyStatus::CheckedOut)->count());
        $this->assertSame(8, $station->equipmentItems()->where('custody_status', EquipmentCustodyStatus::PendingInspection)->count());
        $this->assertSame(5, $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Maintenance)->count());
        $this->assertSame(2, $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Missing)->count());
        // Three pool items plus the chassis of the archived van.
        $this->assertSame(4, $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Retired)->count());

        $issues = EquipmentIssue::query()->where('station_id', $station->id);
        $this->assertSame(7, (clone $issues)->where('type', '!=', EquipmentIssueType::Preventive)->where('status', EquipmentIssueStatus::Open)->count());
        $this->assertSame(6, (clone $issues)->where('type', '!=', EquipmentIssueType::Preventive)->where('status', EquipmentIssueStatus::Resolved)->count());
        $this->assertSame(18, (clone $issues)->where('type', EquipmentIssueType::Preventive)->where('status', EquipmentIssueStatus::Open)->count());
        $this->assertSame(3, (clone $issues)->where('type', EquipmentIssueType::Preventive)->where('status', EquipmentIssueStatus::Resolved)->count());
        $this->assertGreaterThan(200, ConditionReport::query()->where('station_id', $station->id)->count());

        $station->refresh();
        $ledgerCount = $station->ledgerEntries()->count();

        $this->assertSame(1, (int) $station->ledgerEntries()->min('sequence'));
        $this->assertSame($ledgerCount, (int) $station->ledgerEntries()->max('sequence'));
        $this->assertSame($ledgerCount, $station->ledgerEntries()->distinct()->count('sequence'));
        $this->assertSame($ledgerCount, $station->ledger_sequence);
        $this->assertGreaterThan(150, $station->ledgerEntries()->whereNotNull('reservation_id')->count());
        $this->assertSame(35, $station->ledgerEntries()->whereNotNull('kit_id')->count());

        // 73 pool kit memberships and the two van loadouts (chassis + 20 and chassis + 6 fitted items).
        $this->assertSame(101, DB::table('kit_items')->count());

        // Every pool item, kit and report is illustrated; vans and their control-room racks have no stock picture.
        $outsideLoadouts = fn (Builder $query) => $query
            ->whereDoesntHave('kits', fn (Builder $query) => $query->where('is_indivisible', true))
            ->whereDoesntHave('category', fn (Builder $query) => $query->where('name', SaveVehicle::CATEGORY_NAME));
        $this->assertSame(0, $station->equipmentItems()->where($outsideLoadouts)->doesntHave('attachments')->count());
        $this->assertSame(0, $station->kits()->where('is_indivisible', false)->doesntHave('attachments')->count());
        $this->assertSame(0, ConditionReport::query()->whereHas('equipmentItem', $outsideLoadouts)->doesntHave('attachments')->count());
        $this->assertSame(1, $station->equipmentItems()->where('asset_tag', 'CR1-008')->sole()->attachments()->count());

        $camera = $station->equipmentItems()->where('asset_tag', 'CAM-001')->sole();
        $kit = $station->kits()->where('asset_tag', 'KIT-ENG-01')->sole();
        $this->assertSame('sony-fx6.webp', $camera->attachments()->sole()->original_name);
        $this->assertSame('kit-eng.webp', $kit->attachments()->sole()->original_name);
        $this->actingAs($owner)->get($camera->image_url)->assertOk()->assertHeader('content-type', 'image/webp');
        $this->get($kit->thumbnail_url)->assertOk()->assertHeader('content-type', 'image/jpeg');
        $this->assertTrue(
            Reservation::query()
                ->where('station_id', $station->id)
                ->whereHas('items.equipmentItem', fn (Builder $query) => $query->where('station_id', '!=', $station->id))
                ->doesntExist(),
        );

        $attachment = DB::table('media_attachments')->where('attachable_type', ConditionReport::class)->first();
        $this->assertNotNull($attachment);
        $media = Media::query()->whereKey($attachment->media_id)->firstOrFail();
        $this->assertSame('private', $media->visibility);
        $this->assertSame($owner->id, $media->uploaded_by);
        $this->assertSame([DemoStationSeeder::EVIDENCE_TAG], $media->tags);
        $this->assertTrue($media->isEvidence());
        $this->assertSame('image/webp', $media->mime_type);
        Storage::disk('media')->assertExists($media->path);
    }

    public function test_the_production_vans_are_vehicles_with_an_indivisible_fitted_loadout(): void
    {
        $station = $this->seedDemoStation();

        $this->assertSame(3, $station->vehicles()->count());
        $this->assertSame(3, $station->ledgerEntries()->where('event_type', LedgerEventType::VehicleCreated)->count());

        $expectations = [
            DemoStationSeeder::OB_VAN_PLATE => ['location' => 'Car régie 1', 'licence' => 'C1', 'fitted' => 20, 'odometer' => 83912],
            DemoStationSeeder::ENG_VAN_PLATE => ['location' => 'Véhicule ENG 2', 'licence' => 'B', 'fitted' => 6, 'odometer' => 142015],
        ];

        foreach ($expectations as $plate => $expected) {
            $vehicle = $station->vehicles()->where('plate', $plate)->with(['equipmentItem.category', 'kit.equipmentItems', 'location'])->sole();
            $fitted = $vehicle->kit?->equipmentItems->reject(fn (EquipmentItem $item): bool => $item->id === $vehicle->equipment_item_id);

            $this->assertNull($vehicle->archived_at);
            $this->assertSame($expected['licence'], $vehicle->license_category);
            $this->assertSame($expected['odometer'], $vehicle->odometer_km);
            $this->assertSame(SaveVehicle::CATEGORY_NAME, $vehicle->equipmentItem->category?->name);
            $this->assertSame(EquipmentLifecycleStatus::Active, $vehicle->equipmentItem->lifecycle_status);
            $this->assertNotNull($vehicle->equipmentItem->purchase_price_cents);
            $this->assertSame($expected['location'], $vehicle->location?->name);
            $this->assertSame(LocationType::Vehicle, $vehicle->location->type);
            $this->assertStringNotContainsString($plate, (string) $vehicle->location->notes);
            $this->assertNotNull($vehicle->kit);
            $this->assertTrue($vehicle->kit->is_indivisible);
            $this->assertNull($vehicle->kit->archived_at);
            $this->assertTrue($vehicle->kit->equipmentItems->contains('id', $vehicle->equipment_item_id));
            $this->assertNotNull($fitted);
            $this->assertCount($expected['fitted'], $fitted);

            foreach ($fitted as $item) {
                $this->assertSame($vehicle->location_id, $item->current_location_id, "{$item->asset_tag} is in its van");
                $this->assertNotSame(EquipmentLifecycleStatus::Retired, $item->lifecycle_status);
                $this->assertSame(1, $item->kits()->count(), "{$item->asset_tag} belongs to the loadout only");
                $this->assertNotNull($item->purchase_price_cents);
            }
        }

        $obVan = $station->vehicles()->where('plate', DemoStationSeeder::OB_VAN_PLATE)->with('kit.equipmentItems')->sole();
        $obModels = $obVan->kit?->equipmentItems->pluck('model')->all() ?? [];
        foreach (['ATEM 4 M/E Constellation 4K', 'HDCU-3500', 'Bolero S', 'HyperDeck Extreme 8K HDR', 'MultiView 16', 'DM7 Compact', 'LV5600', 'Smart-UPS SRT 5000', 'SMPTE 311M 300 m'] as $model) {
            $this->assertContains($model, $obModels);
        }
        $this->assertSame(
            DemoStationSeeder::CONTROL_ROOM_CATEGORY,
            $station->equipmentItems()->where('model', 'ATEM 4 M/E Constellation 4K')->sole()->category?->name,
        );
        $engModels = $station->vehicles()->where('plate', DemoStationSeeder::ENG_VAN_PLATE)->sole()->kit?->equipmentItems()->pluck('model')->all() ?? [];
        $this->assertContains('LU800', $engModels);

        $archived = $station->vehicles()->whereNotNull('archived_at')->with(['equipmentItem', 'kit', 'location'])->sole();
        $this->assertSame(EquipmentLifecycleStatus::Retired, $archived->equipmentItem->lifecycle_status);
        $this->assertNotNull($archived->kit?->archived_at);
        $this->assertFalse((bool) $archived->location?->is_active);
        $this->assertSame('Ancien véhicule ENG 1', $archived->location?->name);
    }

    public function test_productions_group_reservations_crews_and_van_bookings(): void
    {
        $station = $this->seedDemoStation();
        $timezone = $station->timezone;

        $this->assertSame(7, $station->productions()->count());
        $this->assertSame(3, $station->productions()->where('status', ProductionStatus::Confirmed)->count());
        $this->assertSame(1, $station->productions()->where('status', ProductionStatus::Planned)->count());
        $this->assertSame(2, $station->productions()->where('status', ProductionStatus::Wrapped)->count());
        $this->assertSame(1, $station->productions()->where('status', ProductionStatus::Cancelled)->count());

        foreach ($station->productions()->with(['crew', 'leadUser'])->get() as $production) {
            $this->assertNotNull($production->code);
            $this->assertNotNull($production->leadUser);
            $this->assertGreaterThanOrEqual(3, $production->crew->count(), $production->name);
            $this->assertTrue($production->crew->every(fn (User $member): bool => filled($member->getRelation('pivot')->getAttribute('role_label'))));
        }

        $hockey = $station->productions()->where('code', 'SPORT-HCD-ZSC')->with('crew')->sole();
        $this->assertContains('Ingénieur vision', $hockey->crew->map(fn (User $member): mixed => $member->getRelation('pivot')->getAttribute('role_label'))->all());
        $this->assertTrue($hockey->starts_on->toDateString() <= now($timezone)->toDateString());
        $this->assertTrue($hockey->ends_on->toDateString() >= now($timezone)->toDateString());

        $linked = $station->reservations()->whereNotNull('production_id')->with('production')->get();
        $this->assertGreaterThanOrEqual(30, $linked->count());
        foreach ($linked as $reservation) {
            $startsOn = $reservation->starts_at->copy()->setTimezone($timezone)->toDateString();
            $production = $reservation->production;
            $this->assertInstanceOf(Production::class, $production);
            $this->assertTrue($startsOn >= $production->starts_on->toDateString() && $startsOn <= $production->ends_on->toDateString(), $reservation->title);

            if ($production->status === ProductionStatus::Cancelled) {
                $this->assertSame(ReservationStatus::Cancelled, $reservation->status);
            }
        }

        $obVan = $station->vehicles()->where('plate', DemoStationSeeder::OB_VAN_PLATE)->with('kit.equipmentItems')->sole();
        $engVan = $station->vehicles()->where('plate', DemoStationSeeder::ENG_VAN_PLATE)->sole();
        $this->assertSame(3, $station->reservations()->where('vehicle_id', $obVan->id)->count());
        $this->assertSame(2, $station->reservations()->where('vehicle_id', $engVan->id)->count());
        $this->assertSame(0, $station->reservations()->whereNotNull('vehicle_id')->whereNull('production_id')->count());

        $current = $station->reservations()->where('vehicle_id', $obVan->id)->where('status', ReservationStatus::CheckedOut)->with('items')->sole();
        $this->assertSame('SPORT-HCD-ZSC', $current->production?->code);
        $loadoutIds = $obVan->kit?->equipmentItems->pluck('id')->sort()->values()->all();
        $this->assertSame($loadoutIds, $current->items->where('source_kit_id', $obVan->kit_id)->pluck('equipment_item_id')->sort()->values()->all());
        $this->assertGreaterThan(0, $current->items->whereNull('source_kit_id')->count(), 'The OB van carries extra load');
        $this->assertSame(EquipmentCustodyStatus::CheckedOut, $obVan->equipmentItem->custody_status);
        $this->assertTrue($station->reservations()->where('vehicle_id', $obVan->id)->where('status', ReservationStatus::Approved)->where('starts_at', '>', now())->exists());
        $this->assertTrue($station->reservations()->where('vehicle_id', $engVan->id)->where('status', ReservationStatus::Approved)->where('starts_at', '>', now())->exists());

        foreach ([$obVan, $engVan] as $vehicle) {
            $readings = ConditionReport::query()->where('equipment_item_id', $vehicle->equipment_item_id)->get();
            $this->assertTrue($readings->isNotEmpty());
            $this->assertTrue($readings->every(fn (ConditionReport $report): bool => $report->odometer_km !== null));
            $this->assertSame($vehicle->odometer_km, $readings->max('odometer_km'));

            foreach ($readings->groupBy('reservation_id') as $tripReadings) {
                $checkout = $tripReadings->firstWhere('phase', ConditionReportPhase::Checkout);
                $return = $tripReadings->firstWhere('phase', ConditionReportPhase::ReturnAccepted);
                $this->assertNotNull($checkout);

                if ($return !== null) {
                    $this->assertGreaterThan($checkout->odometer_km, $return->odometer_km);
                }
            }
        }

        $this->assertSame(0, ConditionReport::query()->whereNotNull('odometer_km')->whereDoesntHave('equipmentItem.vehicle')->count());
    }

    public function test_maintenance_plans_and_open_work_orders_fill_the_maintenance_page(): void
    {
        $station = $this->seedDemoStation();
        $schedule = app(MaintenancePlanSchedule::class);
        $today = now($station->timezone)->startOfDay();

        $plans = $station->maintenancePlans()->with(['station', 'equipmentItem.vehicle'])->get();
        $states = $plans->map(fn ($plan): string => $schedule->state($plan, $today))->countBy();

        $this->assertCount(9, $plans);
        $this->assertSame(1, $states->get(MaintenancePlanSchedule::OVERDUE));
        $this->assertSame(4, $states->get(MaintenancePlanSchedule::DUE));
        $this->assertSame(4, $states->get(MaintenancePlanSchedule::SCHEDULED));
        $this->assertSame(2, $plans->whereNotNull('equipment_category_id')->count());
        $this->assertSame(2, $plans->whereNotNull('last_done_on')->count());
        $this->assertTrue($plans->contains(fn ($plan): bool => $plan->interval_km === 20000 && $plan->next_due_km !== null));

        $counts = app(MaintenanceOverview::class)->counts($station);
        $this->assertGreaterThan(10, $counts['due']);
        $this->assertSame(1, $counts['overdue']);
        $this->assertSame(5, $counts['in_progress']);
        $this->assertSame(1, $counts['late']);

        $repairs = EquipmentIssue::query()
            ->where('station_id', $station->id)
            ->where('status', EquipmentIssueStatus::Open)
            ->whereIn('type', [EquipmentIssueType::Damage, EquipmentIssueType::Maintenance])
            ->get();
        $this->assertCount(5, $repairs);
        foreach ($repairs as $repair) {
            $this->assertNotNull($repair->vendor);
            $this->assertNotNull($repair->expected_back_on);
            $this->assertNotNull($repair->scheduled_for);
        }
        $this->assertTrue($repairs->contains('vendor', 'Sony Professional Services'));
        $this->assertTrue($repairs->contains('vendor', 'Partenaire technique Zurich'));
        $this->assertGreaterThanOrEqual(3, $repairs->whereNotNull('cost_cents')->count());
    }

    public function test_the_demo_data_respects_the_application_rules(): void
    {
        $station = $this->seedDemoStation();

        $this->assertSame(LocationType::Studio, $station->locations()->where('name', 'Plateau du studio A')->sole()->type);

        $withoutValues = $station->equipmentItems()
            ->where(fn (Builder $query) => $query
                ->whereNull('acquired_on')
                ->orWhereNull('purchase_price_cents')
                ->orWhereNull('replacement_value_cents')
                ->orWhereNull('warranty_until')
                ->orWhereNull('supplier')
                ->orWhereNull('invoice_reference'))
            ->count();
        $this->assertSame(0, $withoutValues);
        $this->assertTrue($station->equipmentItems()->get()->every(fn (EquipmentItem $item): bool => $item->warranty_until > $item->acquired_on));

        $this->assertSame(0, DB::table('kit_items')
            ->join('kits', 'kits.id', '=', 'kit_items.kit_id')
            ->join('equipment_items', 'equipment_items.id', '=', 'kit_items.equipment_item_id')
            ->whereNull('kits.archived_at')
            ->whereIn('equipment_items.lifecycle_status', [EquipmentLifecycleStatus::Retired->value, EquipmentLifecycleStatus::Missing->value, EquipmentLifecycleStatus::Maintenance->value])
            ->count());
        $this->assertTrue($station->kits()->whereNull('archived_at')->with('homeLocation')->get()
            ->every(fn (Kit $kit): bool => $kit->is_indivisible || $kit->homeLocation?->type !== LocationType::Vehicle));

        $this->assertSame(0, ReservationItem::query()
            ->whereHas('reservation', fn (Builder $query) => $query->where('station_id', $station->id)->whereIn('status', [ReservationStatus::Requested, ReservationStatus::Approved]))
            ->whereHas('equipmentItem', fn (Builder $query) => $query->where('lifecycle_status', '!=', EquipmentLifecycleStatus::Active))
            ->count());

        $this->assertSame(0, $station->equipmentItems()
            ->whereHas('currentLocation', fn (Builder $query) => $query->where('type', LocationType::Vehicle))
            ->whereDoesntHave('kits', fn (Builder $query) => $query->where('is_indivisible', true))
            ->count());

        $members = $station->users()->get()->keyBy('id');
        foreach ($station->reservations()->get() as $reservation) {
            $requester = $members->get($reservation->requested_by_id);
            $responsible = $members->get($reservation->responsible_user_id);
            $this->assertInstanceOf(User::class, $requester);
            $this->assertInstanceOf(User::class, $responsible);

            if (! $requester->managesStation($station)) {
                $this->assertSame($requester->id, $responsible->id, "{$reservation->title} is booked by a member for themselves");
            }

            if ($reservation->handoff_mode === HandoffMode::SelfService) {
                $this->assertTrue($responsible->canSelfServiceFor($station), "{$reservation->title} uses self-service for an allowed person");
            }
        }
    }

    public function test_every_demo_member_receives_the_station_team_role(): void
    {
        $station = $this->seedDemoStation();
        $members = $station->users()->get();

        $this->assertCount(9, $members);

        foreach ($members as $member) {
            $this->assertTrue($member->hasRole((string) config('stations.team_role')), "{$member->email} has the team role");
            $this->assertNotNull($member->email_verified_at);
        }

        $member = User::query()->where('email', 'lea.meier@example.com')->firstOrFail();
        $member->update(['current_station_id' => $station->id]);

        $this->assertTrue($member->can('viewAny', EquipmentItem::class));
    }

    public function test_it_is_safe_to_run_the_demo_seeder_more_than_once(): void
    {
        $station = $this->seedDemoStation();
        [$legacy, $custom] = Media::query()->whereHas('conditionReports')->limit(2)->get()->all();
        $placeholder = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        foreach ([$legacy, $custom] as $media) {
            $media->update(['mime_type' => 'image/png', 'original_name' => 'return-0.png']);
        }
        Storage::disk($legacy->disk)->put($legacy->path, $placeholder);
        $legacyPath = $legacy->path;
        $customPath = $custom->path;
        $before = $this->snapshot($station);

        app(DemoStationSeeder::class)->run(app(RecordLedgerEntry::class));

        $this->assertSame('image/webp', $legacy->refresh()->mime_type);
        Storage::disk('media')->assertMissing($legacyPath);
        Storage::disk('media')->assertExists([$legacy->path, $legacy->thumbnail_path]);
        $this->assertSame($customPath, $custom->refresh()->path);
        $this->assertSame('return-0.png', $custom->original_name);
        $this->assertSame($before, $this->snapshot($station));
    }

    public function test_it_backfills_vans_productions_and_maintenance_on_an_earlier_demo_station(): void
    {
        app(DemoStationSeeder::class)->withoutProductionLayer()->run(app(RecordLedgerEntry::class));
        $station = Station::query()->where('slug', DemoStationSeeder::STATION_SLUG)->firstOrFail();

        $this->assertSame(116, $station->equipmentItems()->count());
        $this->assertSame(0, $station->vehicles()->count());
        $this->assertSame(0, $station->productions()->count());
        $this->assertSame(0, $station->maintenancePlans()->count());
        $this->assertSame(116, $station->equipmentItems()->whereNull('purchase_price_cents')->count());

        // Reproduce what the earlier demo seeder left behind.
        $engVanLocation = $station->locations()->where('name', 'Véhicule ENG 2')->sole();
        $station->locations()->where('name', 'Plateau du studio A')->update(['type' => LocationType::Storage]);
        $station->locations()->where('name', 'Car régie 1')->update(['notes' => 'Véhicule de retransmission extérieure ZH 451200.']);
        $engKit = $station->kits()->where('asset_tag', 'KIT-ENG-01')->sole();
        $retiredCamera = $engKit->equipmentItems()->whereHas('category', fn (Builder $query) => $query->where('name', 'Caméras'))->sole();
        $retiredCamera->update(['lifecycle_status' => EquipmentLifecycleStatus::Retired, 'retired_at' => now()]);
        $vanKit = $station->kits()->where('asset_tag', 'KIT-ENG-02')->sole();
        $vanKit->update(['home_location_id' => $engVanLocation->id]);
        $stray = $station->equipmentItems()->where('asset_tag', 'LGT-012')->sole();
        $stray->update(['current_location_id' => $engVanLocation->id]);
        $memberIds = $station->users()->wherePivot('role', 'member')->pluck('users.id');
        $reservation = $station->reservations()->whereIn('responsible_user_id', $memberIds)->orderBy('starts_at')->firstOrFail();
        $otherMemberId = $memberIds->first(fn (int $id): bool => $id !== $reservation->responsible_user_id);
        $reservation->update(['requested_by_id' => $otherMemberId]);
        $ledgerBefore = $station->ledgerEntries()->count();

        app(DemoStationSeeder::class)->run(app(RecordLedgerEntry::class));

        $this->assertSame(145, $station->equipmentItems()->count());
        $this->assertSame(65, $station->reservations()->count());
        $this->assertSame(3, $station->vehicles()->count());
        $this->assertSame(2, $station->vehicles()->whereNull('archived_at')->count());
        $this->assertSame(7, $station->productions()->count());
        $this->assertSame(9, $station->maintenancePlans()->count());
        $this->assertGreaterThanOrEqual(30, $station->reservations()->whereNotNull('production_id')->count());
        $this->assertSame(5, $station->reservations()->whereNotNull('vehicle_id')->count());
        $this->assertSame(0, $station->equipmentItems()->whereNull('purchase_price_cents')->count());
        $this->assertSame(5, $station->equipmentIssues()->whereNotNull('vendor')->where('status', EquipmentIssueStatus::Open)->where('type', '!=', EquipmentIssueType::Preventive)->count());
        $this->assertGreaterThan($ledgerBefore, $station->ledgerEntries()->count());

        $this->assertSame(LocationType::Studio, $station->locations()->where('name', 'Plateau du studio A')->sole()->type);
        $carRegie = $station->locations()->where('name', 'Car régie 1')->sole();
        $this->assertStringNotContainsString(DemoStationSeeder::OB_VAN_PLATE, (string) $carRegie->notes);
        $this->assertSame($carRegie->id, $station->vehicles()->where('plate', DemoStationSeeder::OB_VAN_PLATE)->sole()->location_id);
        $this->assertSame($engVanLocation->id, $station->vehicles()->where('plate', DemoStationSeeder::ENG_VAN_PLATE)->sole()->location_id);

        $engKit->refresh()->load('equipmentItems');
        $this->assertFalse($engKit->equipmentItems->contains('id', $retiredCamera->id));
        $this->assertTrue($engKit->equipmentItems->every(fn (EquipmentItem $item): bool => $item->lifecycle_status !== EquipmentLifecycleStatus::Retired));
        $this->assertTrue($station->ledgerEntries()->where('kit_id', $engKit->id)->where('event_type', LedgerEventType::KitMembershipChanged)->whereNotNull('actor_user_id')->exists());
        $this->assertNotSame($engVanLocation->id, $vanKit->refresh()->home_location_id);
        $this->assertSame('Zone éclairage', $stray->refresh()->currentLocation?->name);
        $this->assertSame($reservation->responsible_user_id, $reservation->refresh()->requested_by_id);

        $before = $this->snapshot($station);
        app(DemoStationSeeder::class)->run(app(RecordLedgerEntry::class));
        $this->assertSame($before, $this->snapshot($station));
    }

    private function seedDemoStation(): Station
    {
        app(DemoStationSeeder::class)->run(app(RecordLedgerEntry::class));

        return Station::query()->where('slug', DemoStationSeeder::STATION_SLUG)->firstOrFail();
    }

    /**
     * @return array<string, int>
     */
    private function snapshot(Station $station): array
    {
        return [
            'users' => User::query()->count(),
            'locations' => $station->locations()->count(),
            'categories' => $station->equipmentCategories()->count(),
            'equipment' => EquipmentItem::query()->where('station_id', $station->id)->count(),
            'kits' => $station->kits()->count(),
            'kit_items' => DB::table('kit_items')->count(),
            'reservations' => Reservation::query()->where('station_id', $station->id)->count(),
            'linked_reservations' => $station->reservations()->whereNotNull('production_id')->count(),
            'vehicles' => Vehicle::query()->where('station_id', $station->id)->count(),
            'productions' => $station->productions()->count(),
            'crew' => DB::table('production_user')->count(),
            'plans' => $station->maintenancePlans()->count(),
            'issues' => EquipmentIssue::query()->where('station_id', $station->id)->count(),
            'documented_issues' => EquipmentIssue::query()->where('station_id', $station->id)->whereNotNull('vendor')->count(),
            'reports' => ConditionReport::query()->where('station_id', $station->id)->count(),
            'ledger' => $station->ledgerEntries()->count(),
            'media' => Media::query()->count(),
            'notifications' => DB::table('notifications')->count(),
        ];
    }
}
