<?php

namespace App\Http\Requests\Stations;

use App\Models\Station;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Station::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'self_return_requires_inspection' => ['sometimes', 'boolean'],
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
            'self_return_requires_inspection' => $this->boolean('self_return_requires_inspection', true),
        ];
    }
}
