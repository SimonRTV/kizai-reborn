<?php

namespace App\Actions\Issues;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keep the work-order details of an open issue up to date: planning, vendor, cost so far and follow-up notes.
 *
 * The equipment state is not touched. The expected return date drives availability: reservations starting
 * on or after the latest expected return of the open issues may count on equipment in maintenance again.
 * When a change pushes that date back (or clears it), the crews of the requested or approved reservations
 * that lose the equipment are told, as when the maintenance started; they are exposed on the returned issue
 * as the `affectedReservations` relation. Every actual change is recorded in the ledger.
 */
class UpdateEquipmentIssueDetails
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
        private UpcomingReservationsForEquipment $upcomingReservations,
    ) {}

    /**
     * @param  array{expected_back_on: string|null, scheduled_for: string|null, vendor: string|null, cost_cents: int|null, note: string|null}  $data
     */
    public function handle(EquipmentIssue $issue, User $actor, array $data): EquipmentIssue
    {
        return DB::transaction(function () use ($issue, $actor, $data): EquipmentIssue {
            $issue = EquipmentIssue::query()->lockForUpdate()->findOrFail($issue->id);

            if ($issue->status !== EquipmentIssueStatus::Open) {
                throw ValidationException::withMessages(['issue' => 'Seul un incident ouvert peut être modifié.']);
            }

            $equipment = $issue->equipmentItem()->lockForUpdate()->firstOrFail();
            $note = $data['note'] === null ? '' : trim($data['note']);
            $before = $this->details($issue);
            $availableFromBefore = $this->availableFrom($equipment);

            $issue->update([
                'expected_back_on' => $data['expected_back_on'],
                'scheduled_for' => $data['scheduled_for'],
                'vendor' => $data['vendor'],
                'cost_cents' => $data['cost_cents'],
                'description' => $note === ''
                    ? $issue->description
                    : trim($issue->description)."\n\nNote de {$actor->name} : {$note}",
            ]);

            $after = $this->details($issue);
            $affectedReservations = $equipment->lifecycle_status === EquipmentLifecycleStatus::Maintenance
                ? $this->notifyNewlyAffectedReservations($equipment, $actor, $availableFromBefore, $this->availableFrom($equipment))
                : new Collection;

            if ($before !== $after || $note !== '') {
                $this->ledger->handle(
                    $issue->station,
                    $actor,
                    LedgerEventType::IssueUpdated,
                    "Suivi de l’incident mis à jour pour {$equipment->asset_tag}",
                    [['equipment_item_id' => $equipment->id]],
                    ['reservation_id' => $issue->reservation_id, 'payload' => array_filter([
                        'issue_id' => $issue->id,
                        'before' => $before === $after ? null : $before,
                        'after' => $before === $after ? null : $after,
                        'note' => $note === '' ? null : $note,
                        'affected_reservation_ids' => $affectedReservations->isEmpty() ? null : $affectedReservations->modelKeys(),
                    ], fn (mixed $value): bool => $value !== null)],
                );
            }

            return $issue->setRelation('affectedReservations', $affectedReservations);
        }, attempts: 3);
    }

    /**
     * @return array{expected_back_on: string|null, scheduled_for: string|null, vendor: string|null, cost_cents: int|null}
     */
    private function details(EquipmentIssue $issue): array
    {
        return [
            'expected_back_on' => $issue->expected_back_on?->toDateString(),
            'scheduled_for' => $issue->scheduled_for?->toDateString(),
            'vendor' => $issue->vendor,
            'cost_cents' => $issue->cost_cents,
        ];
    }

    /**
     * The day equipment in maintenance may be booked again: the latest expected return of its open issues
     * (null when no open issue has one, the equipment then stays unavailable).
     */
    private function availableFrom(EquipmentItem $equipment): ?string
    {
        $latest = $equipment->issues()
            ->where('status', EquipmentIssueStatus::Open)
            ->whereNotNull('expected_back_on')
            ->max('expected_back_on');

        return $latest === null ? null : CarbonImmutable::parse((string) $latest)->toDateString();
    }

    /**
     * Warn the crews whose reservation could count on the equipment before the change and no longer can.
     *
     * @return Collection<int, Reservation>
     */
    private function notifyNewlyAffectedReservations(EquipmentItem $equipment, User $actor, ?string $availableFromBefore, ?string $availableFromAfter): Collection
    {
        if ($availableFromBefore === null || ($availableFromAfter !== null && $availableFromAfter <= $availableFromBefore)) {
            return new Collection;
        }

        $timezone = $equipment->station->timezone;
        $expectedBack = $availableFromAfter === null ? null : CarbonImmutable::parse($availableFromAfter, $timezone);
        $reservations = $this->upcomingReservations->handle($equipment)
            ->filter(function (Reservation $reservation) use ($timezone, $availableFromBefore, $availableFromAfter): bool {
                $startsOn = $reservation->starts_at->copy()->setTimezone($timezone)->toDateString();

                return $startsOn >= $availableFromBefore && ($availableFromAfter === null || $startsOn < $availableFromAfter);
            })
            ->values();

        foreach ($reservations as $reservation) {
            $this->notifier->reservationEquipmentUnavailable($reservation, $equipment, $actor, $expectedBack);
        }

        return $reservations;
    }
}
