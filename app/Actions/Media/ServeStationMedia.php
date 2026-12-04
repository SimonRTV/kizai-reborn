<?php

namespace App\Actions\Media;

use App\Models\Media;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stream a catalog image or evidence photo inline for station-aware controllers.
 *
 * Authorization is the caller's job (station membership and policy); this only serves the file
 * with the same hardened headers as the template media file controller.
 */
class ServeStationMedia
{
    /**
     * @param  bool  $immutable  The URL carries a cache-buster (`v=`): the browser of the member may keep the
     *                           file (private cache only, never a shared one). Evidence photos stay uncached.
     */
    public function handle(Media $media, bool $thumbnail = false, bool $immutable = false): StreamedResponse
    {
        $disk = Storage::disk($media->disk);
        $cacheControl = $immutable ? 'private, max-age=31536000, immutable' : 'private, no-store';

        if ($thumbnail && $media->thumbnail_path !== null) {
            abort_unless($disk->exists($media->thumbnail_path), 404);

            return $disk->response($media->thumbnail_path, 'thumbnail.jpg', [
                'Content-Type' => 'image/jpeg',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => $cacheControl,
            ]);
        }

        abort_unless($disk->exists($media->path), 404);

        return $disk->response($media->path, $media->original_name, [
            'Content-Type' => $media->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $cacheControl,
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }
}
