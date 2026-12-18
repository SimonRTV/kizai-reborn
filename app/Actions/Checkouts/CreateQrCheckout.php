<?php

namespace App\Actions\Checkouts;

use App\Actions\ConditionReports\ConditionReportService;
use App\Actions\Reservations\SaveReservation;
use App\Enums\EquipmentCondition;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateQrCheckout
{
    public function __construct(
        private CheckoutCart $checkoutCart,
        private SaveReservation $saveReservation,
        private CheckoutReservation $checkoutReservation,
        private ConditionReportService $reports,
    ) {}

    /**
     * Create the reservation for a reviewed QR cart and, when the actor may, hand the equipment over immediately.
     *
     * The walk-up checkout may be linked to a production of the station, like any reservation.
     * Archived kits stay visible in the reviewed manifest (their items are unavailable) but are not submitted,
     * so a cart that still lists one can be checked out without a `kit_ids` error. An indivisible kit with an
     * unavailable member is not submitted either: it leaves whole or not at all. A van whose only unavailable
     * members are fitted items left at the depot (`left_out`) leaves without them.
     *
     * @param  array{station_id: int|null, equipment_item_ids: list<string>, kit_ids: list<string>}  $cart
     * @param  array{purpose: string, destination: string, ends_at: string, responsible_user_id: int, manifest_fingerprint: string, production_id?: string|null, items: array<int, array{equipment_item_id: string, condition: string, condition_confirmed: bool, notes: string, damage_acknowledged: bool, photos: array<int, UploadedFile>}>}  $data
     */
    public function handle(Station $station, User $actor, array $cart, array $data): Reservation
    {
        return DB::transaction(function () use ($station, $actor, $cart, $data): Reservation {
            $endsAt = Carbon::parse($data['ends_at'], $station->timezone)->utc();
            $initialSnapshot = $this->checkoutCart->snapshot($station, $cart, $endsAt);

            EquipmentItem::query()
                ->whereIn('id', $initialSnapshot['item_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $snapshot = $this->checkoutCart->snapshot($station, $cart, $endsAt);

            if (! hash_equals($snapshot['fingerprint'], $data['manifest_fingerprint'])) {
                throw ValidationException::withMessages([
                    'manifest' => 'Le contenu du kit ou la disponibilité du matériel a changé. Vérifiez le panier mis à jour et confirmez à nouveau.',
                ]);
            }

            $availableIds = collect($snapshot['available_item_ids'])->map(fn (mixed $id): string => (string) $id)->sort()->values();

            if ($availableIds->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Aucun matériel de ce panier n’est disponible pour la période sélectionnée.']);
            }

            $responsibleUser = $station->users()->findOrFail($data['responsible_user_id']);
            $startsAt = now();
            $canCheckoutImmediately = $actor->can(ReservationPolicy::APPROVE)
                && $actor->can(ReservationPolicy::HANDOFF)
                && ($actor->canInStation($station, StationCapability::ManageReservations)
                    || ($responsibleUser->is($actor)
                        && $actor->canAutoApproveFor($station)
                        && $actor->canSelfServiceFor($station)));
            $incompleteKitIds = $this->checkoutCart->incompleteIndivisibleKitIds($snapshot, $station);
            $activeKitIds = $station->kits()
                ->whereIn('id', $cart['kit_ids'])
                ->whereNull('archived_at')
                ->whereNotIn('id', $incompleteKitIds)
                ->pluck('id')
                ->map(fn (mixed $id): string => (string) $id)
                ->values()
                ->all();
            // A van's fitted item left at the depot is not excluded here: SaveReservation leaves it out of the booking,
            // or the handover records it as not issued, while the van leaves.
            $excludedIds = collect($snapshot['items'])
                ->reject(fn (array $item): bool => (bool) $item['available'] || (bool) $item['left_out'])
                ->filter(fn (array $item): bool => in_array($item['id'], $cart['equipment_item_ids'], true)
                    || in_array($item['source_kit']['id'] ?? null, $activeKitIds, true))
                ->pluck('id')
                ->map(fn (mixed $id): string => (string) $id)
                ->values()
                ->all();
            $localTimestamp = $startsAt->clone()->setTimezone($station->timezone)->format('Y-m-d H:i');
            $reservation = $this->saveReservation->handle($station, $actor, [
                'responsible_user_id' => $responsibleUser->id,
                'title' => Str::limit("Sortie QR · {$localTimestamp} · {$responsibleUser->name}", 160, ''),
                'purpose' => $data['purpose'],
                'destination' => $data['destination'],
                'handoff_mode' => $actor->canInStation($station, StationCapability::ManageReservations) || ! $responsibleUser->canSelfServiceFor($station)
                    ? 'manager'
                    : 'self_service',
                'starts_at' => $startsAt->clone()->setTimezone($station->timezone)->format('Y-m-d H:i:s'),
                'ends_at' => $endsAt->clone()->setTimezone($station->timezone)->format('Y-m-d H:i:s'),
                'equipment_item_ids' => $cart['equipment_item_ids'],
                'kit_ids' => $activeKitIds,
                'excluded_equipment_item_ids' => $excludedIds,
                'submit' => true,
                'production_id' => $data['production_id'] ?? null,
            ]);

            if (! $canCheckoutImmediately) {
                return $reservation;
            }

            if ($reservation->status !== ReservationStatus::Approved) {
                throw ValidationException::withMessages([
                    'reservation' => 'Cette sortie est désormais en conflit avec une autre réservation et n’a pas pu être remise immédiatement.',
                ]);
            }

            $inputByEquipmentId = collect($data['items'])->keyBy(fn (array $item): string => $item['equipment_item_id']);

            if ($availableIds->diff($inputByEquipmentId->keys()->map(fn (mixed $id): string => (string) $id))->isNotEmpty()
                || $inputByEquipmentId->keys()->map(fn (mixed $id): string => (string) $id)->diff($availableIds)->isNotEmpty()) {
                throw ValidationException::withMessages(['items' => 'Confirmez l’état de chaque élément disponible dans le panier vérifié.']);
            }

            $reservation->load('items.equipmentItem');
            $reservationItemsByEquipment = $reservation->items->keyBy('equipment_item_id');
            $checkoutItems = [];

            foreach ($availableIds as $equipmentId) {
                $reservationItem = $reservationItemsByEquipment->get($equipmentId);
                $input = $inputByEquipmentId->get($equipmentId);

                if ($reservationItem === null || $input === null || ! $input['condition_confirmed']) {
                    throw ValidationException::withMessages(["items.{$equipmentId}.condition_confirmed" => 'Confirmez l’état enregistré avant la sortie.']);
                }

                $reportedCondition = EquipmentCondition::from($input['condition']);
                $currentCondition = $reservationItem->equipmentItem->condition;
                $isException = $reportedCondition !== $currentCondition;

                if ($isException && blank($input['notes'])) {
                    throw ValidationException::withMessages(["items.{$equipmentId}.notes" => 'Décrivez toute exception concernant l’état avant la sortie.']);
                }

                if ($this->reports->needsPhoto($reportedCondition, $currentCondition) && $input['photos'] === []) {
                    throw ValidationException::withMessages(["items.{$equipmentId}.photos" => "Une preuve photo est obligatoire pour {$reservationItem->equipmentItem->asset_tag}."]);
                }

                if ($reportedCondition === EquipmentCondition::DamagedUsable && ! $input['damage_acknowledged']) {
                    throw ValidationException::withMessages(["items.{$equipmentId}.damage_acknowledged" => "Confirmez les dommages enregistrés avant de remettre {$reservationItem->equipmentItem->asset_tag}."]);
                }

                $checkoutItems[] = [
                    'reservation_item_id' => $reservationItem->id,
                    'condition' => $reportedCondition->value,
                    'notes' => filled($input['notes']) ? $input['notes'] : 'État confirmé lors de la sortie QR.',
                    'damage_acknowledged' => $input['damage_acknowledged'],
                    'photos' => $input['photos'],
                ];
            }

            Gate::forUser($actor)->authorize('checkout', $reservation);

            return $this->checkoutReservation->handle($reservation, $actor, ['items' => $checkoutItems]);
        }, attempts: 3);
    }
}
