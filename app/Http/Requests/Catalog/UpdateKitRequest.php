<?php

namespace App\Http\Requests\Catalog;

class UpdateKitRequest extends StoreKitRequest
{
    public function authorize(): bool
    {
        $kit = $this->currentKit();

        abort_if($kit !== null && $kit->station_id !== $this->user()?->current_station_id, 404);

        return $kit !== null && ($this->user()?->can('update', $kit) ?? false);
    }
}
