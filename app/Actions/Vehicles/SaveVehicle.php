<?php

namespace App\Actions\Vehicles;

use App\Actions\Equipment\SaveEquipmentItem;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCondition;
use App\Enums\LedgerEventType;
use App\Enums\LocationType;
use App\Models\EquipmentCategory;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create or update a production van in one transaction: its chassis (an equipment item of the
 * "Véhicules" category, saved through SaveEquipmentItem), its cargo-space location (type vehicle),
 * its fitted loadout (an indivisible kit, synced by SyncVehicleLoadout) and the vehicle profile.
 *
 * A VehicleCreated / VehicleUpdated ledger entry is recorded on the chassis item; a downward odometer correction
 * also brings the van's mileage plans back within one interval of the corrected reading, in that same entry.
 */
class SaveVehicle
{
    /** Name of the category the chassis items are filed under (created in the station when missing). */
    public const CATEGORY_NAME = 'Véhicules';

    /** Error shown when another van in service already carries the plate. */
    public const PLATE_TAKEN_MESSAGE = 'Cette plaque est déjà utilisée par un véhicule actif de la station : archivez l’ancien véhicule pour la reprendre.';

    /** @var list<string> */
    private const PROFILE_FIELDS = ['plate', 'vin', 'seats', 'payload_kg', 'license_category', 'fuel_type', 'odometer_km', 'notes'];

    /** @var list<string> */
    private const CHASSIS_FIELDS = ['asset_tag', 'name', 'manufacturer', 'model', 'serial_number', 'acquired_on', 'description'];

    public function __construct(
        private SaveEquipmentItem $saveEquipment,
        private SyncVehicleLoadout $syncLoadout,
        private RecordLedgerEntry $ledger,
    ) {}

