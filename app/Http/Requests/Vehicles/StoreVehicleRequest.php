<?php

namespace App\Http\Requests\Vehicles;

use App\Actions\Vehicles\SaveVehicle;
use App\Actions\Vehicles\SyncVehicleLoadout;
use App\Enums\LocationType;
use App\Http\Requests\Catalog\StoreEquipmentItemRequest;
use App\Models\Station;
use App\Models\Vehicle;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreVehicleRequest extends FormRequest
{
    /**
     * Fuel types offered by the form, with their French labels.
     *
     * @var array<string, string>
     */
    public const FUEL_TYPES = [
        'diesel' => 'Diesel',
        'petrol' => 'Essence',
        'electric' => 'Électrique',
        'hybrid' => 'Hybride',
        'gas' => 'Gaz',
    ];

    /**
     * Driving licence categories offered by the form.
     *
     * @var list<string>
     */
    public const LICENSE_CATEGORIES = ['B', 'BE', 'C1', 'C1E', 'C', 'CE', 'D1', 'D'];

    public function authorize(): bool
    {
        return $this->user()?->can('create', Vehicle::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $station = $this->station();
        $vehicle = $this->currentVehicle();
        $chassisRules = StoreEquipmentItemRequest::fieldRules($station, $vehicle?->equipmentItem);

        return [
            'plate' => [
                'required', 'string', 'max:20',
                function (string $attribute, mixed $value, Closure $fail) use ($station, $vehicle): void {
                    // Plates move from an archived van to its replacement: only the vans in service count.
                    if (! is_string($value)) {
                        return;
                    }

                    if (Vehicle::normalizePlate($value) === '') {
                        $fail('La plaque doit contenir au moins une lettre ou un chiffre.');

                        return;
                    }

                    $taken = Vehicle::activeWithPlate($station->id, $value)
                        ->when($vehicle !== null, fn ($query) => $query->whereKeyNot($vehicle?->id))
                        ->exists();

                    if ($taken) {
                        $fail(SaveVehicle::PLATE_TAKEN_MESSAGE);
                    }
                },
            ],
            'vin' => ['nullable', 'string', 'max:40'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:60'],
            'payload_kg' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'license_category' => ['nullable', Rule::in(self::LICENSE_CATEGORIES)],
            'fuel_type' => ['nullable', Rule::in(array_keys(self::FUEL_TYPES))],
            'odometer_km' => [
                'nullable', 'integer', 'min:0', 'max:9999999',
                function (string $attribute, mixed $value, Closure $fail) use ($vehicle): void {
                    // A manager corrects a wrong reading (a typo at handover or return) only with its reason.
                    if ($vehicle !== null && is_numeric($value) && (int) $value < $vehicle->odometer_km && ! $this->filled('odometer_correction_reason')) {
                        $fail("Le kilométrage ne peut pas être inférieur au dernier relevé ({$vehicle->odometer_km} km).");
                    }
                },
            ],
            'odometer_correction_reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'location_id' => $vehicle === null
                ? ['nullable', 'integer', Rule::exists('locations', 'id')
                    ->where('station_id', $station->id)
                    ->where('type', LocationType::Vehicle->value)]
                : ['prohibited'],
            'asset_tag' => [
                ...$chassisRules['asset_tag'],
                function (string $attribute, mixed $value, Closure $fail) use ($station, $vehicle): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $kitTag = SyncVehicleLoadout::kitTagFor($value);
                    // Tags scan regardless of case, as in the catalog: "van-02-dot" and "VAN-02-DOT" are one tag.
                    $taken = DB::table('kits')
                        ->where('station_id', $station->id)
                        ->whereRaw('lower(asset_tag) = lower(?)', [$kitTag])
                        ->when($vehicle?->kit_id !== null, fn ($query) => $query->where('id', '!=', $vehicle?->kit_id))
                        ->exists()
                        || DB::table('equipment_items')->where('station_id', $station->id)->whereRaw('lower(asset_tag) = lower(?)', [$kitTag])->exists();

                    if ($taken) {
                        $fail("L’identifiant {$kitTag} de la dotation fixe est déjà utilisé dans la station : choisissez un autre identifiant.");
                    }
                },
            ],
            'name' => $chassisRules['name'],
            'manufacturer' => $chassisRules['manufacturer'],
            'model' => $chassisRules['model'],
            'serial_number' => $chassisRules['serial_number'],
            'acquired_on' => $chassisRules['acquired_on'],
            'description' => $chassisRules['description'],
            'image' => StoreEquipmentItemRequest::imageRules(),
            'remove_image' => ['sometimes', 'boolean'],
            'fitted_equipment_item_ids' => ['sometimes', 'array', 'max:200'],
            'fitted_equipment_item_ids.*' => ['ulid', 'distinct', Rule::exists('equipment_items', 'id')->where('station_id', $station->id)],
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $vehicle = $this->currentVehicle();
            $ids = $this->fittedEquipmentIds();

            if ($vehicle !== null && in_array($vehicle->equipment_item_id, $ids, true)) {
                $validator->errors()->add('fitted_equipment_item_ids', 'Le véhicule lui-même fait toujours partie de sa dotation fixe.');

                return;
            }

            $assigned = DB::table('kit_items')
                ->whereIn('equipment_item_id', $ids)
                ->when($vehicle?->kit_id !== null, fn ($query) => $query->where('kit_id', '!=', $vehicle?->kit_id))
                ->exists();

            if ($assigned) {
                $validator->errors()->add('fitted_equipment_item_ids', 'Un matériel ne peut appartenir qu’à un seul kit actif : retirez-le de son kit avant de l’installer dans le véhicule.');
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            ...StoreEquipmentItemRequest::fieldLabels(),
            'plate' => 'plaque',
            'vin' => 'numéro de châssis (VIN)',
            'seats' => 'places',
            'payload_kg' => 'charge utile',
            'license_category' => 'permis requis',
            'fuel_type' => 'carburant',
            'odometer_km' => 'kilométrage',
            'odometer_correction_reason' => 'motif de la correction du kilométrage',
            'location_id' => 'espace de chargement',
            'asset_tag' => 'identifiant d’actif',
            'name' => 'nom',
            'manufacturer' => 'marque',
            'model' => 'modèle',
            'serial_number' => 'numéro de série',
            'fitted_equipment_item_ids' => 'dotation fixe',
            'fitted_equipment_item_ids.*' => 'équipement installé',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'location_id.prohibited' => 'L’espace de chargement d’un véhicule existant ne change pas.',
        ];
    }

    /**
     * Validated data for SaveVehicle.
     *
     * @return array{plate: string, vin: string|null, seats: int|null, payload_kg: int|null, license_category: string|null, fuel_type: string|null, odometer_km: int|null, odometer_correction_reason: string|null, notes: string|null, location_id: int|null, chassis: array{asset_tag: string, name: string, manufacturer: string|null, model: string|null, serial_number: string|null, acquired_on: string|null, description: string|null}, image: UploadedFile|null, remove_image: bool, fitted_equipment_item_ids: array<int, string>}
     */
    public function payload(): array
    {
        $image = $this->file('image');

        return [
            'plate' => Str::upper($this->string('plate')->trim()->toString()),
            'vin' => $this->nullableString('vin'),
            'seats' => $this->filled('seats') ? $this->integer('seats') : null,
            'payload_kg' => $this->filled('payload_kg') ? $this->integer('payload_kg') : null,
            'license_category' => $this->nullableString('license_category'),
            'fuel_type' => $this->nullableString('fuel_type'),
            'odometer_km' => $this->filled('odometer_km') ? $this->integer('odometer_km') : null,
            'odometer_correction_reason' => $this->nullableString('odometer_correction_reason'),
            'notes' => $this->nullableString('notes'),
            'location_id' => $this->filled('location_id') ? $this->integer('location_id') : null,
            'chassis' => [
                'asset_tag' => $this->string('asset_tag')->trim()->toString(),
                'name' => $this->string('name')->trim()->toString(),
                'manufacturer' => $this->nullableString('manufacturer'),
                'model' => $this->nullableString('model'),
                'serial_number' => $this->nullableString('serial_number'),
                'acquired_on' => $this->nullableString('acquired_on'),
                'description' => $this->nullableString('description'),
            ],
            'image' => $image instanceof UploadedFile ? $image : null,
            'remove_image' => $this->boolean('remove_image'),
            'fitted_equipment_item_ids' => $this->fittedEquipmentIds(),
        ];
    }

    /**
     * Plates are stored in capitals, so "vd 123 456" and "VD 123 456" are the same plate.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('plate'))) {
            $this->merge(['plate' => Str::upper(trim($this->input('plate')))]);
        }
    }

    protected function currentVehicle(): ?Vehicle
    {
        $vehicle = $this->route('vehicle');

        return $vehicle instanceof Vehicle ? $vehicle : null;
    }

    private function station(): Station
    {
        $station = $this->user()?->currentStation;
        abort_unless($station instanceof Station, 403);

        return $station;
    }

    private function nullableString(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->trim()->toString() : null;
    }

    /** @return array<int, string> */
    private function fittedEquipmentIds(): array
    {
        return array_values(array_unique(array_map(
            fn (mixed $id): string => strtolower((string) $id),
            array_filter($this->array('fitted_equipment_item_ids'), 'is_scalar'),
        )));
    }
}
