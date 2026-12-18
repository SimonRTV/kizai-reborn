<?php

namespace App\Http\Requests\Checkouts;

use App\Enums\EquipmentCondition;
use App\Enums\StationCapability;
use App\Http\Requests\Productions\SelectableProductionRule;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreQrCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->can('useQrCheckout', Reservation::class)
            && $user->can('create', Reservation::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;

        return [
            'production_id' => ['nullable', 'string', SelectableProductionRule::for($this->station())],
            'purpose' => ['required', 'string', 'max:4000'],
            'destination' => ['required', 'string', 'max:1000'],
            'ends_at' => ['required', 'date'],
            'responsible_user_id' => ['required', 'integer', Rule::exists('station_user', 'user_id')->where('station_id', $stationId)],
            'manifest_fingerprint' => ['required', 'string', 'size:64'],
            'items' => ['sometimes', 'array'],
            'items.*.equipment_item_id' => ['required', 'ulid', 'distinct', Rule::exists('equipment_items', 'id')->where('station_id', $stationId)],
            'items.*.condition' => ['required', Rule::enum(EquipmentCondition::class)],
            'items.*.condition_confirmed' => ['required', 'accepted'],
            'items.*.notes' => ['nullable', 'string', 'max:2000'],
            'items.*.damage_acknowledged' => ['sometimes', 'boolean'],
            ...EvidencePhotoRules::for(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'production_id' => 'production',
            'ends_at' => 'retour prévu',
            'responsible_user_id' => 'emprunteur responsable',
            'items.*.equipment_item_id' => 'matériel',
            'items.*.condition' => 'état constaté',
            'items.*.condition_confirmed' => 'confirmation de l’état',
            'items.*.notes' => 'note d’exception',
            'items.*.damage_acknowledged' => 'confirmation des dommages',
            'items.*.photos' => 'photos',
            'items.*.photos.*' => 'photo',
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $user = $this->user();
            $station = $this->station();

            if (! $user instanceof User || $station === null) {
                return;
            }

            if ($this->filled('ends_at')) {
                $endsAt = rescue(
                    fn (): Carbon => Carbon::parse($this->string('ends_at')->toString(), $station->timezone)->utc(),
                    report: false,
                );

                if ($endsAt?->lessThanOrEqualTo(now())) {
                    $validator->errors()->add('ends_at', 'La fin de la sortie doit être dans le futur.');
                }
            }

            if (! $user->canInStation($station, StationCapability::ManageReservations) && $this->integer('responsible_user_id') !== $user->id) {
                $validator->errors()->add('responsible_user_id', 'Les membres ne peuvent créer une sortie QR que pour eux-mêmes.');
            }

            if ($this->canCheckoutImmediately() && $this->array('items') === []) {
                $validator->errors()->add('items', 'Confirmez l’état de chaque élément disponible.');
            }
        }];
    }

    /**
     * Managers hand over at once; members only for themselves with both auto-approval and self-service.
     * Either way the actor needs the `reservations.approve` and `reservations.handoff` permissions.
     */
    public function canCheckoutImmediately(): bool
    {
        $user = $this->user();
        $station = $this->station();

        return $user instanceof User && $station !== null
            && $user->can(ReservationPolicy::APPROVE)
            && $user->can(ReservationPolicy::HANDOFF)
            && ($user->canInStation($station, StationCapability::ManageReservations)
                || ($this->integer('responsible_user_id') === $user->id
                    && $user->canAutoApproveFor($station)
                    && $user->canSelfServiceFor($station)));
    }

    /**
     * @return array{production_id: string|null, purpose: string, destination: string, ends_at: string, responsible_user_id: int, manifest_fingerprint: string, items: array<int, array{equipment_item_id: string, condition: string, condition_confirmed: bool, notes: string, damage_acknowledged: bool, photos: list<UploadedFile>}>}
     */
    public function payload(): array
    {
        $items = [];

        foreach ($this->array('items') as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'equipment_item_id' => (string) ($item['equipment_item_id'] ?? ''),
                'condition' => (string) ($item['condition'] ?? ''),
                'condition_confirmed' => filter_var($item['condition_confirmed'] ?? false, FILTER_VALIDATE_BOOL),
                'notes' => (string) ($item['notes'] ?? ''),
                'damage_acknowledged' => filter_var($item['damage_acknowledged'] ?? false, FILTER_VALIDATE_BOOL),
                'photos' => EvidencePhotoRules::uploadedPhotos($this->file("items.{$key}.photos", [])),
            ];
        }

        return [
            'production_id' => $this->filled('production_id') ? $this->string('production_id')->toString() : null,
            'purpose' => $this->string('purpose')->toString(),
            'destination' => $this->string('destination')->toString(),
            'ends_at' => $this->string('ends_at')->toString(),
            'responsible_user_id' => $this->integer('responsible_user_id'),
            'manifest_fingerprint' => $this->string('manifest_fingerprint')->toString(),
            'items' => $items,
        ];
    }

    private function station(): ?Station
    {
        $user = $this->user();

        return $user instanceof User ? $user->currentStation : null;
    }
}
