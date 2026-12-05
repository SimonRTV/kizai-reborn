<?php

namespace App\Actions\Checkouts;

use App\Enums\ReservationItemStatus;
use App\Models\Kit;
use App\Models\Reservation;
use App\Models\ReservationItem;
use Illuminate\Validation\ValidationException;

/**
 * An indivisible kit (the fitted loadout of a van, a flight case) moves whole: once one of its lines is part of
 * a handover, a return report or a return acceptance, every other line of the kit waiting for that same step must
 * be recorded in it too. Each line keeps its own condition, so a member that cannot leave is declared unusable or
 * missing at the handover, and a fitted item that did not come back is reported missing inside the return.
 * A van's fitted line that cannot leave at the handover (VehicleLoadoutAvailability) is passed along with the
 * submitted lines by CheckoutReservation, which records it as not issued; the return and its acceptance only
 * concern the lines actually issued.
 */
class EnsureIndivisibleKitsMoveWhole
{
    public const HANDOVER = 'handover';

    public const RETURN = 'return';

    public const ACCEPTANCE = 'acceptance';

    /**
     * Line status each step works on.
     *
     * @var array<string, ReservationItemStatus>
     */
    private const LINE_STATUS = [
        self::HANDOVER => ReservationItemStatus::Reserved,
        self::RETURN => ReservationItemStatus::Issued,
        self::ACCEPTANCE => ReservationItemStatus::ReturnReported,
    ];

    /**
     * @param  Reservation  $reservation  With its `items.equipmentItem` loaded.
     * @param  array<int, int>  $submittedLineIds
     * @param  self::HANDOVER|self::RETURN|self::ACCEPTANCE  $step
     *
     * @throws ValidationException on `items`, naming the van or the kit and the lines left out
     */
    public function handle(Reservation $reservation, array $submittedLineIds, string $step): void
    {
        $status = self::LINE_STATUS[$step];
        $pendingKitLines = $reservation->items->filter(fn (ReservationItem $line): bool => $line->status === $status
            && $line->source_kit_id !== null);
        $movingKitIds = $pendingKitLines
            ->filter(fn (ReservationItem $line): bool => in_array($line->id, $submittedLineIds, true))
            ->pluck('source_kit_id')
            ->unique()
            ->values();

        if ($movingKitIds->isEmpty()) {
            return;
        }

        $indivisibleKits = Kit::query()
            ->whereIn('id', $movingKitIds)
            ->where('is_indivisible', true)
            ->with('vehicle:id,kit_id,plate')
            ->orderBy('name')
            ->get(['id', 'name']);

        foreach ($indivisibleKits as $kit) {
            $leftOut = $pendingKitLines
                ->filter(fn (ReservationItem $line): bool => $line->source_kit_id === $kit->id && ! in_array($line->id, $submittedLineIds, true))
                ->map(fn (ReservationItem $line): string => $line->equipmentItem->asset_tag)
                ->sort()
                ->values();

            if ($leftOut->isNotEmpty()) {
                throw ValidationException::withMessages(['items' => $this->message($kit, $step, $leftOut->implode(', '))]);
            }
        }
    }

    private function message(Kit $kit, string $step, string $leftOut): string
    {
        $plate = $kit->vehicle?->plate;

        return match ($step) {
            self::HANDOVER => ($plate !== null
                ? "La dotation du véhicule {$plate} se remet en entier"
                : "Le kit indivisible « {$kit->name} » se remet en entier")
                ." : enregistrez aussi l’état de {$leftOut} (déclarez inutilisable ou manquant ce qui ne part pas).",
            self::RETURN => ($plate !== null
                ? "La dotation du véhicule {$plate} se retourne en entier"
                : "Le kit indivisible « {$kit->name} » se retourne en entier")
                ." : enregistrez aussi l’état de {$leftOut} (déclarez manquant ce qui n’est pas revenu).",
            default => ($plate !== null
                ? "Le retour de la dotation du véhicule {$plate} s’inspecte en entier"
                : "Le retour du kit indivisible « {$kit->name} » s’inspecte en entier")
                ." : enregistrez aussi l’état de {$leftOut} (confirmez manquant ce qui n’est pas revenu).",
        };
    }
}
