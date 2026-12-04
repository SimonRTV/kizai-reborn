<?php

namespace App\Actions\Kits;

use App\Actions\Equipment\StoreCatalogImage;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Vehicles\SyncVehicleLoadout;
use App\Enums\LedgerEventType;
use App\Models\Kit;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create or update a kit, its members, its catalog image and the matching ledger entries.
 *
 * Existing reservation lines are snapshots and are never changed by a composition change, so equipment
 * that an editable reservation books outside the kit cannot become part of an indivisible kit.
 */
class SaveKit
{
    public const LOADOUT_TAG_MESSAGE = 'L’identifiant de la dotation fixe suit celui du véhicule : modifiez-le depuis la fiche du véhicule.';

    public const LOADOUT_HOME_MESSAGE = 'La dotation fixe d’un véhicule reste rangée dans son espace de chargement.';

    public function __construct(
        private RecordLedgerEntry $ledger,
        private StoreCatalogImage $images,
        private EnsureIndivisibleMembersAreNotBookedAlone $bookedAlone,
    ) {}

    /**
     * @param  array{asset_tag: string, name: string, description?: string|null, image?: UploadedFile|null, remove_image?: bool, home_location_id?: int|null, is_indivisible?: bool, equipment_item_ids: array<int, string>}  $data
     */
    public function handle(Station $station, User $actor, array $data, ?Kit $kit = null): Kit
    {
        $equipmentIds = collect($data['equipment_item_ids'])->map(fn (mixed $id): string => (string) $id)->unique()->values();
        $image = $data['image'] ?? null;
        $removeImage = (bool) ($data['remove_image'] ?? false);
        $attributes = array_intersect_key($data, array_flip(['asset_tag', 'name', 'description', 'home_location_id', 'is_indivisible']));

        return DB::transaction(function () use ($station, $actor, $attributes, $kit, $equipmentIds, $image, $removeImage): Kit {
            if ($kit !== null) {
                $kit = Kit::query()->lockForUpdate()->findOrFail($kit->id);

                if ($kit->archived_at !== null) {
                    throw ValidationException::withMessages(['kit' => 'Ce kit est archivé et ne peut plus être modifié.']);
                }

                $vehicle = $kit->vehicle()->with('equipmentItem:id,asset_tag')->first();

                if ($vehicle !== null) {
                    // The fitted loadout of a vehicle always stays indivisible and always holds the chassis.
                    unset($attributes['is_indivisible']);
                    $this->ensureVehicleOwnedFieldsAreKept($kit, $vehicle, $attributes);

                    if (! $equipmentIds->contains(fn (string $id): bool => strtolower($id) === strtolower($vehicle->equipment_item_id))) {
                        throw ValidationException::withMessages([
                            'equipment_item_ids' => "Le véhicule {$vehicle->plate} fait toujours partie de sa dotation fixe.",
                        ]);
                    }
                }
            }

            if ((bool) ($attributes['is_indivisible'] ?? $kit->is_indivisible ?? false)) {
                $this->bookedAlone->handle($station, $kit, $equipmentIds->all());
            }

            /** @var Collection<int, string> $oldIds */
            $oldIds = $kit?->equipmentItems()->pluck('equipment_items.id') ?? collect();
            $created = $kit === null;

            if ($kit === null) {
                $kit = $station->kits()->create($attributes);
            } else {
                $kit->update($attributes);
            }

            $kit->equipmentItems()->sync($equipmentIds->all());

            if ($image instanceof UploadedFile) {
                $this->images->handle($actor, $kit, $image);
            } elseif ($removeImage) {
                $this->images->remove($kit);
            }

            $this->ledger->handle(
                $station,
                $actor,
                $created ? LedgerEventType::KitCreated : LedgerEventType::KitUpdated,
                ($created ? 'Kit créé : ' : 'Kit mis à jour : ').$kit->name,
                [],
                ['kit_id' => $kit->id, 'payload' => [
                    ...$kit->only(['asset_tag', 'name', 'home_location_id', 'is_indivisible']),
                    'image_media_id' => $kit->attachments()->value('media.id'),
                ]],
            );

            if ($oldIds->sort()->values()->all() !== $equipmentIds->sort()->values()->all()) {
                $kitId = $kit->id;
                $this->ledger->handle(
                    $station,
                    $actor,
                    LedgerEventType::KitMembershipChanged,
                    "Composition du kit modifiée : {$kit->name}",
                    $oldIds->merge($equipmentIds)->unique()->values()->map(fn (string $id): array => [
                        'equipment_item_id' => $id,
                        'before' => ['kit_id' => $oldIds->contains($id) ? $kitId : null],
                        'after' => ['kit_id' => $equipmentIds->contains($id) ? $kitId : null],
                    ])->all(),
                    ['kit_id' => $kitId],
                );
            }

            return $kit->fresh(['homeLocation', 'equipmentItems.category', 'attachments']) ?? $kit;
        });
    }

    /**
     * The tag and the home of a van's loadout follow the vehicle (chassis tag + "-DOT", cargo space): the kit
     * form keeps them, only the vehicle form (through SyncVehicleLoadout) brings them in line.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function ensureVehicleOwnedFieldsAreKept(Kit $kit, Vehicle $vehicle, array $attributes): void
    {
        $errors = [];

        if (array_key_exists('asset_tag', $attributes)
            && $attributes['asset_tag'] !== $kit->asset_tag
            && $attributes['asset_tag'] !== SyncVehicleLoadout::kitTagFor($vehicle->equipmentItem->asset_tag)) {
            $errors['asset_tag'] = self::LOADOUT_TAG_MESSAGE;
        }

        if (array_key_exists('home_location_id', $attributes)
            && $attributes['home_location_id'] !== $kit->home_location_id
            && $attributes['home_location_id'] !== $vehicle->location_id) {
            $errors['home_location_id'] = self::LOADOUT_HOME_MESSAGE;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
