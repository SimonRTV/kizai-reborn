<?php

namespace App\Http\Controllers;

use App\Actions\Stations\BuildStationSettingsSections;
use App\Http\Requests\Stations\StoreEquipmentCategoryRequest;
use App\Http\Requests\Stations\UpdateEquipmentCategoryRequest;
use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class EquipmentCategoryController extends Controller
{
    public function index(Request $request, BuildStationSettingsSections $sections): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('manageMembers', $station);
        Gate::authorize('create', EquipmentCategory::class);

        /** @var User $actor */
        $actor = $request->user();

        return Inertia::render('stations/Categories', [
            'station' => $station->only(['id', 'name']),
            'sections' => $sections->handle($actor),
            'categories' => $station->equipmentCategories()->withCount('equipmentItems')->orderBy('name')->get()
                ->map(fn (EquipmentCategory $category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'color' => $category->color,
                    'is_active' => $category->is_active,
                    'items_count' => (int) $category->getAttribute('equipment_items_count'),
                ])
                ->values(),
            'canViewEquipment' => $actor->can('viewAny', EquipmentItem::class),
        ]);
    }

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
