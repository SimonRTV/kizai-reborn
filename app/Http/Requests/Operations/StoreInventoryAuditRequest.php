<?php

namespace App\Http\Requests\Operations;

use App\Models\InventoryAudit;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInventoryAuditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', InventoryAudit::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;

        return [
            'name' => ['required', 'string', 'max:160'],
            'location_id' => ['required', 'integer', Rule::exists('locations', 'id')->where(fn (Builder $query) => $query
                ->where('station_id', $stationId)
                ->where('is_active', true))],
        ];
    }

    /** @return array{name: string, location_id: int} */
    public function payload(): array
    {
        return [
            'name' => $this->string('name')->toString(),
            'location_id' => $this->integer('location_id'),
        ];
    }
}
