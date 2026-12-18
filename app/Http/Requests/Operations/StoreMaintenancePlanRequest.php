<?php

namespace App\Http\Requests\Operations;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreMaintenancePlanRequest extends FormRequest
{
    /** @var list<int>|null */
    private ?array $assignableIds = null;

    public function authorize(): bool
    {
        return $this->user()?->can('create', MaintenancePlan::class) ?? false;
    }

    /**
     * A plan targets exactly one equipment item or one category of the active station.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;

        return [
            'equipment_item_id' => [
                'nullable',
                'string',
                Rule::exists('equipment_items', 'id')
                    ->where('station_id', $stationId)
                    ->whereNot('lifecycle_status', EquipmentLifecycleStatus::Retired->value),
            ],
            'equipment_category_id' => [
                'nullable',
                'integer',
                Rule::exists('equipment_categories', 'id')->where('station_id', $stationId),
            ],
            ...$this->planRules(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->filled('equipment_item_id') === $this->filled('equipment_category_id')) {
                    $validator->errors()->add(
                        $this->filled('equipment_item_id') ? 'equipment_category_id' : 'equipment_item_id',
                        'Choisissez soit un matériel, soit une catégorie.',
                    );
                }

                $this->validateSchedule($validator, $this->targetItem());
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Donnez un nom à ce plan d’entretien.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'equipment_item_id' => 'matériel',
            'equipment_category_id' => 'catégorie',
            'name' => 'nom',
            'interval_months' => 'intervalle en mois',
            'interval_km' => 'intervalle en kilomètres',
            'lead_days' => 'délai d’anticipation',
            'next_due_on' => 'prochaine échéance',
            'next_due_km' => 'prochain kilométrage',
            'notes' => 'notes',
            'assignee_ids' => 'responsables',
        ];
    }

    /**
     * @return array{equipment_item_id?: string|null, equipment_category_id?: int|null, name: string, interval_months: int|null, interval_km: int|null, lead_days: int, next_due_on: string|null, next_due_km: int|null, notes: string|null, is_active: bool, assignee_ids: list<int>|null}
     */
    public function payload(): array
    {
        return [
            'equipment_item_id' => $this->filled('equipment_item_id') ? $this->string('equipment_item_id')->toString() : null,
            'equipment_category_id' => $this->filled('equipment_category_id') ? $this->integer('equipment_category_id') : null,
            ...$this->planPayload(),
        ];
    }

    /**
     * The fields shared by creation and update. Responsible people are active members of the station who may
     * view incidents (the people a work order can be assigned to); leaving `assignee_ids` out keeps them as they are.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function planRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'interval_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'interval_km' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'lead_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'next_due_on' => ['nullable', 'date_format:Y-m-d'],
            'next_due_km' => ['nullable', 'integer', 'min:0', 'max:4000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'assignee_ids' => ['sometimes', 'array', 'max:20'],
            'assignee_ids.*' => [
                'integer',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! in_array((int) $value, $this->assignableIds(), true)) {
                        $fail('Seuls les membres actifs de la station autorisés à consulter les incidents peuvent être responsables.');
                    }
                },
            ],
        ];
    }

    /**
     * A plan needs an interval, and mileage only makes sense for the chassis of a vehicle.
     */
    protected function validateSchedule(Validator $validator, ?EquipmentItem $equipmentItem): void
    {
        if (! $this->filled('interval_months') && ! $this->filled('interval_km')) {
            $validator->errors()->add('interval_months', 'Indiquez un intervalle en mois ou en kilomètres.');
        }

        if ($equipmentItem?->vehicle !== null) {
            return;
        }

        foreach (['interval_km', 'next_due_km'] as $field) {
            if ($this->filled($field)) {
                $validator->errors()->add($field, 'Le kilométrage ne s’applique qu’à un véhicule.');
            }
        }
    }

    /**
     * @return array{name: string, interval_months: int|null, interval_km: int|null, lead_days: int, next_due_on: string|null, next_due_km: int|null, notes: string|null, is_active: bool, assignee_ids: list<int>|null}
     */
    protected function planPayload(): array
    {
        return [
            'name' => $this->string('name')->trim()->toString(),
            'interval_months' => $this->filled('interval_months') ? $this->integer('interval_months') : null,
            'interval_km' => $this->filled('interval_km') ? $this->integer('interval_km') : null,
            'lead_days' => $this->filled('lead_days') ? $this->integer('lead_days') : 14,
            'next_due_on' => $this->filled('next_due_on') ? $this->string('next_due_on')->toString() : null,
            'next_due_km' => $this->filled('next_due_km') ? $this->integer('next_due_km') : null,
            'notes' => $this->filled('notes') ? $this->string('notes')->trim()->toString() : null,
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : true,
            'assignee_ids' => $this->has('assignee_ids')
                ? array_values(array_map('intval', (array) $this->input('assignee_ids', [])))
                : null,
        ];
    }

    /**
     * Ids of the members that may be made responsible, computed once per request. The current responsible
     * people of an edited plan are not refused when they are no longer assignable: the action drops them.
     *
     * @return list<int>
     */
    private function assignableIds(): array
    {
        if ($this->assignableIds !== null) {
            return $this->assignableIds;
        }

        $station = $this->user()?->currentStation;
        $plan = $this->route('maintenance_plan');

        return $this->assignableIds = array_values(array_unique([
            ...($station === null ? [] : AssignEquipmentIssue::assignableMembers($station)->map(fn (User $member): int => $member->id)->all()),
            ...($plan instanceof MaintenancePlan ? $plan->assignees()->get(['users.id'])->map(fn (User $user): int => $user->id)->all() : []),
        ]));
    }

    /**
     * The targeted equipment item of the active station, when the plan targets one.
     */
    protected function targetItem(): ?EquipmentItem
    {
        if (! $this->filled('equipment_item_id') || ! is_string($this->input('equipment_item_id'))) {
            return null;
        }

        return EquipmentItem::query()
            ->where('station_id', $this->user()?->current_station_id)
            ->with('vehicle')
            ->find($this->input('equipment_item_id'));
    }
}
