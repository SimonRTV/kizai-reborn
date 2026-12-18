<?php

namespace Tests\Feature;

use App\Enums\InventoryAuditResult;
use App\Enums\InventoryAuditStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Media;
use App\Models\Station;
use App\Models\User;
use App\Policies\InventoryAuditPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class InventoryAuditWorkflowTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private Location $targetLocation;

    private Location $otherLocation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation();
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->targetLocation = Location::factory()->for($this->station)->create(['name' => 'Stock principal']);
        $this->otherLocation = Location::factory()->for($this->station)->create(['name' => 'Studio']);
    }

    public function test_starting_an_audit_snapshots_only_equipment_physically_expected_at_the_location(): void
    {
        $expected = $this->equipmentAt($this->targetLocation);
        $inMaintenance = $this->equipmentAt($this->targetLocation, ['lifecycle_status' => 'maintenance', 'custody_status' => 'pending_inspection']);
        $this->equipmentAt($this->targetLocation, ['custody_status' => 'checked_out']);
        $this->equipmentAt($this->targetLocation, ['lifecycle_status' => 'retired']);
        $this->equipmentAt($this->targetLocation, ['lifecycle_status' => 'missing']);
        $this->equipmentAt($this->otherLocation);

        $response = $this->actingAs($this->manager)
            ->post(route('inventory-audits.store'), [
                'name' => 'Contrôle mensuel',
                'location_id' => $this->targetLocation->id,
            ])
            ->assertSessionHasNoErrors();

        $audit = InventoryAudit::query()->sole();
        $response->assertRedirect(route('inventory-audits.show', $audit))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Inventaire démarré.']);
        $ledgerEntry = LedgerEntry::query()->where('event_type', LedgerEventType::InventoryAuditStarted)->sole();

        $this->assertSame('Contrôle mensuel', $audit->name);
        $this->assertSame(InventoryAuditStatus::InProgress, $audit->status);
        $this->assertSame($this->manager->id, $audit->created_by_id);
        $this->assertEqualsCanonicalizing([$expected->id, $inMaintenance->id], $audit->items->pluck('equipment_item_id')->all());
        $this->assertTrue($audit->items->every(fn ($item): bool => $item->result === InventoryAuditResult::Pending && $item->expected));
        $this->assertSame('Inventaire démarré : Contrôle mensuel', $ledgerEntry->summary);
        $this->assertSame(['inventory_audit_id' => $audit->id, 'location_id' => $this->targetLocation->id, 'expected_count' => 2], $ledgerEntry->payload);
        $this->assertCount(2, $ledgerEntry->items);
        $this->assertNull($ledgerEntry->items->first()->before_state);
    }

    public function test_an_audit_needs_a_name_and_an_active_location_of_the_station(): void
    {
        $inactive = Location::factory()->for($this->station)->create(['is_active' => false]);
        $foreign = Location::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)
            ->post(route('inventory-audits.store'), ['name' => '', 'location_id' => $inactive->id])
            ->assertSessionHasErrors(['name', 'location_id']);
        $this->actingAs($this->manager)
            ->post(route('inventory-audits.store'), ['name' => str_repeat('a', 161), 'location_id' => $foreign->id])
            ->assertSessionHasErrors(['name', 'location_id']);

        $this->assertTrue(InventoryAudit::query()->doesntExist());
    }

    public function test_scans_classify_present_moved_and_unknown_assets_before_explicit_reconciliation(): void
    {
        $expected = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'EXPECTED']);
        $moved = $this->equipmentAt($this->otherLocation, ['asset_tag' => 'MOVED']);
        $audit = $this->createAudit([$expected]);

        $this->actingAs($this->manager)
            ->postJson(route('inventory-audits.scans.store', $audit), ['code' => $expected->asset_tag])
            ->assertOk()
            ->assertJsonPath('expected_count', 1)
            ->assertJsonPath('scanned_count', 1)
            ->assertJsonPath('remaining_count', 0)
            ->assertJsonPath('discrepancy_count', 0)
            ->assertJsonPath('items.0.result', 'present')
            ->assertJsonPath('items.0.equipment_item.asset_tag', 'EXPECTED')
            ->assertJsonPath('items.0.equipment_item.current_location.name', 'Stock principal')
            ->assertJsonPath('items.0.scanned_by.id', $this->manager->id);
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => $moved->asset_tag])
            ->assertOk()
            ->assertJsonPath('discrepancy_count', 1);
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'UNKNOWN-CODE'])
            ->assertOk()
            ->assertJsonPath('discrepancy_count', 2)
            ->assertJsonPath('items.2.result', 'unknown')
            ->assertJsonPath('items.2.raw_code', 'UNKNOWN-CODE')
            ->assertJsonPath('items.2.equipment_item', null);

        $movedItem = $audit->items()->where('equipment_item_id', $moved->id)->sole();

        $this->assertSame(InventoryAuditResult::Present, $audit->items()->where('equipment_item_id', $expected->id)->sole()->result);
        $this->assertSame(InventoryAuditResult::Moved, $movedItem->result);
        $this->assertFalse($movedItem->expected);
        $this->assertSame($this->otherLocation->id, $movedItem->expected_location_id);
        $this->assertSame($this->targetLocation->id, $movedItem->observed_location_id);
        $this->assertSame(InventoryAuditResult::Unknown, $audit->items()->whereNull('equipment_item_id')->sole()->result);
        $this->assertSame($this->otherLocation->id, $moved->fresh()->current_location_id);
        $this->assertSame(3, LedgerEntry::query()->where('event_type', LedgerEventType::InventoryAuditScanRecorded)->count());
    }

    public function test_duplicate_unknown_scans_keep_one_item_but_ledger_every_scan(): void
    {
        $audit = $this->createAudit([]);

        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => '  LOST-1  '])->assertOk();
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'LOST-1'])->assertOk();

        $this->assertSame(1, $audit->items()->count());
        $this->assertSame('LOST-1', $audit->items()->sole()->raw_code);
        $this->assertSame(2, LedgerEntry::query()->where('event_type', LedgerEventType::InventoryAuditScanRecorded)->count());
        $this->assertSame('unknown', LedgerEntry::query()->latest('sequence')->first()->payload['result']);
    }

    public function test_scanning_a_kit_records_every_member(): void
    {
        $first = $this->equipmentAt($this->targetLocation);
        $second = $this->equipmentAt($this->otherLocation);
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-1']);
        $kit->equipmentItems()->attach([$first->id, $second->id]);
        $audit = $this->createAudit([$first]);

        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'KIT-1'])->assertOk();

        $this->assertSame(InventoryAuditResult::Present, $audit->items()->where('equipment_item_id', $first->id)->sole()->result);
        $this->assertSame(InventoryAuditResult::Moved, $audit->items()->where('equipment_item_id', $second->id)->sole()->result);
        $this->assertCount(2, LedgerEntry::query()->sole()->items);
    }

    public function test_scan_codes_accept_long_qr_urls(): void
    {
        $audit = $this->createAudit([]);
        $code = 'https://example.test/'.str_repeat('a', 2048 - 21);

        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => $code])->assertOk();
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => $code.'b'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'Le texte code scanné ne doit pas contenir plus de 2048 caractères.']);
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => ''])
            ->assertJsonValidationErrors(['code' => 'Le champ code scanné est obligatoire.']);

        $this->assertSame(2048, strlen($audit->items()->sole()->raw_code));
    }

    public function test_completion_keeps_evidence_and_only_applies_selected_projection_corrections(): void
    {
        $present = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'PRESENT']);
        $missing = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'MISSING']);
        $unselected = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'UNSELECTED']);
        $moved = $this->equipmentAt($this->otherLocation, ['asset_tag' => 'MOVED-HERE']);
        $audit = $this->createAudit([$present, $missing, $unselected]);

        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => $present->asset_tag])->assertOk();
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => $moved->asset_tag])->assertOk();
        $this->post(route('inventory-audits.complete', $audit), [
            'move_equipment_item_ids' => [$moved->id],
            'missing_equipment_item_ids' => [$missing->id],
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('inventory-audits.show', $audit))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Inventaire terminé et rapprochement enregistré.']);

        $audit->refresh();
        $ledgerEntry = LedgerEntry::query()->where('event_type', LedgerEventType::InventoryAuditCompleted)->sole();

        $this->assertSame(InventoryAuditStatus::Completed, $audit->status);
        $this->assertSame($this->manager->id, $audit->completed_by_id);
        $this->assertNotNull($audit->completed_at);
        $this->assertSame(InventoryAuditResult::Missing, $audit->items()->where('equipment_item_id', $missing->id)->sole()->result);
        $this->assertSame(InventoryAuditResult::Missing, $audit->items()->where('equipment_item_id', $unselected->id)->sole()->result);
        $this->assertSame($this->targetLocation->id, $moved->fresh()->current_location_id);
        $this->assertNull($missing->fresh()->current_location_id);
        $this->assertSame('missing', $missing->fresh()->lifecycle_status->value);
        $this->assertSame('active', $present->fresh()->lifecycle_status->value);
        $this->assertSame('active', $unselected->fresh()->lifecycle_status->value);
        $this->assertSame($this->targetLocation->id, $unselected->fresh()->current_location_id);
        $this->assertSame(['missing' => 2, 'moved' => 1, 'present' => 1], collect($ledgerEntry->payload['counts'])->sortKeys()->all());
        $this->assertSame([$moved->id], $ledgerEntry->payload['moved_equipment_item_ids']);
        $this->assertSame([$missing->id], $ledgerEntry->payload['missing_equipment_item_ids']);
        $this->assertCount(2, $ledgerEntry->items);
    }

    public function test_completion_rejects_invalid_corrections_and_rolls_back(): void
    {
        $present = $this->equipmentAt($this->targetLocation);
        $pending = $this->equipmentAt($this->targetLocation);
        $moved = $this->equipmentAt($this->otherLocation, ['asset_tag' => 'MOVED-OUT']);
        $audit = $this->createAudit([$present, $pending]);
        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => $present->asset_tag])->assertOk();
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => $moved->asset_tag])->assertOk();

        $this->post(route('inventory-audits.complete', $audit), ['move_equipment_item_ids' => [$present->id]])
            ->assertSessionHasErrors(['move_equipment_item_ids' => 'Seuls les matériels trouvés hors emplacement peuvent être déplacés.']);
        $this->post(route('inventory-audits.complete', $audit), ['missing_equipment_item_ids' => [$present->id]])
            ->assertSessionHasErrors(['missing_equipment_item_ids' => 'Seuls les matériels non retrouvés peuvent être déclarés manquants.']);
        $this->post(route('inventory-audits.complete', $audit), [
            'move_equipment_item_ids' => [$moved->id],
            'missing_equipment_item_ids' => [$moved->id],
        ])->assertSessionHasErrors(['inventory_audit' => 'Un même matériel ne peut pas être déplacé et déclaré manquant.']);
        $this->post(route('inventory-audits.complete', $audit), ['missing_equipment_item_ids' => [(string) Str::ulid()]])
            ->assertSessionHasErrors('missing_equipment_item_ids.0');

        $moved->update(['custody_status' => 'checked_out']);
        $this->post(route('inventory-audits.complete', $audit), ['move_equipment_item_ids' => [$moved->id]])
            ->assertSessionHasErrors(['inventory_audit' => 'Le matériel MOVED-OUT est actuellement sorti et ne peut pas être rapproché.']);

        $this->assertSame(InventoryAuditStatus::InProgress, $audit->fresh()->status);
        $this->assertSame(InventoryAuditResult::Pending, $audit->items()->where('equipment_item_id', $pending->id)->sole()->result);
        $this->assertSame($this->otherLocation->id, $moved->fresh()->current_location_id);
        $this->assertTrue(LedgerEntry::query()->where('event_type', LedgerEventType::InventoryAuditCompleted)->doesntExist());
    }

    public function test_a_completed_audit_cannot_be_scanned_or_completed_again(): void
    {
        $audit = $this->createAudit([]);
        $this->actingAs($this->manager)->post(route('inventory-audits.complete', $audit))->assertSessionHasNoErrors();

        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'ANY'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['inventory_audit' => 'Cet inventaire est déjà terminé.']);
        $this->post(route('inventory-audits.complete', $audit))
            ->assertSessionHasErrors(['inventory_audit' => 'Cet inventaire est déjà terminé.']);

        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_declaring_equipment_missing_opens_an_issue_and_notifies_the_other_managers(): void
    {
        $this->station->update(['name' => 'Studio Nord']);
        $owner = $this->createStationMember($this->station, 'manager');
        $missing = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'LOST-1']);
        $alreadyTracked = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'LOST-2']);
        $tracked = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $alreadyTracked->id,
            'type' => 'missing',
        ]);
        $unselected = $this->equipmentAt($this->targetLocation);
        $audit = $this->createAudit([$missing, $alreadyTracked, $unselected], ['name' => 'Contrôle mensuel']);

        $this->actingAs($this->manager)
            ->post(route('inventory-audits.complete', $audit), [
                'missing_equipment_item_ids' => [$missing->id, $alreadyTracked->id],
            ])
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->where('equipment_item_id', $missing->id)->sole();
        $ledgerEntry = LedgerEntry::query()->where('event_type', LedgerEventType::InventoryAuditCompleted)->sole();

        $this->assertSame('missing', $issue->type->value);
        $this->assertSame('open', $issue->status->value);
        $this->assertSame($this->station->id, $issue->station_id);
        $this->assertSame($this->manager->id, $issue->opened_by_id);
        $this->assertSame('Non retrouvé lors de l’inventaire « Contrôle mensuel » (Stock principal).', $issue->description);
        $this->assertSame([$issue->id], $ledgerEntry->payload['opened_issue_ids']);
        $this->assertSame([$tracked->id], EquipmentIssue::query()->where('equipment_item_id', $alreadyTracked->id)->pluck('id')->all());
        $this->assertTrue(EquipmentIssue::query()->where('equipment_item_id', $unselected->id)->doesntExist());
        $this->assertSame('missing', $missing->fresh()->lifecycle_status->value);

        $notification = $owner->notifications()->sole();
        $this->assertSame('equipment', $notification->data['category']);
        $this->assertSame('Nouvel incident matériel', $notification->data['title']);
        $this->assertSame('[Studio Nord] Matériel manquant signalé pour LOST-1.', $notification->data['body']);
        $this->assertSame($issue->id, $notification->data['issue_id']);
        $this->assertSame(0, $this->manager->notifications()->count());

        $this->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('issues.data', fn ($issues) => collect($issues)->pluck('id')->contains($issue->id)));
    }

    public function test_missing_equipment_found_during_a_later_audit_is_reactivated(): void
    {
        $reporter = $this->createStationMember($this->station);
        $found = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'FOUND-1',
            'condition' => 'good',
            'lifecycle_status' => 'missing',
            'current_location_id' => null,
        ]);
        $lostOnReturn = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'FOUND-2',
            'condition' => 'missing',
            'lifecycle_status' => 'missing',
            'current_location_id' => null,
        ]);
        $missingIssue = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $found->id,
            'opened_by_id' => $reporter->id,
            'type' => 'missing',
        ]);
        $damageIssue = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $found->id,
            'type' => 'damage',
        ]);
        $audit = $this->createAudit([], ['name' => 'Contrôle du stock']);

        $this->actingAs($this->manager)
            ->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'FOUND-1'])
            ->assertOk()
            ->assertJsonPath('reactivated_asset_tags', ['FOUND-1'])
            ->assertJsonPath('items.0.result', 'moved')
            ->assertJsonPath('items.0.equipment_item.lifecycle_status', 'active');
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'FOUND-1'])
            ->assertOk()
            ->assertJsonPath('reactivated_asset_tags', []);
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'FOUND-2'])
            ->assertOk()
            ->assertJsonPath('reactivated_asset_tags', ['FOUND-2']);
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'NOPE'])
            ->assertOk()
            ->assertJsonPath('reactivated_asset_tags', []);

        $found->refresh();
        $missingIssue->refresh();
        $ledgerEntry = LedgerEntry::query()
            ->where('event_type', LedgerEventType::EquipmentReturnedToService)
            ->orderBy('sequence')
            ->firstOrFail();

        $this->assertSame('active', $found->lifecycle_status->value);
        $this->assertSame('good', $found->condition->value);
        $this->assertSame($this->targetLocation->id, $found->current_location_id);
        $this->assertSame('active', $lostOnReturn->fresh()->lifecycle_status->value);
        $this->assertSame('worn', $lostOnReturn->fresh()->condition->value);
        $this->assertSame('resolved', $missingIssue->status->value);
        $this->assertSame($this->manager->id, $missingIssue->resolved_by_id);
        $this->assertSame('Retrouvé lors de l’inventaire « Contrôle du stock ».', $missingIssue->resolution_notes);
        $this->assertSame('open', $damageIssue->fresh()->status->value);
        $this->assertSame(2, LedgerEntry::query()->where('event_type', LedgerEventType::EquipmentReturnedToService)->count());
        $this->assertSame('Matériel manquant retrouvé : FOUND-1', $ledgerEntry->summary);
        $this->assertSame($audit->id, $ledgerEntry->payload['inventory_audit_id']);
        $this->assertSame([$missingIssue->id], $ledgerEntry->payload['resolved_issue_ids']);
        $this->assertSame('missing', $ledgerEntry->items->sole()->before_state['lifecycle_status']);
        $this->assertSame('active', $ledgerEntry->items->sole()->after_state['lifecycle_status']);
        $this->assertSame('equipment_issue_resolved', $reporter->notifications()->sole()->data['kind']);

        $this->post(route('inventory-audits.complete', $audit), ['move_equipment_item_ids' => [$found->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->targetLocation->id, $found->fresh()->current_location_id);
        $this->assertSame('active', $found->fresh()->lifecycle_status->value);
    }

    public function test_found_equipment_that_cannot_be_used_goes_to_maintenance_and_keeps_a_location_when_the_audit_is_cancelled(): void
    {
        $brokenMonitor = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'MON-1',
            'condition' => 'unusable',
            'lifecycle_status' => 'missing',
            'current_location_id' => null,
        ]);
        $repair = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $brokenMonitor->id,
            'type' => 'maintenance',
            'maintenance_started_at' => now()->subWeeks(3),
        ]);
        $unusableLens = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'LENS-1',
            'condition' => 'unusable',
            'lifecycle_status' => 'missing',
            'current_location_id' => null,
        ]);
        $startedRecorder = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'REC-1',
            'condition' => 'good',
            'lifecycle_status' => 'missing',
            'current_location_id' => null,
        ]);
        EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $startedRecorder->id,
            'type' => 'preventive',
            'maintenance_started_at' => now()->subWeek(),
        ]);
        $audit = $this->createAudit([], ['name' => 'Contrôle du stock']);

        $this->actingAs($this->manager);

        foreach (['MON-1', 'LENS-1', 'REC-1'] as $code) {
            $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => $code])
                ->assertOk()
                ->assertJsonPath('reactivated_asset_tags', []);
        }

        $this->post(route('inventory-audits.cancel', $audit))->assertSessionHasNoErrors();

        foreach ([$brokenMonitor, $unusableLens, $startedRecorder] as $equipment) {
            $equipment->refresh();

            $this->assertSame('maintenance', $equipment->lifecycle_status->value, $equipment->asset_tag);
            $this->assertSame($this->targetLocation->id, $equipment->current_location_id, $equipment->asset_tag);
        }

        $this->assertSame('unusable', $brokenMonitor->condition->value);
        $this->assertSame('open', $repair->fresh()->status->value);
        $this->assertSame(1, EquipmentIssue::query()->where('equipment_item_id', $brokenMonitor->id)->count());

        $check = EquipmentIssue::query()->where('equipment_item_id', $unusableLens->id)->sole();

        $this->assertSame('maintenance', $check->type->value);
        $this->assertSame('open', $check->status->value);
        $this->assertNotNull($check->maintenance_started_at);
        $this->assertSame(1, EquipmentIssue::query()->where('equipment_item_id', $startedRecorder->id)->count());
    }

    public function test_an_audit_can_be_cancelled_without_marking_anything_missing(): void
    {
        $pending = $this->equipmentAt($this->targetLocation);
        $scanned = $this->equipmentAt($this->targetLocation);
        $audit = $this->createAudit([$pending, $scanned], ['name' => 'Démarré par erreur']);
        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => $scanned->asset_tag])->assertOk();

        $this->post(route('inventory-audits.cancel', $audit))
            ->assertRedirect(route('inventory-audits.index'))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Inventaire annulé. Aucun écart n’a été reporté.']);

        $audit->refresh();
        $ledgerEntry = LedgerEntry::query()->orderByDesc('sequence')->firstOrFail();

        $this->assertSame(InventoryAuditStatus::Cancelled, $audit->status);
        $this->assertSame('Annulée', $audit->status->label());
        $this->assertSame($this->manager->id, $audit->completed_by_id);
        $this->assertNotNull($audit->completed_at);
        $this->assertSame(InventoryAuditResult::Pending, $audit->items()->where('equipment_item_id', $pending->id)->sole()->result);
        $this->assertSame(InventoryAuditResult::Present, $audit->items()->where('equipment_item_id', $scanned->id)->sole()->result);
        $this->assertSame('active', $pending->fresh()->lifecycle_status->value);
        $this->assertSame($this->targetLocation->id, $pending->fresh()->current_location_id);
        $this->assertTrue(EquipmentIssue::query()->doesntExist());
        $this->assertSame('Inventaire annulé : Démarré par erreur', $ledgerEntry->summary);
        $this->assertSame('inventory_audit.cancelled', $ledgerEntry->event_type->value);
        $this->assertSame('Inventaire annulé', $ledgerEntry->event_type->label());
        $this->assertSame(['inventory_audit_id' => $audit->id, 'location_id' => $this->targetLocation->id], $ledgerEntry->payload);
        $this->assertCount(0, $ledgerEntry->items);

        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'ANY'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['inventory_audit' => 'Cet inventaire a été annulé.']);
        $this->post(route('inventory-audits.complete', $audit))
            ->assertSessionHasErrors(['inventory_audit' => 'Cet inventaire a été annulé.']);
        $this->post(route('inventory-audits.cancel', $audit))
            ->assertSessionHasErrors(['inventory_audit' => 'Cet inventaire a été annulé.']);

        $this->get(route('inventory-audits.show', $audit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('isOpen', false)
                ->where('isCancelled', true)
                ->where('audit.status', 'cancelled')
                ->where('audit.completed_by.id', $this->manager->id));
        $this->get(route('inventory-audits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('audits.data.0.status', 'cancelled')
                ->where('audits.data.0.discrepancy_count', 0));
    }

    public function test_a_completed_audit_cannot_be_cancelled(): void
    {
        $audit = $this->createAudit([]);
        $this->actingAs($this->manager)->post(route('inventory-audits.complete', $audit))->assertSessionHasNoErrors();

        $this->post(route('inventory-audits.cancel', $audit))
            ->assertSessionHasErrors(['inventory_audit' => 'Cet inventaire est déjà terminé.']);

        $this->assertSame(InventoryAuditStatus::Completed, $audit->fresh()->status);
    }

    public function test_cancelling_an_audit_is_manager_only_and_station_scoped(): void
    {
        $audit = $this->createAudit([]);

        $this->actingAs($this->createStationMember($this->station))
            ->post(route('inventory-audits.cancel', $audit))
            ->assertForbidden();
        $this->actingAs($this->createStationMember($this->createStation(), 'manager'))
            ->post(route('inventory-audits.cancel', $audit))
            ->assertNotFound();

        $viewer = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($viewer, InventoryAuditPolicy::MANAGE);
        $this->actingAs($viewer)->post(route('inventory-audits.cancel', $audit))->assertForbidden();

        $this->assertSame(InventoryAuditStatus::InProgress, $audit->fresh()->status);
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_a_second_audit_in_progress_on_the_same_location_is_refused(): void
    {
        $first = $this->createAudit([]);
        $payload = ['name' => 'Doublon', 'location_id' => $this->targetLocation->id];

        $this->actingAs($this->manager)
            ->post(route('inventory-audits.store'), $payload)
            ->assertSessionHasErrors(['location_id' => 'Un inventaire est déjà en cours pour cet emplacement. Terminez-le ou annulez-le avant d’en démarrer un autre.']);
        $this->assertSame(1, InventoryAudit::query()->count());

        $this->post(route('inventory-audits.store'), ['name' => 'Studio', 'location_id' => $this->otherLocation->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, InventoryAudit::query()->count());

        $this->post(route('inventory-audits.cancel', $first))->assertSessionHasNoErrors();
        $this->post(route('inventory-audits.store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame(
            ['cancelled' => 1, 'in_progress' => 1],
            InventoryAudit::query()->where('location_id', $this->targetLocation->id)->pluck('status')->countBy(fn (InventoryAuditStatus $status): string => $status->value)->sortKeys()->all(),
        );
    }

    public function test_index_lists_station_audits_with_unified_discrepancy_counts(): void
    {
        $expected = $this->equipmentAt($this->targetLocation);
        $pending = $this->equipmentAt($this->targetLocation);
        $moved = $this->equipmentAt($this->otherLocation);
        $audit = $this->createAudit([$expected, $pending]);
        $this->actingAs($this->manager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => $expected->asset_tag])->assertOk();
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => $moved->asset_tag])->assertOk();
        $this->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'NOPE'])->assertOk();
        $this->post(route('inventory-audits.complete', $audit))->assertSessionHasNoErrors();
        InventoryAudit::factory()->for($this->createStation())->create();
        Location::factory()->for($this->station)->create(['name' => 'Ancien dépôt', 'is_active' => false]);

        $this->get(route('inventory-audits.index'))
            ->assertOk()
            ->assertSee('>Inventaires physiques - '.config('app.name').'</title>', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory-audits/Index')
                ->has('audits.data', 1)
                ->where('audits.data.0.id', $audit->id)
                ->where('audits.data.0.location.name', 'Stock principal')
                ->where('audits.data.0.expected_count', 2)
                ->where('audits.data.0.scanned_count', 3)
                ->where('audits.data.0.discrepancy_count', 3)
                ->where('audits.current_page', 1)
                ->where('locations', fn ($locations) => collect($locations)->pluck('name')->all() === ['Stock principal', 'Studio']));
    }

    public function test_show_renders_the_audit_with_its_items(): void
    {
        $expected = $this->equipmentAt($this->targetLocation, ['asset_tag' => 'CAM-1']);
        $audit = $this->createAudit([$expected], ['name' => 'Contrôle caméras']);

        $this->actingAs($this->manager)
            ->get(route('inventory-audits.show', $audit))
            ->assertOk()
            ->assertSee('>Contrôle caméras - '.config('app.name').'</title>', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory-audits/Show')
                ->where('isOpen', true)
                ->where('timezone', $this->station->timezone)
                ->where('audit.name', 'Contrôle caméras')
                ->where('audit.status', 'in_progress')
                ->where('audit.location.name', 'Stock principal')
                ->where('audit.created_by.id', $this->manager->id)
                ->where('audit.items.0.result', 'pending')
                ->where('audit.items.0.equipment_item.asset_tag', 'CAM-1')
                ->where('audit.items.0.equipment_item.image_url', null)
                ->missing('audit.items.0.equipment_item.attachments'));
    }

    public function test_inventory_audits_are_manager_only_and_station_scoped(): void
    {
        $member = $this->createStationMember($this->station);
        $audit = $this->createAudit([]);

        $this->actingAs($member)->get(route('inventory-audits.index'))->assertForbidden();
        $this->actingAs($member)->get(route('inventory-audits.show', $audit))->assertForbidden();
        $this->actingAs($member)->post(route('inventory-audits.store'), ['name' => 'X', 'location_id' => $this->targetLocation->id])->assertForbidden();
        $this->actingAs($member)->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'X'])->assertForbidden();
        $this->actingAs($member)->post(route('inventory-audits.complete', $audit))->assertForbidden();

        $foreignManager = $this->createStationMember($this->createStation(), 'manager');

        $this->actingAs($foreignManager)->get(route('inventory-audits.show', $audit))->assertNotFound();
        $this->actingAs($foreignManager)->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'X'])->assertNotFound();
        $this->actingAs($foreignManager)->post(route('inventory-audits.complete', $audit))->assertNotFound();
        $this->get('/inventory-audits/not-a-ulid')->assertNotFound();

        $this->assertSame(InventoryAuditStatus::InProgress, $audit->fresh()->status);
    }

    public function test_managers_without_the_audit_permissions_are_forbidden(): void
    {
        $audit = $this->createAudit([]);
        $viewer = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($viewer, InventoryAuditPolicy::MANAGE);

        $this->actingAs($viewer)->get(route('inventory-audits.show', $audit))->assertOk();
        $this->actingAs($viewer)->post(route('inventory-audits.store'), ['name' => 'X', 'location_id' => $this->targetLocation->id])->assertForbidden();
        $this->actingAs($viewer)->postJson(route('inventory-audits.scans.store', $audit), ['code' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->post(route('inventory-audits.complete', $audit))->assertForbidden();

        $this->revokeMaterialPermission($this->manager, InventoryAuditPolicy::VIEW);
        $this->actingAs($this->manager)->get(route('inventory-audits.index'))->assertForbidden();
    }

    public function test_show_and_scan_query_counts_do_not_grow_with_the_number_of_items(): void
    {
        $small = $this->createAudit([$this->equipmentWithImageAt($this->targetLocation)]);
        $large = $this->createAudit(array_map(fn (): EquipmentItem => $this->equipmentWithImageAt($this->targetLocation), range(1, 5)));
        $this->actingAs($this->manager)->get(route('inventory-audits.show', $small))->assertOk();

        $this->assertSame(
            $this->countQueries(fn () => $this->get(route('inventory-audits.show', $small))->assertOk()),
            $this->countQueries(fn () => $this->get(route('inventory-audits.show', $large))->assertOk()),
        );
        $this->assertSame(
            $this->countQueries(fn () => $this->postJson(route('inventory-audits.scans.store', $small), ['code' => 'NOPE'])->assertOk()),
            $this->countQueries(fn () => $this->postJson(route('inventory-audits.scans.store', $large), ['code' => 'NOPE'])
                ->assertOk()
                ->assertJsonCount(6, 'items')
                ->assertJsonMissingPath('items.0.equipment_item.attachments')),
        );
    }

    private function equipmentWithImageAt(Location $location): EquipmentItem
    {
        $equipment = $this->equipmentAt($location);
        $equipment->attachments()->attach(Media::factory()->create(['uploaded_by' => $this->manager->id]));

        return $equipment;
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function equipmentAt(Location $location, array $attributes = []): EquipmentItem
    {
        return EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $location->id,
            ...$attributes,
        ]);
    }

    /**
     * @param  list<EquipmentItem>  $equipment
     * @param  array<string, mixed>  $attributes
     */
    private function createAudit(array $equipment, array $attributes = []): InventoryAudit
    {
        $audit = InventoryAudit::factory()->for($this->station)->create([
            'location_id' => $this->targetLocation->id,
            'created_by_id' => $this->manager->id,
            'status' => 'in_progress',
            ...$attributes,
        ]);

        foreach ($equipment as $item) {
            $audit->items()->create([
                'equipment_item_id' => $item->id,
                'expected_location_id' => $this->targetLocation->id,
            ]);
        }

        return $audit;
    }
}
