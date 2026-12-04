<?php

namespace App\Http\Requests\Catalog;

use App\Actions\Kits\SaveKit;
use App\Models\Kit;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreKitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Kit::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;
        $kitId = $this->currentKit()?->id;

        return [
            'asset_tag' => [
                'bail', 'required', 'string', 'max:80',
                Rule::unique('kits')->where('station_id', $stationId)->ignore($kitId),
                function (string $attribute, mixed $value, Closure $fail) use ($stationId, $kitId): void {
                    // Tags are unique across the kits AND the equipment of the station (scan resolution),
                    // regardless of case: "kit-01" and "KIT-01" scan to the same record.
                    if (! is_string($value) || $this->currentKit()?->asset_tag === $value) {
                        return;
                    }

                    $sameTag = DB::table('kits')
                        ->where('station_id', $stationId)
                        ->whereRaw('lower(asset_tag) = lower(?)', [$value])
                        ->when($kitId !== null, fn ($query) => $query->where('id', '!=', $kitId))
                        ->value('asset_tag');

                    if (is_string($sameTag)) {
                        $fail("Cet identifiant est déjà utilisé par le kit {$sameTag} de la station, peut-être archivé (majuscules et minuscules ne sont pas distinguées).");

                        return;
                    }

                    if (DB::table('equipment_items')->where('station_id', $stationId)->whereRaw('lower(asset_tag) = lower(?)', [$value])->exists()) {
                        $fail('Cet identifiant est déjà utilisé par un matériel de la station.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:4000'],
            'image' => StoreEquipmentItemRequest::imageRules(),
            'remove_image' => ['sometimes', 'boolean'],
            'home_location_id' => ['nullable', Rule::exists('locations', 'id')->where('station_id', $stationId)],
            'is_indivisible' => ['sometimes', 'boolean'],
            'equipment_item_ids' => ['required', 'array', 'min:1'],
            'equipment_item_ids.*' => ['ulid', 'distinct', Rule::exists('equipment_items', 'id')->where('station_id', $stationId)],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $kitId = $this->currentKit()?->id;
            $assigned = DB::table('kit_items')
                ->whereIn('equipment_item_id', $this->normalizedEquipmentIds())
                ->when($kitId !== null, fn ($query) => $query->where('kit_id', '!=', $kitId))
                ->exists();

            if ($assigned) {
                $validator->errors()->add('equipment_item_ids', 'Un matériel ne peut appartenir qu’à un seul kit actif.');
            }

            if ($this->changesVehicleLoadout()) {
                $validator->errors()->add('equipment_item_ids', 'La composition de la dotation fixe d’un véhicule se modifie depuis la fiche du véhicule.');
            }

            $kit = $this->currentKit();

            if ($kit !== null && $kit->vehicle()->exists()) {
                if ($this->string('asset_tag')->toString() !== $kit->asset_tag) {
                    $validator->errors()->add('asset_tag', SaveKit::LOADOUT_TAG_MESSAGE);
                }

                if (($this->filled('home_location_id') ? $this->integer('home_location_id') : null) !== $kit->home_location_id) {
                    $validator->errors()->add('home_location_id', SaveKit::LOADOUT_HOME_MESSAGE);
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'is_indivisible' => 'kit indivisible',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'asset_tag.unique' => 'Cet identifiant est déjà utilisé par un kit de la station, peut-être archivé (filtre « Archivés »).',
        ];
    }

    /**
     * Normalized kit data. The indivisible flag is only part of the payload when the form sent it,
     * and the fitted loadout of a vehicle always stays indivisible.
     *
     * @return array{asset_tag: string, name: string, description: string|null, image: UploadedFile|null, remove_image: bool, home_location_id: int|null, is_indivisible?: bool, equipment_item_ids: array<int, string>}
     */
    public function payload(): array
    {
        $image = $this->file('image');
        $isVehicleLoadout = $this->currentKit()?->vehicle()->exists() ?? false;

        return [
            ...($this->has('is_indivisible') && ! $isVehicleLoadout ? ['is_indivisible' => $this->boolean('is_indivisible')] : []),
            'asset_tag' => $this->string('asset_tag')->toString(),
            'name' => $this->string('name')->toString(),
            'description' => $this->filled('description') ? $this->string('description')->toString() : null,
            'image' => $image instanceof UploadedFile ? $image : null,
            'remove_image' => $this->boolean('remove_image'),
            'home_location_id' => $this->filled('home_location_id') ? $this->integer('home_location_id') : null,
            'equipment_item_ids' => $this->normalizedEquipmentIds(),
        ];
    }

    protected function currentKit(): ?Kit
    {
        $kit = $this->route('kit');

        return $kit instanceof Kit ? $kit : null;
    }

    /**
     * The fitted loadout of a vehicle is owned by the vehicle: its members only change through the vehicle
     * form (which keeps the chassis, refuses unavailable items and moves new ones into the cargo space).
     */
    private function changesVehicleLoadout(): bool
    {
        $kit = $this->currentKit();

        if ($kit === null || ! $kit->vehicle()->exists()) {
            return false;
        }

        $currentIds = $kit->equipmentItems()->pluck('equipment_items.id')
            ->map(fn (mixed $id): string => strtolower((string) $id))
            ->sort()
            ->values()
            ->all();
        $submittedIds = collect($this->normalizedEquipmentIds())->unique()->sort()->values()->all();

        return $currentIds !== $submittedIds;
    }

    /** @return array<int, string> */
    private function normalizedEquipmentIds(): array
    {
        return array_values(array_map(fn (mixed $id): string => strtolower((string) $id), array_filter($this->array('equipment_item_ids'), 'is_scalar')));
    }
}
