<?php

namespace App\Http\Requests\Productions;

use App\Actions\Productions\SelectableProductions;
use App\Models\Station;
use Closure;
use Illuminate\Support\Str;

/**
 * Validation rule for the optional production of a reservation or QR checkout.
 *
 * The production must belong to the active station and be neither archived nor cancelled;
 * `$keepId` is the production the edited reservation is already linked to, which always stays valid.
 */
final class SelectableProductionRule
{
    public const MESSAGE = 'Cette production n’est pas disponible dans cette station.';

    public static function for(?Station $station, ?string $keepId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($station, $keepId): void {
            if ($station === null
                || ! is_string($value)
                || ! Str::isUlid($value)
                || app(SelectableProductions::class)->find($station, $value, $keepId) === null) {
                $fail(self::MESSAGE);
            }
        };
    }
}
