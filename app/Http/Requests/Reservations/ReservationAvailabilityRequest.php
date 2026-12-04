<?php

namespace App\Http\Requests\Reservations;

use App\Models\Reservation;
use App\Models\Vehicle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReservationAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Reservation::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;

        return [
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'search' => ['nullable', 'string', 'max:160'],
            'equipment_category_id' => ['nullable', 'integer', Rule::exists('equipment_categories', 'id')->where('station_id', $stationId)],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('station_id', $stationId)],
            'reservation_id' => ['nullable', 'ulid', Rule::exists('reservations', 'id')->where('station_id', $stationId)],
            'equipment_item_ids' => ['sometimes', 'array'],
            'equipment_item_ids.*' => ['ulid', 'distinct', Rule::exists('equipment_items', 'id')->where('station_id', $stationId)],
            'kit_ids' => ['sometimes', 'array'],
            'kit_ids.*' => ['ulid', 'distinct', Rule::exists('kits', 'id')->where('station_id', $stationId)],
            'production_id' => ['nullable', 'ulid', Rule::exists('productions', 'id')->where('station_id', $stationId)],
        ];
    }

    /**
     * Only reservations the user may edit can be excluded from the conflict check.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->filled('reservation_id')) {
                return;
            }

            $reservation = Reservation::query()->find($this->string('reservation_id')->toString());

            if ($reservation !== null && ! ($this->user()?->can('update', $reservation) ?? false)) {
                $validator->errors()->add('reservation_id', 'Cette réservation ne peut pas être exclue de la vérification de disponibilité.');
            }
        }];
    }

    /**
     * Vans are only listed for users who may see the vehicles of the station.
     *
     * @return array{starts_at: string, ends_at: string, search: string|null, equipment_category_id: int|null, location_id: int|null, reservation_id: string|null, equipment_item_ids: array<int, string>, kit_ids: array<int, string>, production_id: string|null, include_vehicles: bool}
     */
    public function payload(): array
    {
        return [
            'starts_at' => $this->string('starts_at')->toString(),
            'ends_at' => $this->string('ends_at')->toString(),
            'search' => $this->filled('search') ? $this->string('search')->toString() : null,
            'equipment_category_id' => $this->filled('equipment_category_id') ? $this->integer('equipment_category_id') : null,
            'location_id' => $this->filled('location_id') ? $this->integer('location_id') : null,
            'reservation_id' => $this->filled('reservation_id') ? $this->string('reservation_id')->toString() : null,
            'equipment_item_ids' => array_values(array_map(fn (mixed $id): string => (string) $id, $this->array('equipment_item_ids'))),
            'kit_ids' => array_values(array_map(fn (mixed $id): string => (string) $id, $this->array('kit_ids'))),
            'production_id' => $this->filled('production_id') ? $this->string('production_id')->toString() : null,
            'include_vehicles' => $this->user()?->can('viewAny', Vehicle::class) ?? false,
        ];
    }
}
