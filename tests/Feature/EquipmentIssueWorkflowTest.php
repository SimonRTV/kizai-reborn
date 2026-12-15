<?php

namespace Tests\Feature;

use App\Enums\LedgerEventType;
use App\Models\ConditionReport;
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
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentIssueWorkflowTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $borrower;

    private Location $location;

    private Location $returnLocation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['self_return_requires_inspection' => true]);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->borrower = $this->createStationMember($this->station, 'member', canAutoApprove: true, canSelfService: true);
        $this->location = Location::factory()->for($this->station)->create(['name' => 'Equipment room']);
        $this->returnLocation = Location::factory()->for($this->station)->create(['name' => 'Return desk']);
    }

    public function test_resolving_an_issue_preserves_active_reservation_custody(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'condition' => 'damaged_usable',
            'custody_status' => 'checked_out',
        ]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'status' => 'checked_out',
        ]);
        $reservation->items()->create([
            'equipment_item_id' => $equipment->id,
            'status' => 'issued',
            'issued_at' => now(),
        ]);
        $issue = $this->createIssue($equipment, ['reservation_id' => $reservation->id, 'type' => 'damage']);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'worn',
                'lifecycle_status' => 'active',
                'location_id' => $this->returnLocation->id,
                'resolution_notes' => 'Damage stabilized while the equipment remains in field custody.',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Incident matériel résolu.']);

        $this->assertSame('resolved', $issue->fresh()->status->value);
        $this->assertSame('checked_out', $equipment->fresh()->custody_status->value);
        $this->assertSame($this->location->id, $equipment->fresh()->current_location_id);
    }

    public function test_resolving_as_retired_follows_the_retirement_rules(): void
    {
        $checkedOut = EquipmentItem::factory()->for($this->station)->create(['custody_status' => 'checked_out', 'current_location_id' => $this->location->id]);
        $checkedOutIssue = $this->createIssue($checkedOut);
        $payload = [
            'condition' => 'unusable',
            'lifecycle_status' => 'retired',
            'location_id' => $this->location->id,
            'resolution_notes' => 'Irréparable.',
        ];

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $checkedOutIssue), $payload)
            ->assertSessionHasErrors(['lifecycle_status' => 'Un matériel sorti ou en attente de retour ne peut pas être retiré du service.']);
        $this->assertSame('open', $checkedOutIssue->fresh()->status->value);
        $this->assertSame('active', $checkedOut->fresh()->lifecycle_status->value);

        $available = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $issue = $this->createIssue($available);
        $this->revokeMaterialPermission($this->manager, EquipmentItemPolicy::RETIRE);

        $this->actingAs($this->manager->fresh())
            ->patch(route('issues.update', $issue), $payload)
            ->assertSessionHasErrors(['lifecycle_status' => 'Vous n’avez pas l’autorisation de retirer ce matériel du service.']);

        $retirer = $this->createStationMember($this->station, 'manager');
        $this->actingAs($retirer)
            ->patch(route('issues.update', $issue), $payload)
            ->assertSessionHasNoErrors();

        $available->refresh();
        $this->assertSame('retired', $available->lifecycle_status->value);
        $this->assertNotNull($available->retired_at);
    }

    public function test_retiring_through_a_resolution_detaches_the_item_from_its_kits(): void
    {
        $recorder = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'AUD-7', 'current_location_id' => $this->location->id]);
        $kit = Kit::factory()->for($this->station)->create(['name' => 'Kit ENG 2']);
        $kit->equipmentItems()->attach($recorder);
        $issue = $this->createIssue($recorder, ['type' => 'damage']);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'unusable',
                'lifecycle_status' => 'retired',
                'resolution_notes' => 'Irréparable.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('retired', $recorder->fresh()->lifecycle_status->value);
        $this->assertSame(0, $kit->equipmentItems()->count());

        $membership = LedgerEntry::query()->where('event_type', LedgerEventType::KitMembershipChanged)->sole();

        $this->assertSame($kit->id, $membership->kit_id);
        $this->assertSame(['kit_id' => $kit->id], $membership->items->sole()->before_state);
        $this->assertSame(['kit_id' => null], $membership->items->sole()->after_state);
    }

    public function test_retiring_through_a_resolution_refuses_a_vehicle_chassis_and_equipment_still_booked(): void
    {
        $vehicle = Vehicle::factory()->for($this->station)->create(['plate' => 'VD 123 456']);
        $chassisIssue = $this->createIssue($vehicle->equipmentItem, ['type' => 'damage']);
        $payload = ['condition' => 'unusable', 'lifecycle_status' => 'retired', 'resolution_notes' => 'Irréparable.'];

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $chassisIssue), $payload)
            ->assertSessionHasErrors(['lifecycle_status' => 'Ce matériel est le châssis du véhicule VD 123 456 : archivez le véhicule plutôt que de retirer son châssis.']);

        $booked = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'title' => 'Tournage du Jura',
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'status' => 'approved',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeek()->addDay(),
        ]);
        $reservation->items()->create(['equipment_item_id' => $booked->id, 'status' => 'reserved']);
        $bookedIssue = $this->createIssue($booked, ['type' => 'damage']);

        $this->patch(route('issues.update', $bookedIssue), $payload)
            ->assertSessionHasErrors('lifecycle_status');

        $this->assertStringContainsString('« Tournage du Jura »', session('errors')->first('lifecycle_status'));
        $this->assertSame('open', $chassisIssue->fresh()->status->value);
        $this->assertSame('open', $bookedIssue->fresh()->status->value);
        $this->assertSame('active', $vehicle->equipmentItem->fresh()->lifecycle_status->value);
        $this->assertSame('active', $booked->fresh()->lifecycle_status->value);
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_resolving_one_of_two_work_orders_keeps_the_equipment_in_maintenance_until_the_last_one(): void
    {
        $van = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'condition' => 'damaged_usable',
            'lifecycle_status' => 'maintenance',
        ]);
        $service = $this->createIssue($van, ['type' => 'preventive', 'maintenance_started_at' => now(), 'expected_back_on' => now()->addDays(10)->toDateString()]);
        $tailLight = $this->createIssue($van, ['type' => 'damage']);
        $resolution = [
            'condition' => 'good',
            'lifecycle_status' => 'active',
            'location_id' => $this->returnLocation->id,
            'resolution_notes' => 'Feu arrière remplacé.',
        ];

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $tailLight), $resolution)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', [
                'type' => 'success',
                'message' => 'Incident matériel résolu. Le matériel reste hors service : un autre ordre de travail est encore en cours.',
            ]);

        $van->refresh();

        $this->assertSame('resolved', $tailLight->fresh()->status->value);
        $this->assertSame('maintenance', $van->lifecycle_status->value);
        $this->assertSame('damaged_usable', $van->condition->value);
        $this->assertSame($this->location->id, $van->current_location_id);

        $this->patch(route('issues.update', $service), [...$resolution, 'resolution_notes' => 'Service fait.'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Incident matériel résolu.']);

        $van->refresh();

        $this->assertSame('active', $van->lifecycle_status->value);
        $this->assertSame('good', $van->condition->value);
        $this->assertSame($this->returnLocation->id, $van->current_location_id);
    }

    public function test_a_preventive_order_that_was_never_started_does_not_keep_the_equipment_out_of_service(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'lifecycle_status' => 'maintenance',
        ]);
        $preventive = $this->createIssue($camera, ['type' => 'preventive']);
        $repair = $this->createIssue($camera, ['type' => 'maintenance', 'maintenance_started_at' => now()]);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $repair), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Réparé.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('active', $camera->fresh()->lifecycle_status->value);
        $this->assertSame('open', $preventive->fresh()->status->value);
    }

    public function test_issue_resolution_restores_an_explicit_projection_and_keeps_the_evidence(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'condition' => 'damaged_usable',
            'lifecycle_status' => 'maintenance',
            'custody_status' => 'pending_inspection',
        ]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
            'handoff_mode' => 'self_service',
            'status' => 'checked_out',
        ]);
        $line = $reservation->items()->create(['equipment_item_id' => $equipment->id, 'status' => 'return_reported']);
        $report = ConditionReport::factory()->create([
            'station_id' => $this->station->id,
            'reservation_id' => $reservation->id,
            'reservation_item_id' => $line->id,
            'equipment_item_id' => $equipment->id,
            'actor_user_id' => $this->borrower->id,
            'location_id' => $this->returnLocation->id,
            'phase' => 'return_reported',
            'condition' => 'damaged_usable',
            'notes' => 'Loose top handle discovered after the field shoot.',
        ]);
        $photo = Media::factory()->create(['uploaded_by' => $this->borrower->id, 'original_name' => 'damage.jpg', 'mime_type' => 'image/jpeg']);
        $report->attachments()->attach($photo);
        $issue = $this->createIssue($equipment, [
            'reservation_id' => $reservation->id,
            'condition_report_id' => $report->id,
            'opened_by_id' => $this->borrower->id,
            'type' => 'damage',
            'description' => $report->notes,
        ]);

        $this->actingAs($this->manager)
            ->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('issues/Index')
                ->where('issues.data.0.id', $issue->id)
                ->where('issues.data.0.reservation.title', $reservation->title)
                ->where('issues.data.0.condition_report.id', $report->id)
                ->where('issues.data.0.condition_report.photos.0.id', $photo->id)
                ->where('issues.data.0.condition_report.photos.0.name', 'damage.jpg'));

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'worn',
                'lifecycle_status' => 'active',
                'location_id' => $this->returnLocation->id,
                'resolution_notes' => 'Top handle tightened, load tested, and returned to service.',
            ])
            ->assertSessionHasNoErrors();

        $issue->refresh();
        $equipment->refresh();
        $ledgerEntry = LedgerEntry::query()->where('event_type', LedgerEventType::IssueResolved)->sole();
        $ledgerItem = $ledgerEntry->items->sole();

        $this->assertSame('resolved', $issue->status->value);
        $this->assertSame($this->manager->id, $issue->resolved_by_id);
        $this->assertNotNull($issue->resolved_at);
        $this->assertSame('Top handle tightened, load tested, and returned to service.', $issue->resolution_notes);
        $this->assertSame('worn', $equipment->condition->value);
        $this->assertSame('active', $equipment->lifecycle_status->value);
        $this->assertSame('pending_inspection', $equipment->custody_status->value);
        $this->assertSame($this->returnLocation->id, $equipment->current_location_id);
        $this->assertSame("Incident résolu pour {$equipment->asset_tag}", $ledgerEntry->summary);
        $this->assertSame($reservation->id, $ledgerEntry->reservation_id);
        $this->assertSame(['resolution_notes' => 'Top handle tightened, load tested, and returned to service.'], $ledgerEntry->payload);
        $this->assertSame('damaged_usable', $ledgerItem->before_state['condition']);
        $this->assertSame('maintenance', $ledgerItem->before_state['lifecycle_status']);
        $this->assertSame($this->location->id, $ledgerItem->before_state['current_location_id']);
        $this->assertSame('worn', $ledgerItem->after_state['condition']);
        $this->assertSame($this->returnLocation->id, $ledgerItem->after_state['current_location_id']);
        $this->assertTrue($report->attachments()->whereKey($photo->id)->exists());
    }

    public function test_an_issue_cannot_be_resolved_while_leaving_the_equipment_out_of_service(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'lifecycle_status' => 'maintenance',
        ]);
        $issue = $this->createIssue($equipment);

        foreach (['maintenance', 'missing'] as $deadEnd) {
            $this->actingAs($this->manager)
                ->patch(route('issues.update', $issue), [
                    'condition' => 'good',
                    'lifecycle_status' => $deadEnd,
                    'location_id' => $this->location->id,
                    'resolution_notes' => 'Toujours immobilisé.',
                ])
                ->assertSessionHasErrors(['lifecycle_status' => 'Un incident se résout en remettant le matériel en service ou en le retirant du service.']);
        }

        $this->assertSame('open', $issue->fresh()->status->value);
        $this->assertSame('maintenance', $equipment->fresh()->lifecycle_status->value);
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_equipment_back_in_service_cannot_keep_a_missing_or_unusable_condition(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'condition' => 'unusable',
            'lifecycle_status' => 'maintenance',
        ]);
        $issue = $this->createIssue($equipment, ['type' => 'damage']);

        foreach (['missing', 'unusable'] as $condition) {
            $this->actingAs($this->manager)
                ->patch(route('issues.update', $issue), [
                    'condition' => $condition,
                    'lifecycle_status' => 'active',
                    'location_id' => $this->location->id,
                    'resolution_notes' => 'Rien de fait.',
                ])
                ->assertSessionHasErrors(['condition' => 'Un matériel remis en service ne peut pas rester manquant ou inutilisable.']);
        }

        $this->assertSame('open', $issue->fresh()->status->value);
        $this->assertSame('maintenance', $equipment->fresh()->lifecycle_status->value);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'worn',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Réparé.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('worn', $equipment->fresh()->condition->value);
        $this->assertSame('active', $equipment->fresh()->lifecycle_status->value);
    }

    public function test_a_lost_item_is_written_off_without_a_location(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'lifecycle_status' => 'missing',
        ]);
        $issue = $this->createIssue($equipment, ['type' => 'missing']);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'missing',
                'lifecycle_status' => 'retired',
                'location_id' => '',
                'resolution_notes' => 'Introuvable après recherche.',
            ])
            ->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertSame('retired', $equipment->lifecycle_status->value);
        $this->assertSame('missing', $equipment->condition->value);
        $this->assertNotNull($equipment->retired_at);
        $this->assertNull($equipment->current_location_id);
        $this->assertSame('resolved', $issue->fresh()->status->value);
    }

    public function test_a_lost_item_written_off_can_be_marked_replaced_by_another_item(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'missing', 'asset_tag' => 'CAM-LOST']);
        $replacement = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-NEW']);
        $foreign = EquipmentItem::factory()->for($this->createStation())->create(['asset_tag' => 'CAM-ELSEWHERE']);
        $issue = $this->createIssue($equipment, ['type' => 'missing']);
        $payload = [
            'condition' => 'missing',
            'lifecycle_status' => 'retired',
            'resolution_notes' => 'Perdu sur le tournage, racheté.',
            'is_replaced' => true,
        ];

        $this->actingAs($this->manager)->patch(route('issues.update', $issue), [...$payload, 'replacement_asset_tag' => $foreign->asset_tag])
            ->assertSessionHasErrors(['replacement_asset_tag' => 'Aucun autre matériel de la station ne porte ce numéro d’inventaire.']);
        $this->patch(route('issues.update', $issue), [...$payload, 'replacement_asset_tag' => 'CAM-LOST'])
            ->assertSessionHasErrors('replacement_asset_tag');
        $this->patch(route('issues.update', $issue), [...$payload, 'lifecycle_status' => 'active', 'condition' => 'good', 'location_id' => $this->location->id])
            ->assertSessionHasErrors(['is_replaced' => 'Seul un matériel perdu retiré de l’inventaire peut être marqué comme remplacé.']);

        // A tag left behind once « remplacé » is unticked is ignored.
        $untickedIssue = $this->createIssue(EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'missing']), ['type' => 'missing']);
        $this->patch(route('issues.update', $untickedIssue), [...$payload, 'is_replaced' => false, 'replacement_asset_tag' => 'CAM-NEW'])->assertSessionHasNoErrors();
        $this->assertFalse($untickedIssue->fresh()->is_replaced);
        $this->assertNull($untickedIssue->fresh()->replacement_equipment_item_id);

        $this->patch(route('issues.update', $issue), [...$payload, 'replacement_asset_tag' => 'CAM-NEW'])->assertSessionHasNoErrors();

        $issue->refresh();
        $this->assertTrue($issue->is_replaced);
        $this->assertSame($replacement->id, $issue->replacement_equipment_item_id);
        $this->assertSame('retired', $equipment->fresh()->lifecycle_status->value);

        $this->get(route('issues.index', ['status' => 'resolved']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('issues.data', fn (Collection $issues): bool => $issues->firstWhere('id', $issue->id)['is_replaced'] === true
                    && $issues->firstWhere('id', $issue->id)['replacement_equipment_item']['asset_tag'] === 'CAM-NEW'
                    && $issues->firstWhere('id', $untickedIssue->id)['is_replaced'] === false));
    }

    public function test_a_damage_issue_cannot_be_marked_replaced(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->inMaintenance()->create();
        $issue = $this->createIssue($equipment, ['type' => 'damage']);

        $this->actingAs($this->manager)->patch(route('issues.update', $issue), [
            'condition' => 'unusable',
            'lifecycle_status' => 'retired',
            'resolution_notes' => 'Irréparable.',
            'is_replaced' => true,
        ])->assertSessionHasErrors('is_replaced');
        $this->assertSame('open', $issue->fresh()->status->value);
    }

    public function test_a_location_is_only_required_when_it_is_used(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $issue = $this->createIssue($equipment);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => '',
                'resolution_notes' => '',
            ])
            ->assertSessionHasErrors(['location_id' => 'Indiquez l’emplacement du matériel remis en service.', 'resolution_notes']);

        $this->assertSame('open', $issue->fresh()->status->value);

        $checkedOut = EquipmentItem::factory()->for($this->station)->create([
            'current_location_id' => $this->location->id,
            'custody_status' => 'checked_out',
        ]);
        $checkedOutIssue = $this->createIssue($checkedOut, ['type' => 'damage']);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $checkedOutIssue), [
                'condition' => 'worn',
                'lifecycle_status' => 'active',
                'resolution_notes' => 'Vu avec l’équipe sur le tournage.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('resolved', $checkedOutIssue->fresh()->status->value);
        $this->assertSame($this->location->id, $checkedOut->fresh()->current_location_id);
        $this->assertSame('checked_out', $checkedOut->fresh()->custody_status->value);
    }

    public function test_locations_of_another_station_and_unknown_states_are_rejected(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $issue = $this->createIssue($equipment);
        $foreignLocation = Location::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'shiny',
                'lifecycle_status' => 'lost',
                'location_id' => $foreignLocation->id,
                'resolution_notes' => 'Done.',
            ])
            ->assertSessionHasErrors(['condition', 'lifecycle_status', 'location_id']);

        $this->assertSame('open', $issue->fresh()->status->value);
    }

    public function test_an_already_resolved_issue_cannot_be_resolved_again(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $issue = $this->createIssue($equipment, ['status' => 'resolved', 'resolved_at' => now(), 'resolution_notes' => 'Déjà fait.']);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Encore.',
            ])
            ->assertSessionHasErrors(['issue' => 'Cet incident est déjà résolu.']);

        $this->assertSame('Déjà fait.', $issue->fresh()->resolution_notes);
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_issues_of_another_station_are_not_found(): void
    {
        $foreignStation = $this->createStation();
        $issue = EquipmentIssue::factory()->create([
            'station_id' => $foreignStation->id,
            'equipment_item_id' => EquipmentItem::factory()->for($foreignStation)->create()->id,
        ]);

        $this->actingAs($this->manager)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Nope.',
            ])
            ->assertNotFound();

        $this->assertSame('open', $issue->fresh()->status->value);
    }

    public function test_members_only_open_their_assigned_issues_and_cannot_resolve_any(): void
    {
        $member = $this->createStationMember($this->station);
        $issue = $this->createIssue(EquipmentItem::factory()->for($this->station)->create());

        // Members only open the incidents assigned to them: none here.
        $this->actingAs($member)->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('seesWholeQueue', false)
                ->where('assigned', 'me')
                ->where('canManage', false)
                ->has('issues.data', 0));
        $this->actingAs($member)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Nope.',
            ])
            ->assertForbidden();

        $this->assertSame('open', $issue->fresh()->status->value);
    }

    public function test_managers_need_the_issue_permissions(): void
    {
        $issue = $this->createIssue(EquipmentItem::factory()->for($this->station)->create());
        $viewer = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($viewer, EquipmentIssuePolicy::MANAGE);
        $blind = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($blind, EquipmentIssuePolicy::VIEW);

        $this->actingAs($blind)->get(route('issues.index'))->assertForbidden();
        $this->actingAs($viewer)
            ->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->actingAs($viewer)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Nope.',
            ])
            ->assertForbidden();
    }

    public function test_the_issue_queue_filters_by_status_and_groups_by_asset_tag(): void
    {
        $camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-2', 'name' => 'Caméra']);
        $audio = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'AUD-1', 'name' => 'Micro']);
        $oldOpen = $this->createIssue($camera, ['opened_at' => now()->subDays(2), 'type' => 'damage']);
        $newOpen = $this->createIssue($camera, ['opened_at' => now()->subDay()]);
        $audioOpen = $this->createIssue($audio, ['type' => 'missing']);
        $resolved = $this->createIssue($audio, ['status' => 'resolved', 'resolved_at' => now(), 'resolution_notes' => 'Ok.']);
        $foreignStation = $this->createStation();
        EquipmentIssue::factory()->create([
            'station_id' => $foreignStation->id,
            'equipment_item_id' => EquipmentItem::factory()->for($foreignStation)->create()->id,
        ]);
        Location::factory()->for($this->station)->create(['name' => 'Archive', 'is_active' => false]);

        $response = $this->actingAs($this->manager)->get(route('issues.index'));

        $response->assertOk()
            ->assertSee('>Incidents - '.config('app.name').'</title>', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('issues/Index')
                ->where('status', 'open')
                ->where('timezone', $this->station->timezone)
                ->where('canManage', true)
                ->where('issues.data', fn ($issues) => collect($issues)->pluck('id')->all() === [$audioOpen->id, $newOpen->id, $oldOpen->id])
                ->where('issues.total', 3)
                ->where('type', 'all')
                ->where('types.0', ['value' => 'damage', 'label' => 'Dommage'])
                ->has('types', 4)
                ->where('currency', 'CHF')
                ->where('issues.data.0.equipment_item.asset_tag', 'AUD-1')
                ->where('issues.data.0.equipment_item.open_issues_count', 1)
                ->where('issues.data.1.equipment_item.open_issues_count', 2)
                ->where('issues.data.0.type', 'missing')
                ->where('issues.data.0.condition_report', null)
                ->where('issues.data.0.opened_by.id', $this->manager->id)
                ->where('locations', fn ($locations) => collect($locations)->pluck('name')->all() === ['Equipment room', 'Return desk'])
                ->where('lifecycleStatuses', ['active', 'retired'])
                ->where('conditions.0', ['value' => 'good', 'label' => 'Bon'])
                ->has('conditions', 5));

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['status' => 'resolved']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('status', 'resolved')
                ->has('issues.data', 1)
                ->where('issues.data.0.id', $resolved->id)
                ->where('issues.data.0.equipment_item.open_issues_count', 1)
                ->where('issues.data.0.resolution_notes', 'Ok.'));

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['status' => 'all']))
            ->assertInertia(fn (Assert $page) => $page->where('status', 'all')->has('issues.data', 4));

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['type' => 'missing']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('type', 'missing')
                ->has('issues.data', 1)
                ->where('issues.data.0.id', $audioOpen->id));

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['status' => 'all', 'type' => 'maintenance']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('issues.data', fn ($issues) => collect($issues)->pluck('id')->all() === [$resolved->id, $newOpen->id]));

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['type' => 'cosmetic']))
            ->assertSessionHasErrors('type');

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['status' => 'archived']))
            ->assertSessionHasErrors('status');
    }

    public function test_the_issue_queue_query_count_does_not_grow_with_the_number_of_issues(): void
    {
        $this->createIssueWithEvidence();
        $this->actingAs($this->manager)->get(route('issues.index'))->assertOk();

        $singleIssueQueries = $this->countQueries(fn () => $this->get(route('issues.index'))->assertOk());

        foreach (range(1, 4) as $ignored) {
            $this->createIssueWithEvidence();
        }

        $manyIssuesQueries = $this->countQueries(fn () => $this->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('issues.data', 5)));

        $this->assertSame($singleIssueQueries, $manyIssuesQueries);
    }

    public function test_the_issue_queue_is_paginated_on_issues_and_shows_the_maintenance_details(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-9',
            'current_location_id' => $this->location->id,
            'lifecycle_status' => 'maintenance',
        ]);

        foreach (range(1, 21) as $index) {
            $this->createIssue($equipment, ['opened_at' => now()->subMinutes($index), 'type' => 'damage']);
        }

        $latest = $this->createIssue($equipment, [
            'opened_at' => now()->addMinute(),
            'expected_back_on' => '2027-01-15',
            'vendor' => 'Atelier Optique SA',
            'cost_cents' => 12550,
        ]);

        $this->actingAs($this->manager)
            ->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('issues.data', 20)
                ->where('issues.total', 22)
                ->where('issues.last_page', 2)
                ->where('issues.data.0.id', $latest->id)
                ->where('issues.data.0.expected_back_on', '2027-01-15')
                ->where('issues.data.0.vendor', 'Atelier Optique SA')
                ->where('issues.data.0.cost_cents', 12550)
                ->where('issues.data.0.equipment_item.custody_status', 'available')
                ->where('issues.data.0.equipment_item.current_location_id', $this->location->id)
                ->where('issues.data.1.expected_back_on', null)
                ->has('outOfService', 0));

        $this->actingAs($this->manager)
            ->get(route('issues.index', ['page' => 2, 'type' => 'damage']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('issues.data', 1)
                ->where('issues.current_page', 2)
                ->where('type', 'damage'));
    }

    public function test_out_of_service_equipment_without_an_open_issue_is_listed_for_a_return_to_service(): void
    {
        $stuck = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'STUCK-1', 'lifecycle_status' => 'maintenance']);
        $lost = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LOST-1', 'lifecycle_status' => 'missing']);
        $this->createIssue($lost, ['status' => 'resolved', 'resolved_at' => now(), 'resolution_notes' => 'Clos trop tôt.']);
        $tracked = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $this->createIssue($tracked);
        EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'retired']);
        EquipmentItem::factory()->for($this->createStation())->create(['lifecycle_status' => 'maintenance']);

        $this->actingAs($this->manager)
            ->get(route('issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('outOfService', fn ($items) => collect($items)->pluck('id')->all() === [$lost->id, $stuck->id])
                ->where('outOfService.0.lifecycle_status', 'missing')
                ->where('outOfService.1.asset_tag', 'STUCK-1'));
    }

    public function test_a_manager_can_return_stuck_equipment_to_service_and_close_its_open_issues(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'CAM-4',
            'condition' => 'unusable',
            'lifecycle_status' => 'maintenance',
            'current_location_id' => $this->location->id,
        ]);
        $openIssue = $this->createIssue($equipment, ['type' => 'damage', 'opened_by_id' => $this->borrower->id]);
        $resolvedIssue = $this->createIssue($equipment, ['status' => 'resolved', 'resolved_at' => now()->subDay(), 'resolution_notes' => 'Ancien.']);

        $this->actingAs($this->manager)
            ->from(route('issues.index'))
            ->post(route('equipment.return-to-service', $equipment), [
                'condition' => 'worn',
                'location_id' => $this->returnLocation->id,
                'notes' => 'Monture remplacée et testée.',
            ])
            ->assertRedirect(route('issues.index'))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Matériel remis en service.']);

        $equipment->refresh();
        $openIssue->refresh();
        $ledgerEntry = LedgerEntry::query()->sole();
        $ledgerItem = $ledgerEntry->items->sole();

        $this->assertSame('active', $equipment->lifecycle_status->value);
        $this->assertSame('worn', $equipment->condition->value);
        $this->assertSame($this->returnLocation->id, $equipment->current_location_id);
        $this->assertSame('resolved', $openIssue->status->value);
        $this->assertSame($this->manager->id, $openIssue->resolved_by_id);
        $this->assertSame('Monture remplacée et testée.', $openIssue->resolution_notes);
        $this->assertNotNull($openIssue->resolved_at);
        $this->assertSame('Ancien.', $resolvedIssue->fresh()->resolution_notes);
        $this->assertSame(LedgerEventType::EquipmentReturnedToService, $ledgerEntry->event_type);
        $this->assertSame('Matériel remis en service : CAM-4', $ledgerEntry->summary);
        $this->assertSame(['notes' => 'Monture remplacée et testée.', 'resolved_issue_ids' => [$openIssue->id]], $ledgerEntry->payload);
        $this->assertSame('maintenance', $ledgerItem->before_state['lifecycle_status']);
        $this->assertSame('unusable', $ledgerItem->before_state['condition']);
        $this->assertSame('active', $ledgerItem->after_state['lifecycle_status']);
        $this->assertSame($this->returnLocation->id, $ledgerItem->after_state['current_location_id']);

        $notification = $this->borrower->notifications()->sole();
        $this->assertSame('equipment_issue_resolved', $notification->data['kind']);
        $this->assertSame($openIssue->id, $notification->data['issue_id']);
    }

    public function test_missing_equipment_without_any_issue_can_be_returned_to_service(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'condition' => 'missing',
            'lifecycle_status' => 'missing',
            'current_location_id' => null,
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.return-to-service', $equipment), [
                'condition' => 'good',
                'location_id' => $this->location->id,
                'notes' => 'Retrouvé dans le véhicule 2.',
            ])
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertSame('active', $equipment->lifecycle_status->value);
        $this->assertSame('good', $equipment->condition->value);
        $this->assertSame($this->location->id, $equipment->current_location_id);
        $this->assertSame([], LedgerEntry::query()->sole()->payload['resolved_issue_ids']);
    }

    public function test_returning_checked_out_equipment_to_service_keeps_its_custody_and_recorded_location(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create([
            'lifecycle_status' => 'maintenance',
            'custody_status' => 'checked_out',
            'current_location_id' => $this->location->id,
        ]);

        $this->actingAs($this->manager)
            ->post(route('equipment.return-to-service', $equipment), [
                'condition' => 'good',
                'location_id' => $this->returnLocation->id,
                'notes' => 'Contrôlé sur le tournage.',
            ])
            ->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertSame('active', $equipment->lifecycle_status->value);
        $this->assertSame('checked_out', $equipment->custody_status->value);
        $this->assertSame($this->location->id, $equipment->current_location_id);
        $this->assertSame($this->location->id, LedgerEntry::query()->sole()->items->sole()->after_state['current_location_id']);
    }

    public function test_return_to_service_is_validated_and_limited_to_out_of_service_equipment(): void
    {
        $inMaintenance = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $foreignLocation = Location::factory()->for($this->createStation())->create();

        $this->actingAs($this->manager)
            ->post(route('equipment.return-to-service', $inMaintenance), [
                'condition' => 'unusable',
                'location_id' => $foreignLocation->id,
                'notes' => '',
            ])
            ->assertSessionHasErrors(['condition', 'location_id', 'notes' => 'Décrivez ce qui a été fait avant la remise en service.']);
        $this->post(route('equipment.return-to-service', $inMaintenance), ['condition' => 'missing', 'notes' => 'Ok.'])
            ->assertSessionHasErrors(['condition', 'location_id' => 'Indiquez l’emplacement du matériel remis en service.']);

        $this->assertSame('maintenance', $inMaintenance->fresh()->lifecycle_status->value);

        foreach (['active', 'retired'] as $lifecycle) {
            $equipment = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => $lifecycle]);

            $this->post(route('equipment.return-to-service', $equipment), [
                'condition' => 'good',
                'location_id' => $this->location->id,
                'notes' => 'Rien à faire.',
            ])->assertSessionHasErrors(['equipment' => 'Seul un matériel en maintenance ou manquant peut être remis en service.']);

            $this->assertSame($lifecycle, $equipment->fresh()->lifecycle_status->value);
        }

        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    public function test_return_to_service_is_manager_only_and_station_scoped(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['lifecycle_status' => 'maintenance']);
        $payload = ['condition' => 'good', 'location_id' => $this->location->id, 'notes' => 'Ok.'];

        $this->actingAs($this->borrower)
            ->post(route('equipment.return-to-service', $equipment), $payload)
            ->assertForbidden();

        $foreign = EquipmentItem::factory()->for($this->createStation())->create(['lifecycle_status' => 'maintenance']);
        $this->actingAs($this->manager)
            ->post(route('equipment.return-to-service', $foreign), $payload)
            ->assertNotFound();

        $restricted = $this->createStationMember($this->station, 'manager');
        $this->revokeMaterialPermission($restricted, EquipmentIssuePolicy::MANAGE);
        $this->actingAs($restricted)
            ->post(route('equipment.return-to-service', $equipment), $payload)
            ->assertForbidden();

        $this->assertSame('maintenance', $equipment->fresh()->lifecycle_status->value);
        $this->assertSame('maintenance', $foreign->fresh()->lifecycle_status->value);
        $this->assertTrue(LedgerEntry::query()->doesntExist());
    }

    private function createIssueWithEvidence(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['current_location_id' => $this->location->id]);
        $reservation = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->borrower->id,
            'responsible_user_id' => $this->borrower->id,
        ]);
        $report = ConditionReport::factory()->create([
            'station_id' => $this->station->id,
            'reservation_id' => $reservation->id,
            'equipment_item_id' => $equipment->id,
            'actor_user_id' => $this->borrower->id,
            'location_id' => $this->returnLocation->id,
            'phase' => 'return_reported',
            'condition' => 'damaged_usable',
        ]);
        $report->attachments()->attach(Media::factory()->create(['uploaded_by' => $this->borrower->id]));
        $this->createIssue($equipment, [
            'reservation_id' => $reservation->id,
            'condition_report_id' => $report->id,
            'opened_by_id' => $this->borrower->id,
            'type' => 'damage',
        ]);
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
    private function createIssue(EquipmentItem $equipment, array $attributes = []): EquipmentIssue
    {
        return EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->manager->id,
            ...$attributes,
        ]);
    }
}
