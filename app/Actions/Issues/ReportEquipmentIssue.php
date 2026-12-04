<?php

namespace App\Actions\Issues;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Let any colleague report a problem on equipment at any time, outside a checkout or a return.
 *
 * The report opens an issue, or completes the fault issue already open on the item so it keeps ONE work
 * order (preventive work orders are left alone). The equipment state is never changed: a manager triages
 * the report and decides whether to start a maintenance. The `wasRecentlyCreated` flag of the returned
 * issue tells whether a new issue was opened.
 */
class ReportEquipmentIssue
{
    /**
     * The problem types a colleague may report.
     *
     * @var list<EquipmentIssueType>
     */
    public const TYPES = [EquipmentIssueType::Damage, EquipmentIssueType::Missing, EquipmentIssueType::Maintenance];

    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
    ) {}

    public function handle(EquipmentItem $equipmentItem, User $actor, EquipmentIssueType $type, string $description): EquipmentIssue
    {
        return DB::transaction(function () use ($equipmentItem, $actor, $type, $description): EquipmentIssue {
            $equipmentItem = EquipmentItem::query()->lockForUpdate()->findOrFail($equipmentItem->id);
            $description = trim($description);

            if ($equipmentItem->lifecycle_status === EquipmentLifecycleStatus::Retired) {
                throw ValidationException::withMessages([
                    'equipment' => 'Ce matériel est retiré du service : aucun problème ne peut plus être signalé.',
                ]);
            }

            $existingIssue = $equipmentItem->issues()
                ->where('status', EquipmentIssueStatus::Open)
                ->where('type', '!=', EquipmentIssueType::Preventive)
                ->oldest('opened_at')
                ->oldest('id')
                ->lockForUpdate()
                ->first();

            if ($existingIssue === null) {
                $issue = $equipmentItem->issues()->create([
                    'station_id' => $equipmentItem->station_id,
                    'opened_by_id' => $actor->id,
                    'type' => $type,
                    'description' => $description,
                    'opened_at' => now(),
                ]);
            } else {
                $issue = $existingIssue;
                $issue->update([
                    'description' => trim($issue->description)."\n\nSignalement de {$actor->name} ({$type->label()}) : {$description}",
                ]);
            }

            $state = [
                'condition' => $equipmentItem->condition->value,
                'lifecycle_status' => $equipmentItem->lifecycle_status->value,
                'custody_status' => $equipmentItem->custody_status->value,
                'current_location_id' => $equipmentItem->current_location_id,
            ];

            $this->ledger->handle(
                $equipmentItem->station,
                $actor,
                LedgerEventType::IssueOpened,
                "Problème signalé pour {$equipmentItem->asset_tag}",
                [['equipment_item_id' => $equipmentItem->id, 'before' => $state, 'after' => $state]],
                ['payload' => array_filter([
                    'description' => $description,
                    'issue_type' => $type->value,
                    'issue_id' => $issue->id,
                    'existing_issue_id' => $existingIssue?->id,
                    'reported' => true,
                ], fn (mixed $value): bool => $value !== null)],
            );

            $this->notifier->equipmentIssueReported($issue, $actor, appended: $existingIssue !== null);

            return $issue;
        }, attempts: 3);
    }
}
