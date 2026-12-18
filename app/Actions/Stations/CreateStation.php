<?php

namespace App\Actions\Stations;

use App\Enums\LocationType;
use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Create a station workspace owned by the given user, with its default location and categories.
 */
class CreateStation
{
    public function __construct(private AssignStationTeamRole $assignStationTeamRole) {}

    /**
     * @param  array{name: string, timezone: string, self_return_requires_inspection?: bool}  $data
     */
    public function handle(User $owner, array $data): Station
    {
        return DB::transaction(function () use ($owner, $data): Station {
            $station = Station::query()->create([
                'name' => $data['name'],
                'slug' => $this->uniqueSlug($data['name']),
                'timezone' => $data['timezone'],
                'self_return_requires_inspection' => $data['self_return_requires_inspection'] ?? true,
            ]);

            $station->users()->attach($owner, [
                'role' => MembershipRole::Manager->value,
                'can_auto_approve' => true,
                'can_self_service' => true,
            ]);

            $station->locations()->create([
                'name' => (string) config('stations.default_location'),
                'type' => LocationType::Storage->value,
                'is_active' => true,
            ]);

            /** @var list<string> $categories */
            $categories = config('stations.default_categories', []);

            foreach ($categories as $category) {
                $station->equipmentCategories()->create(['name' => $category, 'is_active' => true]);
            }

            $owner->update(['current_station_id' => $station->id]);
            $owner->setRelation('currentStation', $station);
            $this->assignStationTeamRole->handle($owner);

            return $station;
        });
    }

    /**
     * Slugify the name and append -2, -3, … until it is free (the unique index is the backstop).
     */
    private function uniqueSlug(string $name): string
    {
        $baseSlug = Str::slug($name);

        if ($baseSlug === '') {
            $baseSlug = 'station';
        }

        $slug = $baseSlug;
        $suffix = 2;

        while (Station::query()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
