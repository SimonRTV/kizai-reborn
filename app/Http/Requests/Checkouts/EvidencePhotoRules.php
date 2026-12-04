<?php

namespace App\Http\Requests\Checkouts;

use Closure;
use Illuminate\Http\UploadedFile;

/**
 * Validation rules for condition-report evidence photos (images only, five per item, 10 MB each, 12 MP max).
 */
final class EvidencePhotoRules
{
    public const MAX_PHOTOS = 5;

    public const MAX_KILOBYTES = 10240;

    /** @return array<string, list<mixed>> */
    public static function for(string $prefix = 'items.*'): array
    {
        return [
            "{$prefix}.photos" => ['sometimes', 'array', 'max:'.self::MAX_PHOTOS],
            "{$prefix}.photos.*" => [
                'bail',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'extensions:jpg,jpeg,png,webp',
                'max:'.self::MAX_KILOBYTES,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $dimensions = @getimagesize($value->getPathname());

                    if ($dimensions === false || (int) config('media.max_image_pixels') < $dimensions[0] * $dimensions[1]) {
                        $fail('L’image doit contenir au maximum 12 millions de pixels.');
                    }
                },
            ],
        ];
    }

    /**
     * Uploaded photos of one keyed form item, always as a list.
     *
     * @return list<UploadedFile>
     */
    public static function uploadedPhotos(mixed $uploaded): array
    {
        $photos = is_array($uploaded) ? $uploaded : [$uploaded];

        return array_values(array_filter($photos, fn (mixed $photo): bool => $photo instanceof UploadedFile));
    }
}
