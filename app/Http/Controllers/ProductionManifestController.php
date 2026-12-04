<?php

namespace App\Http\Controllers;

use App\Actions\Productions\ExportProductionManifestCsv;
use App\Actions\Productions\ProductionManifest;
use App\Models\EquipmentItem;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV equipment manifests (serial numbers, and values for those who may see the catalog's financial fields)
 * for insurance and ATA carnets. Drafts are left out of a production's manifest.
 */
class ProductionManifestController extends Controller
{
    /**
     * The manifest of a production, limited to the reservations the user may see.
     */
    public function production(Request $request, Production $production, ProductionManifest $manifest, ExportProductionManifestCsv $export): StreamedResponse
    {
        $station = $this->currentStation($request);
        abort_unless($production->station_id === $station->id, 404);
        Gate::authorize('view', $production);
        /** @var User $user */
        $user = $request->user();
        $production->setRelation('station', $station);

        $reservations = $manifest->submitted($manifest->visibleReservations($production, $user)
            ->with('items.equipmentItem.category:id,name')
            ->get());

        return $export->handle(
            $reservations,
            $this->filename($production->code ?? $production->name, $production->id),
            $user->can('viewFinancials', EquipmentItem::class),
            $station->currency,
        );
    }

    /**
     * The manifest of a single reservation.
     */
    public function reservation(Request $request, Reservation $reservation, ExportProductionManifestCsv $export): StreamedResponse
    {
        $station = $this->currentStation($request);
        abort_unless($reservation->station_id === $station->id, 404);
        Gate::authorize('view', $reservation);
        /** @var User $user */
        $user = $request->user();
        $reservation->load('items.equipmentItem.category:id,name');

        return $export->handle(
            new Collection([$reservation]),
            $this->filename($reservation->title, $reservation->id),
            $user->can('viewFinancials', EquipmentItem::class),
            $station->currency,
        );
    }

    /**
     * « manifeste-match-12.csv »; names without any Latin letter or digit fall back to the record id.
     */
    private function filename(string $label, string $fallback): string
    {
        $slug = Str::slug($label);

        return 'manifeste-'.($slug !== '' ? $slug : Str::lower($fallback)).'.csv';
    }
}
