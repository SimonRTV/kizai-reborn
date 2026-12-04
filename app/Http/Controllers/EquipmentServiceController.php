<?php

namespace App\Http\Controllers;

use App\Actions\Equipment\ReturnEquipmentToService;
use App\Http\Requests\Operations\ReturnEquipmentToServiceRequest;
use App\Models\EquipmentItem;
use Illuminate\Http\RedirectResponse;

class EquipmentServiceController extends Controller
{
    /**
     * Put equipment in maintenance or missing back into service, from the issue queue or the equipment page.
     */
    public function __invoke(
        ReturnEquipmentToServiceRequest $request,
        EquipmentItem $equipmentItem,
        ReturnEquipmentToService $returnToService,
    ): RedirectResponse {
        $returnToService->handle($equipmentItem, $request->user(), $request->payload());

        return $this->withSuccessToast(
            back(fallback: route('equipment.show', $equipmentItem)),
            'Matériel remis en service.',
        );
    }
}
