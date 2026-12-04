<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexNotificationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(['all', 'unread', 'read'])],
            'category' => ['nullable', Rule::in(array_keys(config('notifications.categories', [])))],
            'station' => ['nullable', 'integer', Rule::in($this->stationIds())],
        ];
    }

    /**
     * The ids of the stations the user can filter the inbox by (their non-archived memberships).
     *
     * @return list<int>
     */
    private function stationIds(): array
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return [];
        }

        return array_values($user->stations()->whereNull('stations.archived_at')->pluck('stations.id')->map(fn (mixed $id): int => (int) $id)->all());
    }
}