    /**
     * @param  array{plate: string, vin?: string|null, seats?: int|null, payload_kg?: int|null, license_category?: string|null, fuel_type?: string|null, odometer_km?: int|null, odometer_correction_reason?: string|null, notes?: string|null, location_id?: int|null, chassis: array{asset_tag: string, name: string, manufacturer?: string|null, model?: string|null, serial_number?: string|null, acquired_on?: string|null, description?: string|null}, image?: UploadedFile|null, remove_image?: bool, fitted_equipment_item_ids: array<int, string>}  $data
     */
    public function handle(Station $station, User $actor, array $data, ?Vehicle $vehicle = null): Vehicle
    {
        return DB::transaction(function () use ($station, $actor, $data, $vehicle): Vehicle {
            // Serialise van saves per station so two people cannot give the same plate to two vans at once.
            Station::query()->whereKey($station->id)->lockForUpdate()->first();

            if ($vehicle !== null) {
                $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);

                if ($vehicle->archived_at !== null) {
                    throw ValidationException::withMessages(['vehicle' => 'Ce véhicule est archivé et ne peut plus être modifié.']);
                }
            }

            $this->ensurePlateIsFree($station, $data['plate'], $vehicle);
            $created = $vehicle === null;
            $odometerCorrection = null;
            $before = $vehicle === null ? null : self::state($vehicle);
            $chassisData = [
                ...array_intersect_key($data['chassis'], array_flip(self::CHASSIS_FIELDS)),
                'image' => $data['image'] ?? null,
                'remove_image' => (bool) ($data['remove_image'] ?? false),
            ];

            if ($created) {
                $chassisData['equipment_category_id'] = $this->category($station)->id;
                $chassisData['condition'] = EquipmentCondition::Good->value;
            }

            $chassis = $this->saveEquipment->handle($station, $actor, $chassisData, $vehicle?->equipmentItem);
            $profile = array_intersect_key($data, array_flip(self::PROFILE_FIELDS));
            $profile['plate'] = Str::upper(trim($data['plate']));
            $profile['odometer_km'] = (int) ($data['odometer_km'] ?? $vehicle->odometer_km ?? 0);

            if ($vehicle === null) {
                $vehicle = $station->vehicles()->create([
                    ...$profile,
                    'equipment_item_id' => $chassis->id,
                    'location_id' => $this->cargoLocation($station, $profile['plate'], $chassis->name, $data['location_id'] ?? null)->id,
                ]);
            } else {
                $odometerCorrection = $this->odometerCorrection($vehicle, $profile['odometer_km'], $data['odometer_correction_reason'] ?? null);
                $vehicle->update($profile);

                if ($odometerCorrection !== null) {
                    $planAdjustments = $this->clampMileagePlans($vehicle);

                    if ($planAdjustments !== []) {
                        $odometerCorrection['maintenance_plans'] = $planAdjustments;
                    }
                }
            }

            $vehicle->setRelation('equipmentItem', $chassis);
            $vehicle->load(['location', 'kit']);
            $kit = $this->syncLoadout->handle($station, $actor, $vehicle, $data['fitted_equipment_item_ids']);
            $vehicle->setRelation('kit', $kit);

            $this->ledger->handle(
                $station,
                $actor,
                $created ? LedgerEventType::VehicleCreated : LedgerEventType::VehicleUpdated,
                ($created ? 'Véhicule créé : ' : 'Véhicule mis à jour : ')."{$chassis->name} ({$vehicle->plate})",
                [[
                    'equipment_item_id' => $chassis->id,
                    'before' => $before,
                    'after' => self::state($vehicle->fresh() ?? $vehicle),
                ]],
                ['kit_id' => $kit->id, 'payload' => [
                    'vehicle_id' => $vehicle->id,
                    'plate' => $vehicle->plate,
                    ...($odometerCorrection === null ? [] : ['odometer_correction' => $odometerCorrection]),
                ]],
            );

            return $vehicle->fresh(['equipmentItem', 'kit.equipmentItems', 'location']) ?? $vehicle;
        });
    }

    /**
     * Ledger snapshot of a vehicle profile.
     *
     * @return array<string, mixed>
     */
    public static function state(Vehicle $vehicle): array
    {
        return $vehicle->only([
            'plate', 'vin', 'seats', 'payload_kg', 'license_category', 'fuel_type', 'odometer_km', 'notes',
            'kit_id', 'location_id', 'archived_at',
        ]);
    }

    /**
     * The "Véhicules" category of the station, created (or reactivated) when needed.
     */
    private function category(Station $station): EquipmentCategory
    {
        $category = $station->equipmentCategories()->whereRaw('lower(name) = ?', [Str::lower(self::CATEGORY_NAME)])->first();

        if ($category === null) {
            return $station->equipmentCategories()->create(['name' => self::CATEGORY_NAME, 'is_active' => true]);
        }

        if (! $category->is_active) {
            $category->update(['is_active' => true]);
        }

        return $category;
    }

    /**
     * The cargo-space location of a new van: an existing vehicle location of the station that no
     * other van uses (chosen in the form), or a new location named after the plate.
     */
    private function cargoLocation(Station $station, string $plate, string $name, ?int $locationId): Location
    {
        if ($locationId !== null) {
            $location = $station->locations()
                ->whereKey($locationId)
                ->where('type', LocationType::Vehicle)
                ->whereDoesntHave('vehicle')
                ->lockForUpdate()
                ->first();

            if ($location === null) {
                throw ValidationException::withMessages(['location_id' => 'Cet emplacement n’est pas un espace de chargement libre de la station.']);
            }

            return $location;
        }

        $baseName = "{$name} · {$plate}";
        $locationName = $baseName;
        $suffix = 2;

        while ($station->locations()->where('name', $locationName)->exists()) {
            $locationName = "{$baseName} ({$suffix})";
            $suffix++;
        }

        return $station->locations()->create([
            'name' => Str::limit($locationName, 160, ''),
            'type' => LocationType::Vehicle,
            'notes' => "Espace de chargement du véhicule {$plate}.",
            'is_active' => true,
        ]);
    }

    /**
     * A plate belongs to one van in service at a time: an archived van leaves it to its replacement.
     * Plates are compared normalised (case, spaces, dots and hyphens are ignored).
     */
    private function ensurePlateIsFree(Station $station, string $plate, ?Vehicle $vehicle): void
    {
        $taken = Vehicle::activeWithPlate($station->id, $plate)
            ->when($vehicle !== null, fn ($query) => $query->whereKeyNot($vehicle->id))
            ->lockForUpdate()
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['plate' => self::PLATE_TAKEN_MESSAGE]);
        }
    }

    /**
     * After a downward correction, the mileage plans of the van whose next service was rolled forward from the
     * wrong reading come back within one interval of the corrected odometer. A due mileage is never raised.
     *
     * @return list<array{id: int, name: string, next_due_km_before: int, next_due_km_after: int}>
     */
    private function clampMileagePlans(Vehicle $vehicle): array
    {
        $adjustments = [];
        $plans = MaintenancePlan::query()
            ->where('station_id', $vehicle->station_id)
            ->where('equipment_item_id', $vehicle->equipment_item_id)
            ->where('is_active', true)
            ->whereNotNull('interval_km')
            ->whereNotNull('next_due_km')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($plans as $plan) {
            $ceiling = $vehicle->odometer_km + (int) $plan->interval_km;
            $before = (int) $plan->next_due_km;

            if ($before <= $ceiling) {
                continue;
            }

            $plan->update(['next_due_km' => $ceiling]);
            $adjustments[] = ['id' => $plan->id, 'name' => $plan->name, 'next_due_km_before' => $before, 'next_due_km_after' => $ceiling];
        }

        return $adjustments;
    }

    /**
     * The odometer never goes back, except when a manager corrects a wrong reading with its reason: the
     * correction is then returned for the ledger entry of the update.
     *
     * @return array{before: int, after: int, reason: string, maintenance_plans?: list<array{id: int, name: string, next_due_km_before: int, next_due_km_after: int}>}|null
     */
    private function odometerCorrection(Vehicle $vehicle, int $odometerKm, ?string $reason): ?array
    {
        if ($odometerKm >= $vehicle->odometer_km) {
            return null;
        }

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'odometer_km' => "Le kilométrage ne peut pas être inférieur au dernier relevé ({$vehicle->odometer_km} km).",
            ]);
        }

        return ['before' => $vehicle->odometer_km, 'after' => $odometerKm, 'reason' => $reason];
    }
}
