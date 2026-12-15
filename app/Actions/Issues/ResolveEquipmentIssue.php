<?php

namespace App\Actions\Issues;

use App\Actions\Equipment\RetireEquipmentItem;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Maintenance\RollMaintenancePlanForward;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Close an issue and restore an explicit equipment projection (condition, lifecycle, location).
 *
 * A resolution ends the unavailability: the equipment goes back into service or is retired, so it can
 * never stay in maintenance or missing without an open issue. The one exception: equipment in maintenance
 * or missing that another open issue still keeps out of service (an incident, a started preventive work
 * order) keeps its projection when this issue is resolved « Actif », until that last issue is resolved.
 * Equipment back in service cannot keep a missing or unusable condition and needs a recorded location,
 * unless it is still out on a reservation.
 * Custody is never touched: equipment still out on a reservation stays checked out and keeps its location.
 * Retiring through a resolution follows RetireEquipmentItem: equipment in custody, a vehicle chassis in
 * service or an item that upcoming reservations still expect cannot be retired, the actor needs the
 * `retire` ability, `retired_at` is set and the item leaves its kits.
 * The final vendor and cost are kept on the issue, and resolving a preventive issue rolls its plan forward.
 * A lost item retired from the inventory may be marked replaced, optionally naming the item that replaced it.
 */
class ResolveEquipmentIssue
{
    /**
     * The lifecycle outcomes a resolution may choose.
     *
     * @var list<EquipmentLifecycleStatus>
     */
    public const OUTCOMES = [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Retired];

