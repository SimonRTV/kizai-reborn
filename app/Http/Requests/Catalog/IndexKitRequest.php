<?php

namespace App\Http\Requests\Catalog;

use App\Models\Kit;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Kit list filters: a free-text search over the kits of the active station and their members, and the archived kits.
 */
class IndexKitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Kit::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'archived' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'search' => 'recherche',
            'archived' => 'filtre des kits archivés',
        ];
    }

    /**
     * Normalized filters, echoed back to the page as strings.
     *
     * @return array{search: string|null, archived: bool}
     */
    public function filters(): array
    {
        $search = $this->string('search')->trim()->toString();

        return [
            'search' => $search !== '' ? $search : null,
            'archived' => $this->boolean('archived'),
        ];
    }
}
