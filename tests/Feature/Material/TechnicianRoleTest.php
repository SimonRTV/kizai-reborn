<?php

namespace Tests\Feature\Material;

use App\Enums\EquipmentCondition;
use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class TechnicianRoleTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $technician;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStationPermissions();
        $this->station = $this->createStation();
        $this->technician = $this->createStationMember($this->station, 'technician');
        $this->member = $this->createStationMember($this->station, 'member');
    }

    public function test_the_membership_roles_are_manager_technician_and_member(): void
    {
        $this->assertSame(['manager', 'technician', 'member'], array_column(MembershipRole::cases(), 'value'));
        $this->assertSame('Technicien', MembershipRole::Technician->label());
        $this->assertSame(['manager', 'technician'], $this->station->rolesAllowedTo(StationCapability::OperateDesk));
        $this->assertTrue($this->technician->canInStation($this->station, StationCapability::OperateDesk));
        $this->assertFalse($this->technician->managesStation($this->station));
        $this->assertFalse($this->member->canInStation($this->station, StationCapability::OperateDesk));
    }

    public function test_technicians_always_have_self_service_but_auto_approval_stays_a_per_member_flag(): void
    {
        $this->assertTrue($this->technician->canSelfServiceFor($this->station));
        $this->assertFalse($this->technician->canAutoApproveFor($this->station));

        $flagged = $this->createStationMember($this->station, 'technician', canAutoApprove: true);

        $this->assertTrue($flagged->canAutoApproveFor($this->station));
    }

    public function test_technicians_see_hand_off_and_inspect_any_reservation_but_never_approve_or_edit_it(): void
    {
        $requested = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'status' => 'requested',
        ]);
        $approved = Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'status' => 'approved',
        ]);

        $this->assertTrue($this->technician->can('view', $requested));
        $this->assertFalse($this->technician->can('approve', $requested));
        $this->assertFalse($this->technician->can('update', $requested));
        $this->assertFalse($this->technician->can('cancel', $requested));
        $this->assertFalse($this->technician->can('extend', $approved));

        $this->assertTrue($this->technician->can('pack', $approved));
        $this->assertTrue($this->technician->can('checkout', $approved));
        $this->assertTrue($this->technician->can('returnEquipment', $approved));
        $this->assertTrue($this->technician->can('acceptReturn', $approved));

        $outsider = $this->createStationMember($this->station, 'member');

        $this->assertFalse($outsider->can('view', $approved));
        $this->assertFalse($outsider->can('checkout', $approved));
        $this->assertFalse($outsider->can('acceptReturn', $approved));
    }

    public function test_technicians_do_not_handle_reservations_of_another_station(): void
    {
        $foreign = Reservation::factory()->for($this->createStation())->create(['status' => 'approved']);

        $this->assertFalse($this->technician->can('view', $foreign));
        $this->assertFalse($this->technician->can('checkout', $foreign));
        $this->assertFalse($this->technician->can('acceptReturn', $foreign));
    }

    public function test_technicians_run_issues_maintenance_audits_and_labels(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();
        $issue = EquipmentIssue::factory()->for($this->station)->for($equipment)->create(['status' => 'open']);

        $this->assertTrue($this->technician->can('viewAny', EquipmentIssue::class));
        $this->assertTrue($this->technician->can('view', $issue));
        $this->assertTrue($this->technician->can('resolve', $issue));
        $this->assertTrue($this->technician->can('startMaintenance', [EquipmentIssue::class, $equipment]));
        $this->assertTrue($this->technician->can('viewAny', InventoryAudit::class));
        $this->assertTrue($this->technician->can('create', InventoryAudit::class));
        $this->assertTrue($this->technician->can('printLabels', EquipmentItem::class));

        $this->assertFalse($this->member->can('viewAny', EquipmentIssue::class));
        $this->assertFalse($this->member->can('create', InventoryAudit::class));
        $this->assertFalse($this->member->can('printLabels', EquipmentItem::class));
    }

    public function test_the_catalogue_finances_and_station_administration_stay_with_managers(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create();

        $this->assertFalse($this->technician->can('create', EquipmentItem::class));
        $this->assertFalse($this->technician->can('update', $equipment));
        $this->assertFalse($this->technician->can('retire', $equipment));
        $this->assertFalse($this->technician->can('viewFinancials', EquipmentItem::class));
        $this->assertFalse($this->technician->can('create', Kit::class));
        $this->assertFalse($this->technician->can('create', Vehicle::class));
        $this->assertFalse($this->technician->can('create', Location::class));
        $this->assertFalse($this->technician->can('create', EquipmentCategory::class));
        $this->assertFalse($this->technician->can('viewAny', LedgerEntry::class));
        $this->assertFalse($this->technician->can('manageMembers', $this->station));
        $this->assertFalse($this->technician->can('update', $this->station));
        $this->assertFalse($this->technician->can('create', Station::class));
    }

    public function test_technicians_update_the_condition_and_photo_of_an_item_and_nothing_else(): void
    {
        Storage::fake('media');
        $equipment = EquipmentItem::factory()->for($this->station)->create(['name' => 'Caméra A', 'condition' => 'good']);

        $this->assertTrue($this->technician->can('updateCondition', $equipment));

        $this->actingAs($this->technician)
            ->post(route('equipment.condition', $equipment), [
                'condition' => 'worn',
                'name' => 'Renommée',
                'purchase_price' => '1',
                'image' => UploadedFile::fake()->image('camera.jpg', 640, 480),
            ])
            ->assertRedirect(route('equipment.show', $equipment))
            ->assertSessionHasNoErrors();

        $equipment->refresh();
        $this->assertSame(EquipmentCondition::Worn, $equipment->condition);
        $this->assertSame('Caméra A', $equipment->name);
        $this->assertSame(1, $equipment->attachments()->count());
        $this->assertSame('equipment.updated', $this->station->ledgerEntries()->latest('id')->firstOrFail()->event_type->value);

        $this->actingAs($this->technician)
            ->put(route('equipment.update', $equipment), ['name' => 'Renommée', 'condition' => 'good'])
            ->assertForbidden();
    }

    public function test_condition_updates_are_validated_and_closed_to_members_and_other_stations(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['condition' => 'good']);
        $foreign = EquipmentItem::factory()->for($this->createStation())->create();

        $this->actingAs($this->member)
            ->post(route('equipment.condition', $equipment), ['condition' => 'worn'])
            ->assertForbidden();

        $this->actingAs($this->technician)
            ->post(route('equipment.condition', $equipment), ['condition' => 'missing'])
            ->assertSessionHasErrors('condition');
        $this->post(route('equipment.condition', $equipment), [])->assertSessionHasErrors('condition');
        $this->post(route('equipment.condition', $foreign), ['condition' => 'worn'])->assertNotFound();

        $this->assertSame(EquipmentCondition::Good, $equipment->fresh()->condition);
    }

    public function test_the_equipment_page_offers_the_condition_dialog_to_technicians_without_financials(): void
    {
        $equipment = EquipmentItem::factory()->for($this->station)->create(['purchase_price_cents' => 120000]);

        $this->actingAs($this->technician)
            ->get(route('equipment.show', $equipment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('equipment/Show')
                ->where('permissions.update', false)
                ->where('permissions.updateCondition', true)
                ->where('permissions.retire', false)
                ->where('permissions.printLabels', true)
                ->where('permissions.startMaintenance', true)
                ->has('conditions')
                ->missing('equipmentItem.purchase_price_cents'));

        $this->actingAs($this->member)
            ->get(route('equipment.show', $equipment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.updateCondition', false)
                ->where('conditions', []));
    }

    public function test_technicians_get_the_shared_operate_flag_and_the_station_wide_reservation_list(): void
    {
        Reservation::factory()->for($this->station)->create([
            'requested_by_id' => $this->member->id,
            'responsible_user_id' => $this->member->id,
            'status' => 'requested',
        ]);

        $this->actingAs($this->technician)
            ->get(route('reservations.index', ['view' => 'list']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.membership.role', 'technician')
                ->where('auth.membership.can_manage', false)
                ->where('auth.membership.can_operate', true)
                ->where('canManage', true)
                ->where('canApprove', false)
                ->where('filters.scope', 'all'));
    }

    public function test_owner_memberships_and_invitations_are_folded_into_managers_by_the_migration(): void
    {
        $formerOwner = $this->createStationMember($this->station, 'member');
        $this->station->users()->updateExistingPivot($formerOwner->id, ['role' => 'owner']);
        $invitation = StationInvitation::factory()->for($this->station)->create();
        DB::table('station_invitations')->where('id', $invitation->id)->update(['role' => 'owner']);

        (require database_path('migrations/2026_12_17_131849_fold_station_owners_into_managers.php'))->up();

        $this->assertTrue($formerOwner->fresh()->managesStation($this->station));
        $this->assertSame(MembershipRole::Manager, $invitation->fresh()->role);
        $this->assertSame('member', $this->member->membershipFor($this->station)?->getAttribute('role'));
    }
}
