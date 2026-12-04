<?php

namespace App\Actions\Equipment;

use App\Actions\Media\DeleteMedia;
use App\Actions\Media\UploadMedia;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Media;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Store, replace or remove the single catalog image of an equipment item or kit.
 *
 * Must run inside the caller's save transaction: a rollback removes the newly stored files,
 * and the previous image is only deleted once the transaction has committed.
 */
class StoreCatalogImage
{
    public function __construct(
        private UploadMedia $upload,
        private DeleteMedia $delete,
    ) {}

    public function handle(User $actor, EquipmentItem|Kit $owner, UploadedFile $file): Media
    {
        $media = $this->upload->handle(
            $actor,
            $file,
            title: $owner->name,
            altText: $owner->name,
            visibility: 'private',
            tags: ['catalogue'],
        );

        DB::afterRollBack(fn (): bool => Storage::disk($media->disk)->deleteDirectory($media->id));

        $this->remove($owner);
        $owner->attachments()->attach($media->id);
        $owner->unsetRelation('attachments');

        return $media;
    }

    /**
     * Detach the current catalog image and delete it once the transaction commits.
     */
    public function remove(EquipmentItem|Kit $owner): void
    {
        $previous = $owner->attachments()->get();

        if ($previous->isEmpty()) {
            return;
        }

        $owner->attachments()->detach($previous->modelKeys());
        $owner->unsetRelation('attachments');

        DB::afterCommit(function () use ($previous): void {
            $previous->each(function (Media $media): void {
                if (! DB::table('media_attachments')->where('media_id', $media->id)->exists()) {
                    // The save is already committed: a failed clean-up is reported, never surfaced as an error.
                    rescue(fn () => $this->delete->handle($media));
                }
            });
        });
    }
}
