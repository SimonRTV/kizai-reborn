<?php

namespace App\Http\Controllers;

use App\Http\Requests\Stations\StoreEquipmentCategoryRequest;
use App\Http\Requests\Stations\UpdateEquipmentCategoryRequest;
use App\Models\EquipmentCategory;
use Illuminate\Http\RedirectResponse;

class EquipmentCategoryController extends Controller
{
    public function store(StoreEquipmentCategoryRequest $request): RedirectResponse
    {
        $this->currentStation($request)->equipmentCategories()->create($request->validated());

        return $this->withSuccessToast(back(), 'Catégorie créée.');
    }

    public function update(UpdateEquipmentCategoryRequest $request, EquipmentCategory $equipmentCategory): RedirectResponse
    {
        abort_unless($equipmentCategory->station_id === $this->currentStation($request)->id, 404);
        $equipmentCategory->update($request->validated());

        return $this->withSuccessToast(back(), 'Catégorie mise à jour.');
    }
}
