<?php

namespace App\Http\Requests\Stations;

use App\Models\Location;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLocationRequest extends FormRequest
{
    /**
     * A location of another station is hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $location = $this->route('location');

        abort_unless($user instanceof User && $location instanceof Location && $location->station_id === $user->current_station_id, 404);

        return $user->can('update', $location);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $location = $this->route('location');

        return StoreLocationRequest::locationRules($this->user(), $location instanceof Location ? $location : null);
    }
}
