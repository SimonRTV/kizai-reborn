<?php

namespace App\Http\Requests\Checkouts;

use App\Models\Reservation;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CheckoutLookupRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->can('useQrCheckout', Reservation::class)
            && $user->can('create', Reservation::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['search' => ['required', 'string', 'max:160']];
    }
}
