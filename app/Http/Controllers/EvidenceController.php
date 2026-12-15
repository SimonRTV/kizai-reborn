<?php

namespace App\Http\Controllers;

use App\Actions\Media\ServeStationMedia;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\Media;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EvidenceController extends Controller
{
    /**
     * Stream an evidence photo (or its thumbnail with `?size=thumb`) to managers, reservation participants and the
     * members assigned to an incident opened from the report.
     */
    public function __invoke(Request $request, ConditionReport $conditionReport, Media $media, ServeStationMedia $serveStationMedia): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($conditionReport->attachments()->whereKey($media->id)->exists(), 404);
        abort_unless($user->stations()->whereKey($conditionReport->station_id)->exists(), 404);
        abort_unless($conditionReport->station_id === $user->current_station_id, 404);
        abort_unless(
            Gate::allows('view', $conditionReport->reservation) || $this->isAssignedToIssueOf($conditionReport, $user),
            403,
        );

        return $serveStationMedia->handle($media, $request->query('size') === 'thumb');
    }

    private function isAssignedToIssueOf(ConditionReport $conditionReport, User $user): bool
    {
        return $user->can(EquipmentIssuePolicy::VIEW)
            && EquipmentIssue::query()
                ->where('condition_report_id', $conditionReport->id)
                ->whereHas('assignees', fn (Builder $query): Builder => $query->whereKey($user->id))
                ->exists();
    }
}
