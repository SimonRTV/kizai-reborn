<?php

namespace App\Http\Requests\Catalog;

use App\Actions\Equipment\ListEquipment;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Catalog filters: categories and locations of the active station, known lifecycle and custody statuses.
 */
class IndexEquipmentItemRequest extends FormRequest
{
    /** @var list<string> */
    public const WITHOUT_OPTIONS = ['category', 'location', 'both'];

    /** @var list<string> */
    public const VIEWS = ['cards', 'list'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', EquipmentItem::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;

        return [
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'integer', Rule::exists('equipment_categories', 'id')->where('station_id', $stationId)],
            'location' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('station_id', $stationId)],
            'lifecycle' => ['nullable', 'string', Rule::in([ListEquipment::ALL_LIFECYCLES, ...array_column(EquipmentLifecycleStatus::cases(), 'value')])],
            'custody' => ['nullable', 'string', Rule::enum(EquipmentCustodyStatus::class)],
            'without' => ['nullable', 'string', 'max:20'],
            'view' => ['nullable', 'string', Rule::in(self::VIEWS)],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'search' => 'recherche',
            'category' => 'catégorie',
            'location' => 'emplacement',
            'lifecycle' => 'cycle de vie',
            'custody' => 'garde',
            'without' => 'filtre « sans »',
            'view' => 'affichage',
        ];
    }

    /**
     * Normalized filters, echoed back to the page as strings.
     *
     * `lifecycle` null hides retired equipment, "all" lists every lifecycle. `without` lists the
     * equipment with no category, no location or neither; an unknown value is ignored so that an
     * outdated link still opens the catalogue. `view` is the cards or the dense list.
     *
     * @return array{search: string|null, category: string|null, location: string|null, lifecycle: string|null, custody: string|null, without: string|null, view: string}
     */
    public function filters(): array
    {
        $search = $this->string('search')->trim()->toString();
        $without = $this->string('without')->toString();
        $without = in_array($without, self::WITHOUT_OPTIONS, true) ? $without : null;

        return [
            'search' => $search !== '' ? $search : null,
            'category' => $this->filled('category') && ! in_array($without, ['category', 'both'], true) ? (string) $this->integer('category') : null,
            'location' => $this->filled('location') && ! in_array($without, ['location', 'both'], true) ? (string) $this->integer('location') : null,
            'lifecycle' => $this->filled('lifecycle') ? $this->string('lifecycle')->toString() : null,
            'custody' => $this->filled('custody') ? $this->string('custody')->toString() : null,
            'without' => $without,
            'view' => $this->string('view')->toString() === 'list' ? 'list' : 'cards',
        ];
    }
}
