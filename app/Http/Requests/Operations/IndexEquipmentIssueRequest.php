<?php

namespace App\Http\Requests\Operations;

use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Models\EquipmentIssue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexEquipmentIssueRequest extends FormRequest
{
    public const ALL = 'all';

    /**
     * Managers open the whole queue; other members with the view permission only their assigned incidents.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->can('viewAny', EquipmentIssue::class) || $user->can('viewAssigned', EquipmentIssue::class));
    }

    /**
     * Whether the user sees the whole queue of the station (and may act on it).
     */
    public function seesWholeQueue(): bool
    {
        return $this->user()?->can('viewAny', EquipmentIssue::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in([...array_column(EquipmentIssueStatus::cases(), 'value'), self::ALL])],
            'type' => ['nullable', 'string', Rule::in([...array_column(EquipmentIssueType::cases(), 'value'), self::ALL])],
            'assigned' => ['nullable', 'string', Rule::in(['me'])],
        ];
    }

    /**
     * The status filter: open (default), resolved or all.
     */
    public function status(): string
    {
        return $this->filled('status') ? $this->string('status')->toString() : EquipmentIssueStatus::Open->value;
    }

    /**
     * The type filter (damage, missing, maintenance, preventive), or null for every type.
     */
    public function type(): ?string
    {
        $type = $this->string('type')->toString();

        return $type === '' || $type === self::ALL ? null : $type;
    }

    /**
     * Whether only the issues assigned to the current user are listed: always for members who do not see the whole queue.
     */
    public function onlyAssignedToMe(): bool
    {
        return $this->input('assigned') === 'me' || ! $this->seesWholeQueue();
    }
}
