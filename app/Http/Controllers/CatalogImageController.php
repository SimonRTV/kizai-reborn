<?php

namespace App\Http\Controllers;

use App\Actions\Media\ServeStationMedia;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serve catalog images to station members (the media library itself is owner-scoped).
 */
class CatalogImageController extends Controller
{
    public function equipment(Request $request, EquipmentItem $equipmentItem, ServeStationMedia $serve): StreamedResponse
    {
        abort_unless($equipmentItem->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('view', $equipmentItem);

        return $this->imageResponse($request, $equipmentItem, $serve);
    }

    public function kit(Request $request, Kit $kit, ServeStationMedia $serve): StreamedResponse
    {
        abort_unless($kit->station_id === $this->currentStation($request)->id, 404);
        Gate::authorize('view', $kit);

        return $this->imageResponse($request, $kit, $serve);
    }

    private function imageResponse(Request $request, EquipmentItem|Kit $owner, ServeStationMedia $serve): StreamedResponse
    {
        /** @var list<string> $imageMimes */
        $imageMimes = config('media.image_mimes');
        $media = $owner->attachments()
            ->whereIn('mime_type', $imageMimes)
            ->latest('media_attachments.created_at')
            ->first();

        abort_unless($media instanceof Media, 404);

        // Catalog URLs carry a `v=` cache-buster that changes with the image: such responses are cacheable,
        // but only when `v` names the image being served, so a stale or forged version is never pinned.
        $version = ($media->updated_at ?? $media->created_at)?->timestamp;

        return $serve->handle(
            $media,
            $request->query('size') === 'thumb',
            immutable: $version !== null && $request->query('v') === (string) $version,
        );
    }
}
