<?php

namespace App\Http\Requests\Stations;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $station = $user instanceof User ? $user->currentStation : null;

        return $user instanceof User && $station !== null && $user->can('update', $station);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'self_return_requires_inspection' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array{name: string, timezone: string, self_return_requires_inspection: bool}
     */
    public function payload(): array
    {
        return [
            'name' => $this->string('name')->trim()->toString(),
            'timezone' => $this->string('timezone')->toString(),
            'self_return_requires_inspection' => $this->boolean('self_return_requires_inspection'),
        ];
    }
}
