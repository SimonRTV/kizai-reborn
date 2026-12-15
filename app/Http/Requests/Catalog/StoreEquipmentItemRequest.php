<?php

namespace App\Http\Requests\Catalog;

use App\Enums\EquipmentCondition;
use App\Models\EquipmentItem;
use App\Models\Station;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StoreEquipmentItemRequest extends FormRequest
{
    /**
     * Conditions a manager may set from the catalogue form. "Inutilisable" and "Manquant" take the
     * equipment out of service and are declared through the issue workflow instead.
     *
     * @var list<EquipmentCondition>
     */
    public const EDITABLE_CONDITIONS = [
        EquipmentCondition::Good,
        EquipmentCondition::Worn,
        EquipmentCondition::DamagedUsable,
    ];

    /**
     * Amounts typed in the station currency and stored in cents.
     *
     * @var array<string, string>
     */
    public const MONEY_FIELDS = [
        'purchase_price' => 'purchase_price_cents',
        'replacement_value' => 'replacement_value_cents',
    ];

    public function authorize(): bool
    {
        return $this->user()?->can('create', EquipmentItem::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return $this->equipmentRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::fieldLabels();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fieldMessages();
    }

    /**
     * Validated data ready for SaveEquipmentItem: decimal amounts become integer cents.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        if (array_key_exists('is_external_rental', $validated)) {
            $validated['is_external_rental'] = (bool) $validated['is_external_rental'];
            $validated['rental_due_back_on'] = $validated['is_external_rental'] ? ($validated['rental_due_back_on'] ?? null) : null;
        }

        return self::withAmountsInCents($validated);
    }

    /**
     * Rules for an optional catalog image: JPG, PNG or WebP, 10 Mo and 12 million pixels at most.
     *
     * @return list<mixed>
     */
    public static function imageRules(): array
    {
        return [
            'bail', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof UploadedFile) {
                    return;
                }

                $dimensions = @getimagesize($value->getPathname());

                if ($dimensions === false || (int) config('media.max_image_pixels') < $dimensions[0] * $dimensions[1]) {
                    $fail('L’image doit contenir au maximum 12 millions de pixels.');
                }
            },
        ];
    }

    /**
     * Rules of the catalogue fields of an item, shared by the form and the CSV import.
     *
     * Asset tags are unique across the equipment AND the kits of the station, so a scanned or typed
     * tag always resolves to a single record.
     *
     * @return array<string, list<mixed>>
     */
    public static function fieldRules(Station $station, ?EquipmentItem $equipmentItem = null): array
    {
        $stationId = $station->id;
        $stationToday = now($station->timezone ?? config('stations.default_timezone'))->toDateString();
        $allowedConditions = array_map(
            fn (EquipmentCondition $condition): string => $condition->value,
            self::allowedConditions($equipmentItem),
        );

        return [
            'asset_tag' => [
                'bail', 'required', 'string', 'max:80',
                Rule::unique('equipment_items')->where('station_id', $stationId)->ignore($equipmentItem?->id),
                function (string $attribute, mixed $value, Closure $fail) use ($stationId, $equipmentItem): void {
                    if (! is_string($value) || $equipmentItem?->asset_tag === $value) {
                        return;
                    }

                    // Tags are compared regardless of case: "cam-001" and "CAM-001" scan to the same record.
                    $sameTag = DB::table('equipment_items')
                        ->where('station_id', $stationId)
                        ->whereRaw('lower(asset_tag) = lower(?)', [$value])
                        ->when($equipmentItem !== null, fn ($query) => $query->where('id', '!=', $equipmentItem?->id))
                        ->value('asset_tag');

                    if (is_string($sameTag)) {
                        $fail("Cet identifiant est déjà utilisé par le matériel {$sameTag} de la station (majuscules et minuscules ne sont pas distinguées).");

                        return;
                    }

                    if (DB::table('kits')->where('station_id', $stationId)->whereRaw('lower(asset_tag) = lower(?)', [$value])->exists()) {
                        $fail('Cet identifiant est déjà utilisé par un kit de la station.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:160'],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:160'],
            'acquired_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$stationToday],
            'description' => ['nullable', 'string', 'max:4000'],
            'condition' => ['required', Rule::in($allowedConditions)],
            'purchase_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'replacement_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'warranty_until' => ['nullable', 'date_format:Y-m-d'],
            'supplier' => ['nullable', 'string', 'max:160'],
            'invoice_reference' => ['nullable', 'string', 'max:120'],
            'is_external_rental' => ['sometimes', 'boolean'],
            'rental_due_back_on' => ['nullable', 'date_format:Y-m-d', 'exclude_unless:is_external_rental,1,true'],
        ];
    }

    /**
     * Conditions the form accepts for an item: the usable ones, plus the item's current condition so an
     * edit never forces a change of the condition set by the issue workflow.
     *
     * @return list<EquipmentCondition>
     */
    public static function allowedConditions(?EquipmentItem $equipmentItem = null): array
    {
        $conditions = self::EDITABLE_CONDITIONS;
        $current = $equipmentItem?->condition;

        if ($current !== null && ! in_array($current, $conditions, true)) {
            $conditions[] = $current;
        }

        return $conditions;
    }

    /** @return array<string, string> */
    public static function fieldLabels(): array
    {
        return [
            'acquired_on' => 'date d’acquisition',
            'image' => 'image',
            'condition' => 'état',
            'purchase_price' => 'prix d’achat',
            'replacement_value' => 'valeur de remplacement',
            'warranty_until' => 'fin de garantie',
            'supplier' => 'fournisseur',
            'invoice_reference' => 'référence de facture',
            'is_external_rental' => 'location externe',
            'rental_due_back_on' => 'retour au loueur prévu',
        ];
    }

    /** @return array<string, string> */
    public static function fieldMessages(): array
    {
        return [
            'condition.in' => 'Choisissez un état utilisable. Un matériel inutilisable ou manquant se déclare en signalant un problème.',
        ];
    }

    /**
     * Accept "1 234,50", "1'234.50" or "1234.5" for an amount.
     */
    public static function normalizeAmount(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $normalized = str_replace([' ', "\u{00A0}", "\u{202F}", "'", '’'], '', trim($value));

        return $normalized === '' ? null : str_replace(',', '.', $normalized);
    }

    /**
     * Replace the validated decimal amounts by integer cents.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withAmountsInCents(array $data): array
    {
        foreach (self::MONEY_FIELDS as $field => $column) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $amount = $data[$field];
            $data[$column] = $amount === null || $amount === '' ? null : (int) round(((float) $amount) * 100);
            unset($data[$field]);
        }

        return $data;
    }

    protected function prepareForValidation(): void
    {
        foreach (array_keys(self::MONEY_FIELDS) as $field) {
            if ($this->has($field)) {
                $this->merge([$field => self::normalizeAmount($this->input($field))]);
            }
        }
    }

    /** @return array<string, mixed> */
    protected function equipmentRules(?EquipmentItem $equipmentItem = null): array
    {
        /** @var User $user */
        $user = $this->user();
        /** @var Station $station */
        $station = $user->currentStation;
        $stationId = $station->id;

        return [
            ...self::fieldRules($station, $equipmentItem),
            'equipment_category_id' => ['nullable', Rule::exists('equipment_categories', 'id')->where('station_id', $stationId)],
            'current_location_id' => ['nullable', Rule::exists('locations', 'id')->where('station_id', $stationId)],
            'image' => self::imageRules(),
            'remove_image' => ['sometimes', 'boolean'],
        ];
    }
}
