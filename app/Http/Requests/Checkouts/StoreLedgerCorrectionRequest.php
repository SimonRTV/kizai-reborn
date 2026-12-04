<?php

namespace App\Http\Requests\Checkouts;

use App\Enums\LedgerEventType;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreLedgerCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $entry = $this->route('ledger_entry');
        $user = $this->user();

        abort_unless($entry instanceof LedgerEntry && $user instanceof User, 404);
        abort_if($entry->station_id !== $user->current_station_id, 404);

        return $user->can('correct', $entry);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:4000']];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $entry = $this->route('ledger_entry');

            if ($entry instanceof LedgerEntry && $entry->event_type === LedgerEventType::Correction) {
                $validator->errors()->add('reason', 'Une correction du registre ne peut pas être corrigée à son tour.');
            }
        }];
    }
}
