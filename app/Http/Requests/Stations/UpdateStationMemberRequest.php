<?php

namespace App\Http\Requests\Stations;

use App\Enums\MembershipRole;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStationMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $station = $user instanceof User ? $user->currentStation : null;
        $member = $this->route('user');

        abort_if($station !== null && $member instanceof User && ! $member->belongsToStation($station), 404);

        return $user instanceof User
            && $station !== null
            && $member instanceof User
            && $user->can('manageMember', [$station, $member]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', Rule::in(self::allowedRoles($this->user()))],
            'can_auto_approve' => ['required', 'boolean'],
            'can_self_service' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array{role: string, can_auto_approve: bool, can_self_service: bool}
     */
    public function payload(): array
    {
        return [
            'role' => $this->string('role')->toString(),
            'can_auto_approve' => $this->boolean('can_auto_approve'),
            'can_self_service' => $this->boolean('can_self_service'),
        ];
    }

    /**
     * Owners may grant every role; managers only the member role.
     *
     * @return list<string>
     */
    public static function allowedRoles(mixed $user): array
    {
        $station = $user instanceof User ? $user->currentStation : null;

        if ($user instanceof User && $station !== null && $user->ownsStation($station)) {
            return array_map(fn (MembershipRole $role): string => $role->value, MembershipRole::cases());
        }

        return [MembershipRole::Member->value];
    }
}
