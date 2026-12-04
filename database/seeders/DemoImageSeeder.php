<?php

namespace Database\Seeders;

use App\Actions\Media\StoreMediaFile;
use App\Actions\Media\UploadMedia;
use App\Models\ConditionReport;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Media;
use App\Models\Page;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DemoImageSeeder extends Seeder
{
    private const PAGE_IMAGES = [
        'a-propos' => 'Équipe de production en studio',
        'contact' => 'Accueil de la station de télévision',
        'politique-de-confidentialite' => 'Armoire sécurisée des archives numériques',
        'services' => 'Préparation d’une caméra de plateau',
    ];

    /**
     * Existing illustrations reused for catalogue models that have no picture of their own.
     * Models missing here and without a picture (vans, control-room racks) simply stay without one.
     */
    private const ILLUSTRATIONS = [
        'riedel-bolero-s' => 'kit-com',
    ];

    public function __construct(private UploadMedia $upload, private StoreMediaFile $files) {}

    public function run(): void
    {
        $station = Station::query()->where('slug', DemoStationSeeder::STATION_SLUG)->firstOrFail();
        $owner = $station->users()->where('email', 'test@example.com')->firstOrFail();

        foreach (glob(public_path('images/demo-avatars/*.webp')) ?: [] as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            User::query()->where('email', $name.'@example.com')->whereNull('avatar')
                ->update(['avatar' => '/images/demo-avatars/'.$name.'.webp']);
        }

        foreach (Page::query()->whereIn('slug', array_keys(self::PAGE_IMAGES))->get() as $page) {
            $this->attachImage($owner, $page, $page->slug, self::PAGE_IMAGES[$page->slug]);
        }

        $equipment = $station->equipmentItems()->where('serial_number', 'like', 'DEMO-%')->get()->keyBy('id');
        foreach ($equipment as $item) {
            $this->attachImage($owner, $item, $this->illustration($item), $item->name);
        }

        foreach ($station->kits()->get() as $kit) {
            if (preg_match('/^KIT-(ENG-0[1-4]|INT-0[1-3]|LGT-0[1-3]|COM-01|DIT-01)$/D', $kit->asset_tag)) {
                $this->attachImage($owner, $kit, Str::lower(Str::beforeLast($kit->asset_tag, '-')), $kit->name);
            }
        }

        $reports = ConditionReport::query()->where('station_id', $station->id)->where('actor_user_id', $owner->id)
            ->whereIn('equipment_item_id', $equipment->keys())
            ->whereIn('notes', DemoStationSeeder::REPORT_NOTES)
            ->whereHas('reservation', fn ($query) => $query->where('purpose', 'like', DemoStationSeeder::PURPOSE_PREFIX.'%'))
            ->get();
        foreach ($reports as $report) {
            $item = $equipment->get($report->equipment_item_id);
            $this->attachImage($owner, $report, $this->illustration($item), 'Illustration de démonstration · '.$item->name);
        }
    }

    /**
     * File name (without extension) of the illustration of an item: its own model picture or a reused one.
     */
    private function illustration(EquipmentItem $item): string
    {
        $slug = Str::slug($item->manufacturer.' '.$item->model);

        return self::ILLUSTRATIONS[$slug] ?? $slug;
    }

    private function attachImage(User $owner, EquipmentItem|Kit|ConditionReport|Page $record, string $image, string $description): void
    {
        $path = database_path('seeders/images/'.$image.'.webp');
        if (! is_file($path)) {
            return;
        }

        DB::transaction(function () use ($owner, $record, $path, $description): void {
            $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            $images = $record->attachments()->whereIn('mime_type', config('media.image_mimes'))->get();
            $file = new UploadedFile($path, basename($path), 'image/webp', test: true);

            if ($images->isNotEmpty()) {
                if ($record instanceof ConditionReport) {
                    foreach ($images as $media) {
                        if ($this->isLegacyPlaceholder($media, $owner)) {
                            $this->replacePlaceholder($media, $file, $description);
                        }
                    }
                }

                return;
            }

            $media = $this->upload->handle(
                $owner, $file, $description, $description,
                visibility: $record instanceof Page && $record->is_published ? 'public' : 'private',
                tags: match (true) {
                    $record instanceof ConditionReport => [DemoStationSeeder::EVIDENCE_TAG],
                    $record instanceof Page => ['démo'],
                    default => ['catalogue'],
                },
            );
            DB::afterRollBack(fn () => Storage::disk($media->disk)->deleteDirectory($media->id));
            $record->attachments()->attach($media->id);
        });
    }

    private function replacePlaceholder(Media $media, UploadedFile $file, string $description): void
    {
        $disk = Storage::disk($media->disk);
        $oldFiles = array_filter([$media->path, $media->thumbnail_path]);
        $directory = $media->id.'/illustration';
        DB::afterRollBack(fn () => $disk->deleteDirectory($directory));
        $stored = $this->files->handle($file, $media->disk, $directory);
        $media->update([...$stored, 'title' => $description, 'alt_text' => $description]);
        DB::afterCommit(fn () => $disk->delete($oldFiles));
    }

    private function isLegacyPlaceholder(Media $media, User $owner): bool
    {
        return $media->uploaded_by === $owner->id && $media->mime_type === 'image/png'
            && in_array($media->original_name, ['return-0.png', 'return-7.png', 'return-14.png', 'return-21.png'], true)
            && $media->tags === [DemoStationSeeder::EVIDENCE_TAG]
            && Storage::disk($media->disk)->get($media->path) === base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    }
}
