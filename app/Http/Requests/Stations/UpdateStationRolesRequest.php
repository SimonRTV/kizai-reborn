<?php

namespace App\Http\Requests\Stations;

use App\Actions\Stations\UpdateStationRoleCapabilities;
use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateStationRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $station = $user instanceof User ? $user->currentStation : null;

        return $user instanceof User && $station !== null && $user->can('manageRoles', $station);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = ['capabilities' => ['required', 'array:'.implode(',', $this->configurableRoles())]];

        foreach ($this->configurableRoles() as $role) {
            $rules["capabilities.{$role}"] = ['present', 'array'];
            $rules["capabilities.{$role}.*"] = ['string', 'distinct', Rule::enum(StationCapability::class)];
        }

        return $rules;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($this->payload() as $role => $granted) {
                foreach ($granted as $value) {
                    $capability = StationCapability::from($value);

                    foreach ($capability->requires() as $required) {
                        if (! in_array($required->value, $granted, true)) {
                            $validator->errors()->add(
                                "capabilities.{$role}",
                                "« {$capability->label()} » nécessite « {$required->label()} » pour le rôle {$this->roleLabel($role)}.",
                            );
                        }
                    }
                }
            }
        }];
    }

    /**
     * @return array<string, list<string>>
     */
    public function payload(): array
    {
        $payload = [];

        foreach ($this->configurableRoles() as $role) {
            $payload[$role] = array_values(array_map(strval(...), $this->array("capabilities.{$role}")));
        }

        return $payload;
    }

    /**
     * @return list<string>
     */
    private function configurableRoles(): array
    {
        return array_map(fn (MembershipRole $role): string => $role->value, UpdateStationRoleCapabilities::CONFIGURABLE_ROLES);
    }

    private function roleLabel(string $role): string
    {
        return MembershipRole::from($role)->label();
    }
}
