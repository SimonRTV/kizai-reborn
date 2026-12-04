<?php

namespace App\Actions\Stations;

use App\Actions\Activity\RecordActivity;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Platform oversight: bring an archived station back; its members find it again in their station switcher.
 */
class RestoreStation
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(Station $station, User $actor): void
    {
        DB::transaction(function () use ($station, $actor): void {
            $lockedStation = Station::query()->lockForUpdate()->findOrFail($station->id);
            Gate::forUser($actor)->authorize('administer', Station::class);

            if ($lockedStation->archived_at === null) {
                return;
            }

            $lockedStation->update(['archived_at' => null]);
            $this->recordActivity->handle('stations', (string) $lockedStation->id, 'restored', [
                'archived' => ['before' => true, 'after' => false],
            ], $actor);
        });

        $station->refresh();
    }
}