    /**
     * Conditions an item in service cannot have.
     *
     * @var list<EquipmentCondition>
     */
    public const OUT_OF_SERVICE_CONDITIONS = [EquipmentCondition::Missing, EquipmentCondition::Unusable];

    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
        private RollMaintenancePlanForward $rollPlanForward,
        private RetireEquipmentItem $retireEquipmentItem,
    ) {}

    /**
     * @param  array{condition: string, lifecycle_status: string, location_id?: int|null, resolution_notes: string, vendor?: string|null, cost_cents?: int|null, is_replaced?: bool, replacement_equipment_item_id?: string|null}  $data  `is_replaced`: a lost item retired from the inventory was replaced (by `replacement_equipment_item_id` when known)
     */
    public function handle(EquipmentIssue $issue, User $actor, array $data): EquipmentIssue
    {
        return DB::transaction(function () use ($issue, $actor, $data): EquipmentIssue {
            $issue = EquipmentIssue::query()->lockForUpdate()->findOrFail($issue->id);

            if ($issue->status === EquipmentIssueStatus::Resolved) {
                throw ValidationException::withMessages(['issue' => 'Cet incident est déjà résolu.']);
            }

            $equipment = $issue->equipmentItem()->lockForUpdate()->firstOrFail();
            $condition = EquipmentCondition::from($data['condition']);
            $lifecycle = EquipmentLifecycleStatus::from($data['lifecycle_status']);
            $before = $this->equipmentState($equipment);
            $inCustody = $equipment->custody_status !== EquipmentCustodyStatus::Available;
            $keepsLocation = $equipment->custody_status === EquipmentCustodyStatus::CheckedOut;
            $locationId = $keepsLocation ? $equipment->current_location_id : ($data['location_id'] ?? null);

            if (! in_array($lifecycle, self::OUTCOMES, true)) {
                throw ValidationException::withMessages([
                    'lifecycle_status' => 'Un incident se résout en remettant le matériel en service ou en le retirant du service.',
                ]);
            }

            if ($lifecycle === EquipmentLifecycleStatus::Active && in_array($condition, self::OUT_OF_SERVICE_CONDITIONS, true)) {
                throw ValidationException::withMessages([
                    'condition' => 'Un matériel remis en service ne peut pas rester manquant ou inutilisable.',
                ]);
            }

            if ($lifecycle === EquipmentLifecycleStatus::Active && ! $keepsLocation && $locationId === null) {
                throw ValidationException::withMessages([
                    'location_id' => 'Indiquez l’emplacement du matériel remis en service.',
                ]);
            }

            $isRetiring = $lifecycle === EquipmentLifecycleStatus::Retired && $equipment->lifecycle_status !== EquipmentLifecycleStatus::Retired;

            if ($isRetiring) {
                if ($inCustody) {
                    throw ValidationException::withMessages([
                        'lifecycle_status' => 'Un matériel sorti ou en attente de retour ne peut pas être retiré du service.',
                    ]);
                }

                if (! Gate::forUser($actor)->allows('retire', $equipment)) {
                    throw ValidationException::withMessages([
                        'lifecycle_status' => 'Vous n’avez pas l’autorisation de retirer ce matériel du service.',
                    ]);
                }

                $this->retireEquipmentItem->ensureRetirable($equipment, 'lifecycle_status');
            }

            $staysOutOfService = $lifecycle === EquipmentLifecycleStatus::Active
                && in_array($equipment->lifecycle_status, [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing], true)
                && $equipment->issues()->holdingEquipmentOutOfService()->whereKeyNot($issue->id)->exists();

            if (! $staysOutOfService) {
                $equipment->update([
                    'condition' => $condition,
                    'lifecycle_status' => $lifecycle,
                    'retired_at' => $lifecycle === EquipmentLifecycleStatus::Retired ? ($equipment->retired_at ?? now()) : null,
                    'current_location_id' => $condition === EquipmentCondition::Missing ? null : $locationId,
                ]);
            }

            $issue->update([
                'status' => EquipmentIssueStatus::Resolved,
                'resolved_by_id' => $actor->id,
                'resolution_notes' => $data['resolution_notes'],
                'resolved_at' => now(),
                'vendor' => $data['vendor'] ?? $issue->vendor,
                'cost_cents' => $data['cost_cents'] ?? $issue->cost_cents,
                'is_replaced' => $data['is_replaced'] ?? false,
                'replacement_equipment_item_id' => $data['replacement_equipment_item_id'] ?? null,
            ]);

            if ($issue->type === EquipmentIssueType::Preventive && $issue->maintenancePlan !== null) {
                $this->rollPlanForward->handle($issue->maintenancePlan);
            }

            $this->ledger->handle(
                $issue->station,
                $actor,
                LedgerEventType::IssueResolved,
                "Incident résolu pour {$equipment->asset_tag}",
                [[
                    'equipment_item_id' => $equipment->id,
                    'before' => $before,
                    'after' => $this->equipmentState($equipment->refresh()),
                ]],
                ['reservation_id' => $issue->reservation_id, 'payload' => array_filter([
                    'resolution_notes' => $data['resolution_notes'],
                    'vendor' => $issue->vendor,
                    'cost_cents' => $issue->cost_cents,
                    'plan_id' => $issue->maintenance_plan_id,
                    'replaced' => $issue->is_replaced ?: null,
                    'replacement_equipment_item_id' => $issue->replacement_equipment_item_id,
                ], fn (mixed $value): bool => $value !== null)],
            );

            if ($isRetiring) {
                $this->retireEquipmentItem->detachFromKits($equipment, $actor);
            }

            $this->notifier->equipmentIssueStatusChanged($issue, $actor);

            return $issue->fresh(['equipmentItem.currentLocation', 'resolvedBy']) ?? $issue;
        });
    }

    /**
     * @return array{condition: string, lifecycle_status: string, custody_status: string, current_location_id: int|null}
     */
    private function equipmentState(EquipmentItem $equipmentItem): array
    {
        return [
            'condition' => $equipmentItem->condition->value,
            'lifecycle_status' => $equipmentItem->lifecycle_status->value,
            'custody_status' => $equipmentItem->custody_status->value,
            'current_location_id' => $equipmentItem->current_location_id,
        ];
    }
}
