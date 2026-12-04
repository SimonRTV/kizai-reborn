<?php

namespace App\Actions\ConditionReports;

use App\Actions\Media\UploadMedia;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\ReservationItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Condition reports (with private evidence photos), return dispositions and issue opening for custody flows.
 *
 * Whether a report needs a photo (`needsPhoto`) and whether it needs an issue (`ensureIssue`) are separate rules.
 *
 * Evidence photos are media-library records tagged `preuve`, attached to the report. They are always uploaded
 * inside the caller's transaction, so a rollback callback removes the stored files when the transaction fails.
 */
class ConditionReportService
{
    public const EVIDENCE_TAG = 'preuve';

    public function __construct(
        private ImportantEventNotifier $notifier,
        private UploadMedia $uploadMedia,
    ) {}

    /**
     * @param  array{condition: string, notes: string, location_id?: int|null, disposition?: string|null, odometer_km?: int|null, photos?: array<int, UploadedFile>}  $data  `odometer_km` is the optional reading of a van's chassis line.
     */
    public function createReport(ReservationItem $reservationItem, User $actor, ConditionReportPhase $phase, array $data): ConditionReport
    {
        $reservationItem->loadMissing('reservation');

        $report = ConditionReport::query()->create([
            'station_id' => $reservationItem->reservation->station_id,
            'reservation_id' => $reservationItem->reservation_id,
            'reservation_item_id' => $reservationItem->id,
            'equipment_item_id' => $reservationItem->equipment_item_id,
            'actor_user_id' => $actor->id,
            'location_id' => $data['location_id'] ?? null,
            'phase' => $phase,
            'condition' => $data['condition'],
            'disposition' => $data['disposition'] ?? null,
            'notes' => $data['notes'],
            'odometer_km' => $data['odometer_km'] ?? null,
            'reported_at' => now(),
        ]);

        foreach ($data['photos'] ?? [] as $photo) {
            try {
                $media = $this->uploadMedia->handle($actor, $photo, visibility: 'private', tags: [self::EVIDENCE_TAG]);
            } catch (Throwable $exception) {
                throw new RuntimeException('Unable to store condition report evidence.', previous: $exception);
            }

            $disk = $media->disk;
            $directory = $media->id;
            DB::afterRollBack(fn () => Storage::disk($disk)->deleteDirectory($directory));
            $report->attachments()->attach($media->id);
        }

        return $report->load('attachments');
    }

    /**
     * A photo documents every newly reported condition. An unchanged, already documented condition
     * (a known scratch, a state confirmed at inspection) needs no new photo, and a missing item cannot
     * be photographed: its note is the report.
     */
    public function needsPhoto(EquipmentCondition $reported, EquipmentCondition $current): bool
    {
        return $reported !== $current && $reported !== EquipmentCondition::Missing;
    }

    /**
     * The condition recorded when the line was handed over, if a checkout report exists.
     */
    public function handoverCondition(ReservationItem $reservationItem): ?EquipmentCondition
    {
        return $reservationItem->conditionReports()
            ->where('phase', ConditionReportPhase::Checkout)
            ->latest('id')
            ->first()
            ?->condition;
    }

    /**
     * Where equipment goes once its condition is recorded without an explicit choice.
     *
     * Damaged but usable equipment that already left in that state (the baseline) stays in service:
     * a known scratch must not take the item out of service after every loan.
     */
    public function dispositionFor(EquipmentCondition $condition, ?EquipmentCondition $baseline = null): EquipmentLifecycleStatus
    {
        return match ($condition) {
            EquipmentCondition::Good, EquipmentCondition::Worn => EquipmentLifecycleStatus::Active,
            EquipmentCondition::DamagedUsable => $baseline === EquipmentCondition::DamagedUsable
                ? EquipmentLifecycleStatus::Active
                : EquipmentLifecycleStatus::Maintenance,
            EquipmentCondition::Unusable => EquipmentLifecycleStatus::Maintenance,
            EquipmentCondition::Missing => EquipmentLifecycleStatus::Missing,
        };
    }

