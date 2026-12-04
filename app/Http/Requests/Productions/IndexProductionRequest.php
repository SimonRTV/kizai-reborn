<?php

namespace App\Http\Requests\Productions;

use App\Models\Production;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Production list filters. Unknown values fall back to their defaults instead of failing.
 */
class IndexProductionRequest extends FormRequest
{
    /** @var list<string> */
    public const PERIODS = ['open', 'upcoming', 'current', 'finished', 'archived'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Production::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'period' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['search' => 'recherche'];
    }

    /**
     * Normalized filters: `open` (upcoming and running, the default), `upcoming`, `current`, `finished` or `archived`.
     *
     * @return array{period: 'open'|'upcoming'|'current'|'finished'|'archived', search: string|null}
     */
    public function filters(): array
    {
        $period = $this->string('period')->toString();
        $search = $this->string('search')->trim()->toString();

        return [
            'period' => in_array($period, self::PERIODS, true) ? $period : 'open',
            'search' => $search !== '' ? $search : null,
        ];
    }
}
