<?php

namespace App\Actions\ConditionReports;

use App\Models\ConditionReport;
use App\Models\Media;
use Illuminate\Database\Eloquent\Collection;

/**
 * Serialize condition reports (with their evidence photos) for reservation and issue pages.
 *
 * Callers eager-load `actor:id,name`, `location:id,name`, `equipmentItem:id,asset_tag,name` and `attachments`
 * to avoid N+1 queries (a missing equipment relation is loaded here in one query).
 * Vue builds photo URLs with the Wayfinder `evidence.show` route (`?size=thumb` for thumbnails).
 */
class SerializeConditionReports
{
    /**
     * @param  iterable<ConditionReport>  $reports
     * @return list<array{id: int, phase: string, phase_label: string, condition: string, disposition: string|null, notes: string|null, odometer_km: int|null, reported_at: string, actor: array{id: int, name: string}|null, location: array{id: int, name: string}|null, reservation_item_id: int|null, equipment_item_id: string, equipment_item: array{id: string, asset_tag: string, name: string}, photos: list<array{id: string, name: string, mime_type: string}>}>
     */
    public function handle(iterable $reports): array
    {
        $reports = new Collection(is_array($reports) ? $reports : iterator_to_array($reports, false));
        $reports->loadMissing('equipmentItem:id,asset_tag,name');
        $serialized = [];

        foreach ($reports as $report) {
            $serialized[] = [
                'id' => $report->id,
                'phase' => $report->phase->value,
                'phase_label' => $report->phase->label(),
                'condition' => $report->condition->value,
                'disposition' => $report->disposition?->value,
                'notes' => $report->notes,
                'odometer_km' => $report->odometer_km,
                'reported_at' => $report->reported_at->toIso8601String(),
                'actor' => $report->actor === null ? null : ['id' => $report->actor->id, 'name' => $report->actor->name],
                'location' => $report->location === null ? null : ['id' => $report->location->id, 'name' => $report->location->name],
                'reservation_item_id' => $report->reservation_item_id,
                'equipment_item_id' => $report->equipment_item_id,
                'equipment_item' => $report->equipmentItem->only(['id', 'asset_tag', 'name']),
                'photos' => array_values($report->attachments
                    ->map(fn (Media $media): array => [
                        'id' => $media->id,
                        'name' => $media->original_name,
                        'mime_type' => $media->mime_type,
                    ])
                    ->all()),
            ];
        }

        return $serialized;
    }
}
