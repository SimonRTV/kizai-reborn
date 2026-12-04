<?php

namespace App\Http\Requests\Stations;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStationInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $station = $user instanceof User ? $user->currentStation : null;

        return $user instanceof User && $station !== null && $user->can('manageMembers', $station);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(UpdateStationMemberRequest::allowedRoles($this->user()))],
            'can_auto_approve' => ['sometimes', 'boolean'],
            'can_self_service' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array{email: string, role: string, can_auto_approve: bool, can_self_service: bool}
     */
    public function payload(): array
    {
        return [
            'email' => $this->string('email')->trim()->toString(),
            'role' => $this->string('role')->toString(),
            'can_auto_approve' => $this->boolean('can_auto_approve'),
            'can_self_service' => $this->boolean('can_self_service'),
        ];
    }
}
