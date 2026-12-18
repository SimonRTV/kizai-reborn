<?php

namespace App\Http\Requests\Stations;

use App\Models\Station;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignStationManagerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('administer', Station::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('disabled_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.required' => 'Choisissez le compte à nommer responsable.',
            'user_id.integer' => 'Choisissez le compte à nommer responsable.',
            'user_id.exists' => 'Choisissez un compte actif.',
        ];
    }

    public function manager(): User
    {
        return User::query()->findOrFail($this->integer('user_id'));
    }
}
