<?php

namespace App\Http\Requests\Checkouts;

use App\Enums\EquipmentCondition;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class AcceptReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reservation = $this->route('reservation');
        $user = $this->user();

        abort_unless($reservation instanceof Reservation && $user instanceof User, 404);
        abort_if($reservation->station_id !== $user->current_station_id, 404);

        return $user->can('acceptReturn', $reservation);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $reservation = $this->route('reservation');
        $reservationId = $reservation instanceof Reservation ? $reservation->id : '';
        $stationId = $this->user()?->current_station_id;

        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.reservation_item_id' => ['required', 'integer', 'distinct', Rule::exists('reservation_items', 'id')->where('reservation_id', $reservationId)],
            'items.*.condition' => ['required', Rule::enum(EquipmentCondition::class)],
            'items.*.disposition' => ['nullable', Rule::enum(EquipmentLifecycleStatus::class)->only([EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance])],
            'items.*.notes' => ['nullable', 'required_unless:items.*.condition,good', 'required_if:items.*.disposition,maintenance', 'string', 'max:2000'],
            'items.*.location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('station_id', $stationId)],
            'items.*.odometer_km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            ...EvidencePhotoRules::for(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'items.*.notes.required_unless' => 'Ajoutez une note : l’état constaté n’est pas « Bon ».',
            'items.*.notes.required_if' => 'Ajoutez une note : elle décrit le travail à faire en maintenance.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'items.*.reservation_item_id' => 'élément réservé',
            'items.*.condition' => 'état accepté',
            'items.*.disposition' => 'disponibilité après inspection',
            'items.*.notes' => 'note d’inspection',
            'items.*.location_id' => 'emplacement',
            'items.*.odometer_km' => 'kilométrage au retour',
            'items.*.photos' => 'photos',
            'items.*.photos.*' => 'photo',
        ];
    }

    /** @return array{items: array<int, array{reservation_item_id: int, condition: string, notes: string, location_id: int|null, disposition: string|null, odometer_km: int|null, photos: list<UploadedFile>}>} */
    public function payload(): array
    {
        $items = [];

        foreach ($this->array('items') as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'reservation_item_id' => (int) ($item['reservation_item_id'] ?? 0),
                'condition' => (string) ($item['condition'] ?? ''),
                'notes' => (string) ($item['notes'] ?? ''),
                'location_id' => filled($item['location_id'] ?? null) ? (int) $item['location_id'] : null,
                'disposition' => filled($item['disposition'] ?? null) ? (string) $item['disposition'] : null,
                'odometer_km' => is_numeric($item['odometer_km'] ?? null) ? (int) $item['odometer_km'] : null,
                'photos' => EvidencePhotoRules::uploadedPhotos($this->file("items.{$key}.photos", [])),
            ];
        }

        return ['items' => $items];
    }
}
