<?php

namespace App\Http\Requests\Checkouts;

use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AddToCartRequest extends FormRequest
{
    /**
     * Assets of a station the user does not belong to are hidden (404) before the checkout permission (403).
     */
    public function authorize(): bool
    {
        $user = $this->user();

        abort_unless($user instanceof User && $user->belongsToStation($this->assetStation()), 404);

        return $user->can('useQrCheckout', Reservation::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'replace_station' => ['sometimes', 'boolean'],
            'continue_browsing' => ['sometimes', 'boolean'],
            'scanned' => ['sometimes', 'boolean'],
        ];
    }

    public function assetStation(): Station
    {
        $asset = $this->route('equipment_item') ?? $this->route('kit');

        abort_unless($asset instanceof EquipmentItem || $asset instanceof Kit, 404);

        return $asset->station;
    }

    public function confirmsStationReplacement(): bool
    {
        return $this->boolean('replace_station');
    }
}
