<?php

namespace App\Http\Controllers;

use App\Actions\Reservations\ReservationAvailabilityService;
use App\Http\Requests\Reservations\ReservationAvailabilityRequest;
use Illuminate\Http\JsonResponse;

class ReservationAvailabilityController extends Controller
{
    /**
     * Equipment and complete kits free for the requested period, plus unavailable selections.
     */
    public function __invoke(ReservationAvailabilityRequest $request, ReservationAvailabilityService $availability): JsonResponse
    {
        return response()->json($availability->search($this->currentStation($request), $request->payload(), $request->user()));
    }
}
