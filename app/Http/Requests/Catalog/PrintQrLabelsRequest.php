<?php

namespace App\Http\Requests\Catalog;

use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A batch of QR labels: an explicit selection, and/or every active item of a location or a category.
 */
class PrintQrLabelsRequest extends FormRequest
{
    public const MAXIMUM_LABELS = 200;

    /** @var array<int, string>|null */
    private ?array $resolvedEquipmentIds = null;

    public function authorize(): bool
    {
        return $this->user()?->can('printLabels', EquipmentItem::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;

        return [
            'equipment_item_ids' => ['sometimes', 'array', 'max:'.self::MAXIMUM_LABELS],
            'equipment_item_ids.*' => ['ulid', 'distinct', Rule::exists('equipment_items', 'id')->where(fn ($query) => $query
                ->where('station_id', $stationId)
                ->where('lifecycle_status', EquipmentLifecycleStatus::Active->value))],
            'kit_ids' => ['sometimes', 'array', 'max:'.self::MAXIMUM_LABELS],
            'kit_ids.*' => ['ulid', 'distinct', Rule::exists('kits', 'id')->where(fn ($query) => $query
                ->where('station_id', $stationId)
                ->whereNull('archived_at'))],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('station_id', $stationId)],
            'category_id' => ['nullable', 'integer', Rule::exists('equipment_categories', 'id')->where('station_id', $stationId)],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'location_id' => 'emplacement',
            'category_id' => 'catégorie',
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $count = count($this->equipmentIds()) + count($this->array('kit_ids'));

            if ($count < 1) {
                $validator->errors()->add('labels', $this->hasFilter()
                    ? 'Aucun matériel actif ne correspond à cet emplacement ou à cette catégorie.'
                    : 'Sélectionnez au moins une étiquette à imprimer.');
            }

            if ($count > self::MAXIMUM_LABELS) {
                $validator->errors()->add('labels', 'Un lot d’impression peut contenir au maximum 200 étiquettes.');
            }
        }];
    }

    /** @return array{equipment_item_ids: array<int, string>, kit_ids: array<int, string>} */
    public function payload(): array
    {
        return [
            'equipment_item_ids' => $this->equipmentIds(),
            'kit_ids' => collect($this->array('kit_ids'))->map(fn (mixed $id): string => (string) $id)->values()->all(),
        ];
    }

    private function hasFilter(): bool
    {
        return $this->filled('location_id') || $this->filled('category_id');
    }

    /**
     * The explicit selection plus every active item of the chosen location and/or category
     * ("tout l’emplacement", "toute la catégorie"; both together narrow the selection).
     *
     * @return array<int, string>
     */
    private function equipmentIds(): array
    {
        if ($this->resolvedEquipmentIds !== null) {
            return $this->resolvedEquipmentIds;
        }

        $ids = collect($this->array('equipment_item_ids'))
            ->filter(fn (mixed $id): bool => is_scalar($id))
            ->map(fn (mixed $id): string => (string) $id);

        if ($this->hasFilter()) {
            $ids = $ids->merge(DB::table('equipment_items')
                ->where('station_id', $this->user()?->current_station_id)
                ->where('lifecycle_status', EquipmentLifecycleStatus::Active->value)
                ->when($this->filled('location_id'), fn ($query) => $query->where('current_location_id', $this->integer('location_id')))
                ->when($this->filled('category_id'), fn ($query) => $query->where('equipment_category_id', $this->integer('category_id')))
                ->orderBy('asset_tag')
                ->limit(self::MAXIMUM_LABELS + 1)
                ->pluck('id')
                ->map(fn (mixed $id): string => (string) $id));
        }

        return $this->resolvedEquipmentIds = $ids->unique(fn (string $id): string => strtolower($id))->values()->all();
    }
}
