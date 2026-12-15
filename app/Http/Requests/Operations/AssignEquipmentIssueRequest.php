<?php

namespace App\Http\Requests\Operations;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Models\EquipmentIssue;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AssignEquipmentIssueRequest extends FormRequest
{
    /** @var list<int>|null */
    private ?array $assignableIds = null;

    /** @var list<int>|null */
    private ?array $currentAssigneeIds = null;

    /**
     * Issues of another station are hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $issue = $this->route('equipment_issue');

        abort_if($issue instanceof EquipmentIssue && $issue->station_id !== $this->user()?->current_station_id, 404);

        return $issue instanceof EquipmentIssue && ($this->user()?->can('resolve', $issue) ?? false);
    }

    /**
     * Assignees are active members of the issue's station who may view incidents; an empty list clears the assignment.
     * A current assignee who is no longer assignable (disabled, permission revoked) is not refused: the action drops them.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'assignee_ids' => ['present', 'array', 'max:20'],
            'assignee_ids.*' => [
                'integer',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! in_array((int) $value, $this->assignableIds(), true) && ! in_array((int) $value, $this->currentAssigneeIds(), true)) {
                        $fail('Seuls les membres actifs de la station autorisés à consulter les incidents peuvent être assignés.');
                    }
                },
            ],
        ];
    }

    /** @return list<int> */
    private function currentAssigneeIds(): array
    {
        $issue = $this->route('equipment_issue');

        return $this->currentAssigneeIds ??= $issue instanceof EquipmentIssue
            ? array_values($issue->assignees()->get(['users.id'])->map(fn (User $user): int => $user->id)->all())
            : [];
    }

    /**
     * Ids of the members that may be assigned, computed once per request.
     *
     * @return list<int>
     */
    private function assignableIds(): array
    {
        $issue = $this->route('equipment_issue');

        if (! $issue instanceof EquipmentIssue) {
            return [];
        }

        return $this->assignableIds ??= array_values(AssignEquipmentIssue::assignableMembers($issue->station)
            ->map(fn (User $member): int => $member->id)
            ->all());
    }

    /** @return list<int> */
    public function assigneeIds(): array
    {
        return array_values(array_map('intval', (array) $this->input('assignee_ids', [])));
    }
}
