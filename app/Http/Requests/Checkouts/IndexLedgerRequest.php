<?php

namespace App\Http\Requests\Checkouts;

use App\Enums\LedgerEventType;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexLedgerRequest extends FormRequest
{
    /**
     * Invalid filters redirect to the unfiltered timeline (never back to the same invalid URL).
     *
     * @var string
     */
    protected $redirectRoute = 'ledger.index';

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can('viewAny', LedgerEntry::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'event_type' => ['nullable', Rule::enum(LedgerEventType::class)],
            'search' => ['nullable', 'string', 'max:160'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'event_type' => 'type d’événement',
            'from' => 'date de début',
            'to' => 'date de fin',
        ];
    }

    /**
     * @return array{event_type?: string, search?: string, from?: string, to?: string}
     */
    public function filters(): array
    {
        /** @var array{event_type?: string, search?: string, from?: string, to?: string} $filters */
        $filters = collect($this->validated())
            ->only(['event_type', 'search', 'from', 'to'])
            ->filter(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->all();

        return $filters;
    }
}