    public function applyAcceptedReturn(ReservationItem $reservationItem, ConditionReport $report): void
    {
        $condition = $report->condition;
        $reservationItem->equipmentItem->update([
            'condition' => $condition,
            'lifecycle_status' => $report->disposition ?? $this->dispositionFor($condition),
            'custody_status' => EquipmentCustodyStatus::Available,
            'current_location_id' => $condition === EquipmentCondition::Missing ? null : $report->location_id,
        ]);
    }

    /**
     * Make sure the outcome of a custody report is followed up by an open issue, without duplicating one.
     *
     * An issue is needed when the report reveals a new problem (damage or loss the baseline did not show)
     * or when the equipment ends up out of service (maintenance or missing): out-of-service equipment
     * always has an open issue through which it can be brought back.
     *
     * @param  EquipmentLifecycleStatus  $lifecycle  the lifecycle of the equipment after the custody step
     * @param  EquipmentCondition|null  $baseline  the condition before the report (null when unknown)
     * @return EquipmentIssue|null the issue tracking the report (`wasRecentlyCreated` tells whether it is new), or null when none is needed
     */
    public function ensureIssue(ReservationItem $reservationItem, ConditionReport $report, User $actor, EquipmentLifecycleStatus $lifecycle, ?EquipmentCondition $baseline): ?EquipmentIssue
    {
        $revealsNewProblem = $report->condition->opensIssue() && $report->condition !== $baseline;
        $isOutOfService = in_array($lifecycle, [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing], true);

        if (! $revealsNewProblem && ! $isOutOfService) {
            return null;
        }

        if (! $revealsNewProblem) {
            $openIssue = EquipmentIssue::query()
                ->where('equipment_item_id', $reservationItem->equipment_item_id)
                ->where('status', EquipmentIssueStatus::Open)
                ->latest('id')
                ->first();

            if ($openIssue !== null) {
                return $this->attachToIssue($openIssue, $report);
            }
        }

        return $this->openIssue($reservationItem, $report, $actor);
    }

    /**
     * Open the issue matching the reported condition (damage, missing, otherwise maintenance).
     *
     * An issue of the same type that is still open for the item is reused instead of opening a duplicate
     * (the note of the report is added to it); managers are only notified about a newly opened issue.
     */
    public function openIssue(ReservationItem $reservationItem, ConditionReport $report, User $actor): EquipmentIssue
    {
        $reservationItem->loadMissing('reservation');

        $type = match ($report->condition) {
            EquipmentCondition::Missing => EquipmentIssueType::Missing,
            EquipmentCondition::DamagedUsable, EquipmentCondition::Unusable => EquipmentIssueType::Damage,
            default => EquipmentIssueType::Maintenance,
        };

        $openIssue = EquipmentIssue::query()
            ->where('equipment_item_id', $reservationItem->equipment_item_id)
            ->where('status', EquipmentIssueStatus::Open)
            ->where('type', $type)
            ->latest('id')
            ->first();

        if ($openIssue !== null) {
            return $this->attachToIssue($openIssue, $report);
        }

        $issue = EquipmentIssue::query()->create([
            'station_id' => $reservationItem->reservation->station_id,
            'equipment_item_id' => $reservationItem->equipment_item_id,
            'reservation_id' => $reservationItem->reservation_id,
            'condition_report_id' => $report->id,
            'opened_by_id' => $actor->id,
            'type' => $type,
            'description' => $report->notes,
            'opened_at' => now(),
        ]);

        $this->notifier->equipmentIssueOpened($issue, $actor);

        return $issue;
    }

    /**
     * Keep the existing open issue as the single work order of the item: the note of the new report is added
     * to its description so the follow-up does not lose what was just observed.
     */
    private function attachToIssue(EquipmentIssue $issue, ConditionReport $report): EquipmentIssue
    {
        $notes = trim($report->notes);

        if ($notes !== '' && ! str_contains($issue->description, $notes)) {
            $issue->update(['description' => trim($issue->description)."\n\n{$report->phase->label()} : {$notes}"]);
        }

        return $issue;
    }
}
