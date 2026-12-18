<?php

namespace App\Http\Controllers;

use App\Actions\Reservations\BuildPlanningTimeline;
use App\Enums\StationCapability;
use App\Http\Requests\Reservations\IndexPlanningRequest;
use App\Models\Reservation;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

class PlanningController extends Controller
{
    /**
     * Station-wide planning by resource (read-only for every member; bars of other people's bookings are anonymised).
     */
    public function index(IndexPlanningRequest $request, BuildPlanningTimeline $timeline): Response
    {
        $station = $this->currentStation($request);
        /** @var User $user */
        $user = $request->user();
        $groups = $timeline->groupsFor($user);
        $filters = $request->filters($station, $user, $groups);
        $planning = $timeline->handle($station, $user, $filters);
        $planning['rows']->withQueryString();

        return Inertia::render('planning/Index', [
            ...$planning,
            'timezone' => $station->timezone,
            'filters' => $filters,
            'groups' => $groups,
            'categories' => $station->equipmentCategories()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'locations' => $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'canManage' => $user->canInStation($station, StationCapability::OperateDesk),
            'canCreate' => $user->can('create', Reservation::class),
        ]);
    }
}
