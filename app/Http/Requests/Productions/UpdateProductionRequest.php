<?php

namespace App\Http\Requests\Productions;

use App\Models\Production;

class UpdateProductionRequest extends StoreProductionRequest
{
    /**
     * A production of another station is hidden (404) before the update permission (403).
     */
    public function authorize(): bool
    {
        $production = $this->route('production');

        abort_if($production instanceof Production && $production->station_id !== $this->user()?->current_station_id, 404);

        return $production instanceof Production && ($this->user()?->can('update', $production) ?? false);
    }
}
