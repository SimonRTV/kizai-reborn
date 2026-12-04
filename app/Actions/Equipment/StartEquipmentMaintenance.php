<?php

namespace App\Actions\Equipment;

use App\Actions\Issues\UpcomingReservationsForEquipment;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Take available, active equipment out of service.
 *
 * The maintenance is attached to an open issue of the item (description completed, expected return and
 * vendor recorded), otherwise a maintenance-type issue is opened. The caller may name the open issue to
 * attach to (a preventive work order started from the maintenance page); without it the oldest open
 * incident is used, never a preventive work order, so an unrelated repair cannot close one when the item
 * comes back. The work order records when its maintenance started (`maintenance_started_at`).
 * The crews of the upcoming reservations that still expect the item are told right away; they are
 * exposed on the returned issue as the `affectedReservations` relation.
 */
class StartEquipmentMaintenance
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
        private UpcomingReservationsForEquipment $upcomingReservations,
    ) {}

    /**
     * @param  string|null  $expectedBackOn  Expected return date (Y-m-d) in the station timezone.
     * @param  int|null  $issueId  The open issue of the item that becomes the work order (the oldest open incident when omitted).
     */
    public function handle(EquipmentItem $equipmentItem, User $actor, string $description, ?string $expectedBackOn = null, ?string $vendor = null, ?int $issueId = null): EquipmentIssue
    {
        return DB::transaction(function () use ($equipmentItem, $actor, $description, $expectedBackOn, $vendor, $issueId): EquipmentIssue {
            $equipmentItem = EquipmentItem::query()->lockForUpdate()->findOrFail($equipmentItem->id);

            if ($equipmentItem->custody_status !== EquipmentCustodyStatus::Available) {
                throw ValidationException::withMessages([
                    'equipment' => 'Le matériel doit être disponible sur place avant de démarrer sa maintenance.',
                ]);
            }

            if ($equipmentItem->lifecycle_status !== EquipmentLifecycleStatus::Active) {
                throw ValidationException::withMessages([
                    'equipment' => 'Seul un matériel actif peut être mis en maintenance.',
                ]);
            }

            $before = $this->equipmentState($equipmentItem);
            $equipmentItem->update(['lifecycle_status' => EquipmentLifecycleStatus::Maintenance]);

            $existingIssue = $equipmentItem->issues()
                ->where('status', EquipmentIssueStatus::Open)
                ->when(
                    $issueId !== null,
                    fn (Builder $query) => $query->whereKey($issueId),
                    fn (Builder $query) => $query->where('type', '!=', EquipmentIssueType::Preventive),
                )
                ->oldest('opened_at')
                ->oldest('id')
                ->lockForUpdate()
                ->first();

            if ($issueId !== null && $existingIssue === null) {
                throw ValidationException::withMessages([
                    'issue_id' => 'Cet ordre de travail n’est plus ouvert pour ce matériel.',
                ]);
            }
            $issue = $existingIssue === null
                ? $this->openIssue($equipmentItem, $actor, $description, $expectedBackOn, $vendor)
                : $this->attachToIssue($existingIssue, $description, $expectedBackOn, $vendor);

            $this->ledger->handle(
                $equipmentItem->station,
                $actor,
                LedgerEventType::IssueOpened,
                "Maintenance démarrée pour {$equipmentItem->asset_tag}",
                [[
                    'equipment_item_id' => $equipmentItem->id,
                    'before' => $before,
                    'after' => $this->equipmentState($equipmentItem->refresh()),
                ]],
                ['payload' => array_filter([
                    'description' => $description,
                    'issue_type' => $issue->type->value,
                    'expected_back_on' => $expectedBackOn,
                    'vendor' => $vendor,
                    'existing_issue_id' => $existingIssue?->id,
                ], fn (mixed $value): bool => $value !== null)],
            );

            if ($existingIssue === null) {
                $this->notifier->equipmentIssueOpened($issue, $actor);
            }

            $affectedReservations = $this->notifyAffectedReservations($equipmentItem, $actor, $expectedBackOn);

            $issue = $issue->fresh(['equipmentItem', 'openedBy']) ?? $issue;

            return $issue->setRelation('affectedReservations', $affectedReservations);
        }, attempts: 3);
    }

    private function openIssue(EquipmentItem $equipmentItem, User $actor, string $description, ?string $expectedBackOn, ?string $vendor): EquipmentIssue
    {
        return $equipmentItem->issues()->create([
            'station_id' => $equipmentItem->station_id,
            'opened_by_id' => $actor->id,
            'type' => EquipmentIssueType::Maintenance,
            'description' => $description,
            'opened_at' => now(),
            'expected_back_on' => $expectedBackOn,
            'vendor' => $vendor,
            'maintenance_started_at' => now(),
        ]);
    }

    /**
     * Keep the existing open issue as the single work order of the item.
     */
    private function attachToIssue(EquipmentIssue $issue, string $description, ?string $expectedBackOn, ?string $vendor): EquipmentIssue
    {
        $issue->update([
            'description' => trim($issue->description)."\n\nMaintenance : {$description}",
            'expected_back_on' => $expectedBackOn ?? $issue->expected_back_on,
            'vendor' => $vendor ?? $issue->vendor,
            'maintenance_started_at' => now(),
        ]);

        return $issue;
    }

    /**
     * Requested or approved reservations still expecting the item before it is due back.
     *
     * @return Collection<int, Reservation>
     */
    private function notifyAffectedReservations(EquipmentItem $equipmentItem, User $actor, ?string $expectedBackOn): Collection
    {
        $expectedBack = $expectedBackOn === null
            ? null
            : CarbonImmutable::parse($expectedBackOn, $equipmentItem->station->timezone)->endOfDay();
        $reservations = $this->upcomingReservations->handle($equipmentItem, $expectedBack);

        foreach ($reservations as $reservation) {
            $this->notifier->reservationEquipmentUnavailable($reservation, $equipmentItem, $actor, $expectedBack);
        }

        return $reservations;
    }

    /**
     * The operational projection recorded in ledger before/after snapshots.
     *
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
