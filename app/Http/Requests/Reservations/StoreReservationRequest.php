<?php

namespace App\Http\Requests\Reservations;

use App\Enums\HandoffMode;
use App\Enums\StationCapability;
use App\Http\Requests\Productions\SelectableProductionRule;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Reservation::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;
        $reservation = $this->route('reservation');

        return [
            'production_id' => [
                'nullable',
                'string',
                SelectableProductionRule::for(
                    $this->user()?->currentStation,
                    $reservation instanceof Reservation ? $reservation->production_id : null,
                ),
            ],
            'vehicle_id' => [
                'nullable',
                'ulid',
                Rule::exists('vehicles', 'id')->where(fn ($query) => $query
                    ->where('station_id', $stationId)
                    ->where(fn ($query) => $query
                        ->whereNull('archived_at')
                        ->when(
                            $reservation instanceof Reservation && $reservation->vehicle_id !== null,
                            fn ($query) => $query->orWhere('id', $reservation instanceof Reservation ? $reservation->vehicle_id : null),
                        ))),
            ],
            'title' => ['required', 'string', 'max:160'],
            'purpose' => ['required', 'string', 'max:4000'],
            'destination' => ['required', 'string', 'max:1000'],
            'handoff_mode' => ['required', Rule::enum(HandoffMode::class)],
            'responsible_user_id' => ['required', 'integer', Rule::exists('station_user', 'user_id')->where('station_id', $stationId)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'equipment_item_ids' => ['sometimes', 'array'],
            'equipment_item_ids.*' => ['ulid', 'distinct', Rule::exists('equipment_items', 'id')->where('station_id', $stationId)],
            'kit_ids' => ['sometimes', 'array'],
            'kit_ids.*' => ['ulid', 'distinct', Rule::exists('kits', 'id')->where('station_id', $stationId)],
            'submit' => ['sometimes', 'boolean'],
            'conflict_override_reason' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['production_id' => 'production', 'vehicle_id' => 'véhicule'];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $user = $this->user();
            $station = $user?->currentStation;

            if ($user === null || $station === null) {
                return;
            }

            if (! $user->canInStation($station, StationCapability::ManageReservations) && $this->integer('responsible_user_id') !== $user->id) {
                $validator->errors()->add('responsible_user_id', 'Les membres ne peuvent réserver du matériel que pour eux-mêmes.');
            }

            if ($this->input('handoff_mode') !== HandoffMode::SelfService->value) {
                return;
            }

            $responsible = User::query()->find($this->integer('responsible_user_id'));

            if ($responsible === null || ! $responsible->canSelfServiceFor($station)) {
                $validator->errors()->add('handoff_mode', 'La personne responsable n’est pas autorisée à retirer le matériel en libre-service.');
            }
        }];
    }

    /**
     * The validated reservation data for SaveReservation (excluded equipment is not accepted over HTTP).
     *
     * `production_id` is only part of the data when the request carries the field: an empty value unlinks
     * the production, a request without the field leaves the link of an edited reservation untouched.
     *
     * `vehicle_id` follows the same rule: the van the equipment travels in (booking a van's loadout sets it).
     *
     * @return array{responsible_user_id: int, title: string, purpose: string, destination: string, handoff_mode: string, starts_at: string, ends_at: string, equipment_item_ids: array<int, string>, kit_ids: array<int, string>, submit: bool, conflict_override_reason: string|null, production_id?: string|null, vehicle_id?: string|null}
     */
    public function payload(): array
    {
        return [
            ...($this->has('vehicle_id')
                ? ['vehicle_id' => $this->filled('vehicle_id') ? $this->string('vehicle_id')->toString() : null]
                : []),
            ...($this->has('production_id')
                ? ['production_id' => $this->filled('production_id') ? $this->string('production_id')->toString() : null]
                : []),
            'responsible_user_id' => $this->integer('responsible_user_id'),
            'title' => $this->string('title')->toString(),
            'purpose' => $this->string('purpose')->toString(),
            'destination' => $this->string('destination')->toString(),
            'handoff_mode' => $this->string('handoff_mode')->toString(),
            'starts_at' => $this->string('starts_at')->toString(),
            'ends_at' => $this->string('ends_at')->toString(),
            'equipment_item_ids' => array_values(array_map(fn (mixed $id): string => (string) $id, $this->array('equipment_item_ids'))),
            'kit_ids' => array_values(array_map(fn (mixed $id): string => (string) $id, $this->array('kit_ids'))),
            'submit' => $this->boolean('submit', true),
            'conflict_override_reason' => $this->filled('conflict_override_reason') ? $this->string('conflict_override_reason')->toString() : null,
        ];
    }
}
