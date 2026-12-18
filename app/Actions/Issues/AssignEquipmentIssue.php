<?php

namespace App\Actions\Issues;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentIssueStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Name the members responsible for an open issue (the repair or its follow-up) or for open maintenance work
 * (the people who carry it out); the wording of the ledger and of the notification follows the type.
 *
 * The list replaces the previous one. Only active members of the issue's station can be assigned (the
 * incident queue is theirs); the request
 * validates it and the action filters again under lock. Newly assigned members are notified (never the actor),
 * and every actual change is recorded in the ledger.
 */
class AssignEquipmentIssue
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
    ) {}

    /**
     * @param  list<int>  $userIds
     */
    public function handle(EquipmentIssue $issue, User $actor, array $userIds): EquipmentIssue
    {
        return DB::transaction(function () use ($issue, $actor, $userIds): EquipmentIssue {
            $issue = EquipmentIssue::query()->lockForUpdate()->findOrFail($issue->id);

            if ($issue->status !== EquipmentIssueStatus::Open) {
                throw ValidationException::withMessages(['assignee_ids' => $issue->type->isMaintenanceWork()
                    ? 'Seule une maintenance en cours peut être assignée.'
                    : 'Seul un incident ouvert peut être assigné.']);
            }

            $memberIds = self::assignableMembers($issue->station, $userIds)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->sort()
                ->values()
                ->all();
            $before = $issue->assignees()->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

            if ($before === $memberIds) {
                return $issue->load('assignees');
            }

            $issue->assignees()->sync(collect($memberIds)->mapWithKeys(fn (int $id): array => [$id => ['assigned_by_id' => $actor->id]])->all());
            $added = array_values(array_diff($memberIds, $before));
            $issue->load(['assignees', 'equipmentItem']);

            $this->ledger->handle(
                $issue->station,
                $actor,
                LedgerEventType::IssueUpdated,
                $issue->type->isMaintenanceWork()
                    ? "Responsables de la maintenance mis à jour pour {$issue->equipmentItem->asset_tag}"
                    : "Responsables de l’incident mis à jour pour {$issue->equipmentItem->asset_tag}",
                [['equipment_item_id' => $issue->equipment_item_id]],
                ['reservation_id' => $issue->reservation_id, 'payload' => [
                    'issue_id' => $issue->id,
                    'before' => ['assignee_ids' => $before],
                    'after' => ['assignee_ids' => $memberIds],
                ]],
            );

            if ($added !== []) {
                $this->notifier->equipmentIssueAssigned($issue, $issue->assignees->whereIn('id', $added)->values(), $actor);
            }

            return $issue;
        });
    }

    /**
     * Active members of the station who hold the incident view permission, by name (optionally limited to some ids).
     *
     * @param  list<int>|null  $userIds
     * @return Collection<int, User>
     */
    public static function assignableMembers(Station $station, ?array $userIds = null): Collection
    {
        return $station->users()
            ->when($userIds !== null, fn (Builder $query): Builder => $query->whereKey($userIds))
            ->whereNull('users.disabled_at')
            ->with(['roles.permissions', 'permissions'])
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->get()
            ->filter(fn (User $user): bool => $user->can(EquipmentIssuePolicy::VIEW))
            ->values();
    }
}
