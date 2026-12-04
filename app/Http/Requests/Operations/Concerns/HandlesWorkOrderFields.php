<?php

namespace App\Http\Requests\Operations\Concerns;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The vendor and cost fields shared by the work-order requests (details, resolution, completion).
 *
 * The cost is typed in the station currency ("120.50" or "120,50") and stored in cents.
 */
trait HandlesWorkOrderFields
{
    /**
     * Accept a decimal comma and surrounding spaces in the cost.
     */
    protected function prepareForValidation(): void
    {
        $cost = $this->input('cost');

        if (is_string($cost)) {
            $this->merge(['cost' => str_replace([' ', "\u{00A0}", "\u{202F}", '’', "'", ','], ['', '', '', '', '', '.'], trim($cost))]);
        }
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    protected function workOrderRules(): array
    {
        return [
            'vendor' => ['nullable', 'string', 'max:160'],
            'cost' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999'],
        ];
    }

    /** @return array<string, string> */
    protected function workOrderAttributes(): array
    {
        return [
            'vendor' => 'prestataire',
            'cost' => 'coût',
            'expected_back_on' => 'retour prévu',
            'scheduled_for' => 'date prévue',
        ];
    }

    /**
     * The repairer or workshop, when given.
     */
    public function vendor(): ?string
    {
        return $this->filled('vendor') ? $this->string('vendor')->trim()->toString() : null;
    }

    /**
     * The cost in cents of the station currency, when given.
     */
    public function costCents(): ?int
    {
        return $this->filled('cost') ? (int) round(((float) $this->input('cost')) * 100) : null;
    }
}
