<?php

namespace App\Actions\Productions;

use App\Models\Production;
use Illuminate\Support\Facades\DB;

/**
 * Bring an archived production back: it can be edited and booked for again.
 */
class RestoreProduction
{
    public function handle(Production $production): Production
    {
        return DB::transaction(function () use ($production): Production {
            $production = Production::query()->lockForUpdate()->findOrFail($production->id);

            if ($production->archived_at !== null) {
                $production->update(['archived_at' => null]);
            }

            return $production;
        });
    }
}
