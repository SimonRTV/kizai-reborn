<?php

namespace App\Actions\Productions;

use App\Enums\ProductionStatus;
use App\Enums\ReservationStatus;
use App\Models\Production;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create or update a production (shoot or programme) of a station together with its crew.
 *
 * The lead user and every crew member must belong to the station, the code is unique per station and
 * the production cannot end before it starts. Archived productions are read-only until they are restored.
 * Like archiving, cancelling waits until no reservation of the production is still open (requested, approved
 * or with equipment out), so no booking keeps equipment for a production that no longer takes place.
 * Production changes are not ledger events: the ledger only records what happens to equipment.
 */
class SaveProduction
{
    /**
     * @param  array{code: string|null, name: string, client: string|null, status: string, starts_on: string, ends_on: string, location_name: string|null, location_address: string|null, lead_user_id: int|null, notes: string|null, crew: list<array{user_id: int, role_label: string|null}>}  $data
     */
    public function handle(Station $station, User $actor, array $data, ?Production $production = null): Production
    {
        return DB::transaction(function () use ($station, $actor, $data, $production): Production {
            if ($production !== null) {
                $production = Production::query()->lockForUpdate()->findOrFail($production->id);

                if ($production->station_id !== $station->id) {
                    throw ValidationException::withMessages(['production' => 'Cette production n’appartient pas à la station active.']);
                }

                if ($production->archived_at !== null) {
                    throw ValidationException::withMessages(['production' => 'Cette production est archivée : restaurez-la avant de la modifier.']);
                }

                if ($data['status'] === ProductionStatus::Cancelled->value
                    && $production->status !== ProductionStatus::Cancelled
                    && $production->reservations()->whereIn('status', array_filter(ReservationStatus::cases(), fn (ReservationStatus $status): bool => $status->isBlocking()))->exists()) {
                    throw ValidationException::withMessages([
                        'status' => 'Cette production a encore des réservations en cours : terminez-les ou annulez-les avant d’annuler la production.',
                    ]);
                }
            }

            if (Carbon::parse($data['ends_on'])->lt(Carbon::parse($data['starts_on']))) {
                throw ValidationException::withMessages(['ends_on' => 'La production ne peut pas se terminer avant son début.']);
            }

            $code = filled($data['code']) ? trim((string) $data['code']) : null;

            if ($code !== null && $station->productions()
                ->where('code', $code)
                ->when($production !== null, fn ($query) => $query->whereKeyNot($production?->id))
                ->exists()) {
                throw ValidationException::withMessages(['code' => 'Ce code est déjà utilisé par une autre production de la station.']);
            }

            $crew = collect($data['crew'])->keyBy(fn (array $member): int => (int) $member['user_id']);
            $memberIds = $station->users()
                ->whereIn('users.id', $crew->keys()->push((int) ($data['lead_user_id'] ?? 0))->filter()->all())
                ->pluck('users.id')
                ->map(fn (mixed $id): int => (int) $id);

            if ($data['lead_user_id'] !== null && ! $memberIds->contains($data['lead_user_id'])) {
                throw ValidationException::withMessages(['lead_user_id' => 'La personne responsable de la production doit être membre de la station.']);
            }

            if ($crew->keys()->diff($memberIds)->isNotEmpty()) {
                throw ValidationException::withMessages(['crew' => 'Chaque membre de l’équipe doit être membre de la station.']);
            }

            $attributes = [
                'code' => $code,
                'name' => $data['name'],
                'client' => $data['client'],
                'status' => $data['status'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'location_name' => $data['location_name'],
                'location_address' => $data['location_address'],
                'lead_user_id' => $data['lead_user_id'],
                'notes' => $data['notes'],
            ];

            if ($production === null) {
                $production = $station->productions()->create([...$attributes, 'created_by_id' => $actor->id]);
            } else {
                $production->update($attributes);
            }

            $production->crew()->sync($crew
                ->map(fn (array $member): array => ['role_label' => filled($member['role_label']) ? trim((string) $member['role_label']) : null])
                ->all());

            return $production->refresh();
        });
    }
}
