<?php

namespace App\Http\Requests\Operations;

use App\Models\EquipmentIssue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexMaintenanceRequest extends FormRequest
{
    public const TABS = ['todo', 'in_progress', 'plans', 'history'];

    /**
     * History periods: number of months back, or null for everything.
     *
     * @var array<string, int|null>
     */
    public const PERIODS = ['3m' => 3, '12m' => 12, 'all' => null];

    public const DEFAULT_PERIOD = '12m';

    /**
     * The maintenance page is for the people who follow the issues of the station (its managers).
     */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', EquipmentIssue::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'tab' => ['nullable', 'string', Rule::in(self::TABS)],
            'period' => ['nullable', 'string', Rule::in(array_keys(self::PERIODS))],
        ];
    }

    /**
     * The tab to open first.
     */
    public function tab(): string
    {
        return $this->filled('tab') ? $this->string('tab')->toString() : self::TABS[0];
    }

    /**
     * The period of the history tab (3m, 12m or all).
     */
    public function period(): string
    {
        return $this->filled('period') ? $this->string('period')->toString() : self::DEFAULT_PERIOD;
    }
}
