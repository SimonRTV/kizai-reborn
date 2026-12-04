<?php

namespace App\Http\Controllers;

use App\Http\Requests\Stations\StoreLocationRequest;
use App\Http\Requests\Stations\UpdateLocationRequest;
use App\Models\Location;
use Illuminate\Http\RedirectResponse;

class LocationController extends Controller
{
    public function store(StoreLocationRequest $request): RedirectResponse
    {
        $this->currentStation($request)->locations()->create($request->validated());

        return $this->withSuccessToast(back(), 'Emplacement créé.');
    }

    public function update(UpdateLocationRequest $request, Location $location): RedirectResponse
    {
        abort_unless($location->station_id === $this->currentStation($request)->id, 404);
        $location->update($request->validated());

        return $this->withSuccessToast(back(), 'Emplacement mis à jour.');
    }
}
