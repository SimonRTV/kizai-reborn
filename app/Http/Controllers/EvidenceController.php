<?php

namespace App\Http\Controllers;

use App\Actions\Media\ServeStationMedia;
use App\Models\ConditionReport;
use App\Models\Media;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EvidenceController extends Controller
{
    /**
     * Stream an evidence photo (or its thumbnail with `?size=thumb`) to managers and reservation participants.
     */
    public function __invoke(Request $request, ConditionReport $conditionReport, Media $media, ServeStationMedia $serveStationMedia): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($conditionReport->attachments()->whereKey($media->id)->exists(), 404);
        abort_unless($user->stations()->whereKey($conditionReport->station_id)->exists(), 404);
        abort_unless($conditionReport->station_id === $user->current_station_id, 404);
        Gate::authorize('view', $conditionReport->reservation);

        return $serveStationMedia->handle($media, $request->query('size') === 'thumb');
    }
}
