<?php

namespace App\Actions\Reservations;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Actions\Productions\SelectableProductions;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\ReservationPolicy;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create or update a reservation (draft or submitted request).
 *
 * Kit selections are expanded to their current members and snapshotted on the reservation lines.
 * Equipment that cannot be booked for the period (retired, missing, or in maintenance without being
 * expected back before the start) is refused with a per-item message, also when it comes from a kit.
 * Editing keeps the lines whose equipment is unchanged, so packing progress survives.
 * Submitted reservations are auto-approved for trusted actors holding `reservations.approve`
 * (conflicts leave them requested), otherwise station managers are asked to approve them.
 * A reservation may be linked to a production of the station (neither archived nor cancelled); the link
 * is recorded in the ledger payload (`production_id`, `production_name`). An edited reservation keeps a
 * production archived or cancelled since, but a draft linked to one cannot be submitted.
 *
 * Members of an indivisible kit (a van's fitted loadout, a flight-cased kit) only come through their kit:
 * picked on their own, or left out of their kit, they are refused. A van's loadout is the one exception: its
 * fitted items blocked for the period (VehicleLoadoutAvailability) are left out of the booking instead of refusing
 * it, and recorded in the ledger payload (`left_out_fitted_items`). The van's kit lines are derived again at each
 * save, so a left-out item available again comes back, and a booked one blocked since is dropped.
 * A reservation may say which van the equipment travels in (`vehicle_id`, a van of the station in service); booking a van's loadout kit sets it
 * when no other van was chosen. The van is recorded in the ledger payload (`vehicle_id`).
 *
 * @phpstan-import-type LeftOutFittedItem from VehicleLoadoutAvailability
 */
class SaveReservation
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ApproveReservation $approve,
        private ReservationAvailabilityService $availability,
        private ReservationConflictService $conflicts,
        private ImportantEventNotifier $notifier,
        private SelectableProductions $productions,
        private IndivisibleKitMembership $memberships,
        private VehicleLoadoutAvailability $loadouts,
    ) {}

    /**
     * @param  array{responsible_user_id: int, title: string, purpose: string, destination: string, handoff_mode: string, starts_at: string, ends_at: string, equipment_item_ids?: array<int, string>, kit_ids?: array<int, string>, excluded_equipment_item_ids?: array<int, string>, submit?: bool, conflict_override_reason?: string|null, production_id?: string|null, vehicle_id?: string|null}  $data  Without the `production_id` (or `vehicle_id`) key the production (or van) of an edited reservation is left untouched, unless a van's loadout is booked.
     */
    public function handle(Station $station, User $actor, array $data, ?Reservation $reservation = null): Reservation
    {
        return DB::transaction(function () use ($station, $actor, $data, $reservation): Reservation {
            $submit = (bool) ($data['submit'] ?? true);

            if ($reservation !== null) {
                $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

                if (! in_array($reservation->status, [
                    ReservationStatus::Draft,
                    ReservationStatus::Requested,
                    ReservationStatus::Approved,
                ], true)) {
                    throw ValidationException::withMessages(['reservation' => 'Cette réservation ne peut plus être modifiée.']);
                }

                if ($reservation->items()->where('status', '!=', ReservationItemStatus::Reserved)->exists()
                    || $reservation->conditionReports()->exists()) {
                    throw ValidationException::withMessages(['reservation' => 'Une partie du matériel a déjà été traitée lors de la remise : cette réservation ne peut plus être modifiée.']);
                }

                if (! $submit && $reservation->status !== ReservationStatus::Draft) {
                    throw ValidationException::withMessages(['reservation' => 'Seules les réservations en brouillon peuvent être enregistrées sans être soumises.']);
                }
            }

            $equipment = $this->equipmentSelection($station, $data, $reservation);
            $startsAt = Carbon::parse($data['starts_at'], $station->timezone)->utc();
            $endsAt = Carbon::parse($data['ends_at'], $station->timezone)->utc();
            $leftOutFittedItems = $this->leftOutFittedItems($station, $equipment, $startsAt, $endsAt, $reservation?->id);
            $equipment = array_diff_key($equipment, array_flip(array_column($leftOutFittedItems, 'equipment_item_id')));
            $equipmentIds = array_map(strval(...), array_keys($equipment));

            if ($equipmentIds === []) {
                throw ValidationException::withMessages(['equipment_item_ids' => 'Sélectionnez au moins un matériel ou un kit.']);
            }

            $this->ensureEquipmentIsBookable($station, $equipment, $startsAt);

            $before = $reservation?->only(['title', 'starts_at', 'ends_at', 'destination', 'status']) ?? [];
            $previousProductionId = $reservation?->production_id;
            $submitsDraft = $submit && ($reservation === null || $reservation->status === ReservationStatus::Draft);
            $previousVehicleId = $reservation?->vehicle_id;
            $vehicleId = $this->vehicleId(
                $station,
                $equipment,
                array_key_exists('vehicle_id', $data) ? $data['vehicle_id'] : $previousVehicleId,
                $previousVehicleId,
            );
            $previousStatus = $reservation?->status;
            $previousOverrideReason = $reservation?->conflict_override_reason;
            $previouslyOverriddenIds = $reservation !== null && filled($previousOverrideReason)
                ? $this->conflicts->overriddenReservationIds($reservation)->all()
                : [];
            $created = $reservation === null;

            $attributes = [
                'responsible_user_id' => $data['responsible_user_id'],
                'title' => $data['title'],
                'purpose' => $data['purpose'],
                'destination' => $data['destination'],
                'handoff_mode' => $data['handoff_mode'],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                ...(array_key_exists('production_id', $data) || ($submitsDraft && $previousProductionId !== null)
                    ? ['production_id' => $this->productionId(
                        $station,
                        array_key_exists('production_id', $data) ? $data['production_id'] : $previousProductionId,
                        $previousProductionId,
                        keepCurrent: ! $submitsDraft,
                    )]
                    : []),
                'vehicle_id' => $vehicleId,
            ];

            if ($reservation === null) {
                $reservation = $station->reservations()->create([
                    ...$attributes,
                    'requested_by_id' => $actor->id,
                    'status' => ReservationStatus::Draft,
                ]);
            } else {
                $reservation->update($attributes);
            }

            $this->syncLines($reservation, $equipment);

            if ($submit) {
                $reservation->update([
                    'status' => ReservationStatus::Requested,
                    'approved_by_id' => null,
                    'approved_at' => null,
                    'conflict_override_reason' => null,
                ]);
            }

            $reservation->refresh();
            $recordSavedReservation = function (Reservation $savedReservation) use ($station, $actor, $created, $equipmentIds, $before, $previousProductionId, $previousVehicleId, $leftOutFittedItems): void {
                $this->ledger->handle(
                    $station,
                    $actor,
                    $created ? LedgerEventType::ReservationCreated : LedgerEventType::ReservationUpdated,
                    ($created ? 'Réservation créée : ' : 'Réservation mise à jour : ').$savedReservation->title,
                    $this->ledgerItems($equipmentIds),
                    ['reservation_id' => $savedReservation->id, 'payload' => [
                        'before' => $before,
                        'after' => $savedReservation->only(['title', 'starts_at', 'ends_at', 'destination', 'status']),
                        ...$this->productionPayload($savedReservation, $previousProductionId),
                        ...($savedReservation->vehicle_id !== null || $previousVehicleId !== null
                            ? ['vehicle_id' => $savedReservation->vehicle_id]
                            : []),
                        ...($leftOutFittedItems !== [] ? [VehicleLoadoutAvailability::PAYLOAD_KEY => $leftOutFittedItems] : []),
                    ]],
                );
            };

            if ($submit && $actor->can(ReservationPolicy::APPROVE) && $actor->canAutoApproveFor($station)) {
                $overrideReason = $actor->canInStation($station, StationCapability::ManageReservations)
                    ? ($data['conflict_override_reason'] ?? null)
                    : null;
                $reasonIsCarriedOver = filled($overrideReason)
                    && filled($previousOverrideReason)
                    && trim((string) $overrideReason) === trim((string) $previousOverrideReason);
                $reservation = $this->approve->handle(
                    $reservation,
                    $actor,
                    $overrideReason,
                    leaveRequestedOnConflict: true,
                    beforeApprovalLedger: $recordSavedReservation,
                    overrideCoversOnly: $reasonIsCarriedOver ? $previouslyOverriddenIds : null,
                );
            } else {
                $recordSavedReservation($reservation);
            }

            if ($submit
                && $reservation->status === ReservationStatus::Requested
                && ($created || $previousStatus !== ReservationStatus::Requested)) {
                $this->notifier->reservationNeedsApproval($reservation, $actor, $this->loadouts->note($this->loadouts->forReservation($reservation)));
            }

            return $reservation->fresh(['items.equipmentItem.category', 'responsibleUser']) ?? $reservation;
        });
    }

    /**
     * The production to link: it must belong to the station and be neither archived nor cancelled,
     * unless the reservation is already linked to it and stays as it is (a draft saved again, or an edited
     * request). Submitting a draft needs an available production, so nothing new is planned for a production
     * that was archived or cancelled meanwhile. The production row is locked so archiving cannot race the booking.
     */
    private function productionId(Station $station, ?string $productionId, ?string $currentProductionId, bool $keepCurrent): ?string
    {
        if ($productionId === null || $productionId === '') {
            return null;
        }

        $production = $this->productions->query($station, $keepCurrent ? $currentProductionId : null)
            ->whereKey($productionId)
            ->lockForUpdate()
            ->first();

        if ($production === null) {
            throw ValidationException::withMessages(['production_id' => $productionId === $currentProductionId
                ? 'Cette production est archivée ou annulée : retirez-la de la réservation avant de la soumettre.'
                : 'Cette production n’est pas disponible dans cette station.']);
        }

        return $production->id;
    }

    /**
     * The van the equipment travels in: the chosen one (a van of the station in service, or the van already
     * linked), else the van whose loadout kit is booked. An empty choice keeps a booked van's link.
     *
     * @param  array<string, array{id: string, name: string, indivisible: bool}|null>  $equipment
     */
    private function vehicleId(Station $station, array $equipment, ?string $vehicleId, ?string $currentVehicleId): ?string
    {
        if ($vehicleId !== null && $vehicleId !== '') {
            $vehicle = $station->vehicles()
                ->whereKey($vehicleId)
                ->where(fn ($query) => $query->whereNull('archived_at')->when($currentVehicleId !== null, fn ($query) => $query->orWhere('id', $currentVehicleId)))
                ->first(['id']);

            if ($vehicle === null) {
                throw ValidationException::withMessages(['vehicle_id' => 'Ce véhicule n’est pas disponible dans cette station.']);
            }

            return $vehicle->id;
        }

        $bookedKitIds = collect($equipment)->filter()->pluck('id')->unique()->values()->all();

        if ($bookedKitIds === []) {
            return null;
        }

        /** @var Vehicle|null $bookedVehicle */
        $bookedVehicle = $station->vehicles()->whereNull('archived_at')->whereIn('kit_id', $bookedKitIds)->orderBy('plate')->first(['id']);

        return $bookedVehicle?->id;
    }

    /**
     * Ledger payload keys telling which production the reservation belongs to (none without a production).
     *
     * @return array{production_id?: string|null, production_name?: string|null, previous_production_id?: string}
     */
    private function productionPayload(Reservation $reservation, ?string $previousProductionId): array
    {
        if ($reservation->production_id === null && $previousProductionId === null) {
            return [];
        }

        return [
            'production_id' => $reservation->production_id,
            'production_name' => $reservation->production?->name,
            ...($previousProductionId !== null && $previousProductionId !== $reservation->production_id
                ? ['previous_production_id' => $previousProductionId]
                : []),
        ];
    }

    /**
     * Map each selected equipment id to the kit it was booked through (null for individual picks).
     *
     * Members of an indivisible kit can neither be picked on their own nor be left out of their kit, except the
     * equipment an edited reservation already books (older data, or an indivisible kit restored while its members
     * were booked alone), which stays editable.
     *
     * @param  array{equipment_item_ids?: array<int, string>, kit_ids?: array<int, string>, excluded_equipment_item_ids?: array<int, string>}  $data
     * @param  Reservation|null  $reservation  The edited reservation, locked.
     * @return array<string, array{id: string, name: string, indivisible: bool}|null>
     */
    private function equipmentSelection(Station $station, array $data, ?Reservation $reservation): array
    {
        $selection = [];
        $individualIds = collect($data['equipment_item_ids'] ?? [])->map(fn (mixed $id): string => (string) $id)->unique();
        $individualItems = $station->equipmentItems()->whereIn('id', $individualIds)->get(['id']);

        if ($individualItems->count() !== $individualIds->count()) {
            throw ValidationException::withMessages(['equipment_item_ids' => 'Un ou plusieurs matériels ne sont pas disponibles dans cette station.']);
        }

        foreach ($individualItems as $item) {
            $selection[$item->id] = null;
        }

        $kitIds = collect($data['kit_ids'] ?? [])->map(fn (mixed $id): string => (string) $id)->unique();
        $kits = $station->kits()->whereNull('archived_at')->whereIn('id', $kitIds)->with('equipmentItems:id')->get();

        if ($kits->count() !== $kitIds->count()) {
            throw ValidationException::withMessages(['kit_ids' => 'Un ou plusieurs kits ne sont pas disponibles dans cette station.']);
        }

        foreach ($kits as $kit) {
            foreach ($kit->equipmentItems as $item) {
                $selection[$item->id] = ['id' => $kit->id, 'name' => $kit->name, 'indivisible' => $kit->is_indivisible];
            }
        }

        $excludedIds = collect($data['excluded_equipment_item_ids'] ?? [])->map(fn (mixed $id): string => (string) $id)->unique();

        if ($excludedIds->diff(array_map(strval(...), array_keys($selection)))->isNotEmpty()) {
            throw ValidationException::withMessages(['equipment_item_ids' => 'Un ou plusieurs éléments exclus ne font pas partie de cette réservation.']);
        }

        foreach ($excludedIds as $excludedId) {
            if (($selection[$excludedId]['indivisible'] ?? false) === true) {
                throw ValidationException::withMessages([
                    'kit_ids' => "Le kit « {$selection[$excludedId]['name']} » est indivisible : il ne peut pas être réservé sans une partie de son contenu.",
                ]);
            }

            unset($selection[$excludedId]);
        }

        // Only lines already booked on their own stay exempt: a member booked through its kit cannot be split off.
        $alreadyBookedIds = $reservation?->items()->whereNull('source_kit_id')->pluck('equipment_item_id')->map(fn (mixed $id): string => (string) $id)->all() ?? [];
        $this->ensureIndivisibleMembersComeWithTheirKit($station, $selection, $alreadyBookedIds);

        return $selection;
    }

    /**
     * Refuse equipment newly picked on its own while it belongs to an indivisible kit, naming the van or kit to book.
     *
     * @param  array<string, array{id: string, name: string, indivisible: bool}|null>  $selection
     * @param  array<int, string>  $alreadyBookedIds  Equipment the edited reservation already books on its own (not through a kit): kept as it is.
     */
    private function ensureIndivisibleMembersComeWithTheirKit(Station $station, array $selection, array $alreadyBookedIds): void
    {
        $individualIds = array_values(array_diff(
            array_map(strval(...), array_keys(array_filter($selection, fn (?array $source): bool => $source === null))),
            $alreadyBookedIds,
        ));
        $memberships = $this->memberships->forEquipment($station, $individualIds);

        if ($memberships === []) {
            return;
        }

        $messages = $station->equipmentItems()
            ->whereIn('id', array_keys($memberships))
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag'])
            ->map(fn (EquipmentItem $item): string => "Le matériel {$item->asset_tag} ne peut pas être réservé seul. ".$this->memberships->reason($memberships[$item->id]))
            ->implode(' ');

        throw ValidationException::withMessages(['equipment_item_ids' => $messages]);
    }

    /**
     * The fitted items of the booked vans that are blocked for the period: the van leaves without them.
     *
     * @param  array<string, array{id: string, name: string, indivisible: bool}|null>  $equipment
     * @return list<LeftOutFittedItem>
     */
    private function leftOutFittedItems(Station $station, array $equipment, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $reservationId): array
    {
        $kitIds = collect($equipment)->filter(fn (?array $source): bool => ($source['indivisible'] ?? false) === true)->pluck('id')->unique()->values()->all();

        if ($kitIds === []) {
            return [];
        }

        $kits = $station->kits()
            ->whereIn('id', $kitIds)
            ->whereHas('vehicle')
            ->with(['equipmentItems', 'vehicle:id,kit_id,equipment_item_id,plate'])
            ->get();
        $leftOut = collect($this->loadouts->forPeriod($station, $kits, $startsAt, $endsAt, $reservationId))
            ->flatten(1)
            ->filter(fn (array $item): bool => array_key_exists($item['equipment_item_id'], $equipment));

        return array_values($leftOut->values()->all());
    }

    /**
     * Refuse equipment that cannot be booked for the period, naming each item (and the kit it comes from).
     *
     * @param  array<string, array{id: string, name: string, indivisible: bool}|null>  $equipment
     */
    private function ensureEquipmentIsBookable(Station $station, array $equipment, CarbonInterface $startsAt): void
    {
        $items = $station->equipmentItems()
            ->whereIn('id', array_map(strval(...), array_keys($equipment)))
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag', 'lifecycle_status']);
        $blockers = $this->availability->operationalBlockers($station, $items, $startsAt);

        if ($blockers === []) {
            return;
        }

        $messages = $items
            ->filter(fn (EquipmentItem $item): bool => isset($blockers[$item->id]))
            ->map(function (EquipmentItem $item) use ($equipment, $blockers): string {
                $kitName = $equipment[$item->id]['name'] ?? null;
                $label = $kitName === null ? $item->asset_tag : "{$item->asset_tag} (kit « {$kitName} »)";

                return "Le matériel {$label} ne peut pas être réservé pour cette période : {$blockers[$item->id]}.";
            })
            ->values()
            ->all();

        throw ValidationException::withMessages(['equipment_item_ids' => implode(' ', $messages)]);
    }

    /**
     * Bring the reservation lines in line with the selection without touching unchanged lines:
     * lines whose equipment stays keep their id and their packing progress (prepared_at / prepared_by).
     *
     * @param  array<string, array{id: string, name: string, indivisible: bool}|null>  $equipment
     */
    private function syncLines(Reservation $reservation, array $equipment): void
    {
        $existingLines = $reservation->items()->get()->keyBy('equipment_item_id');

        foreach ($equipment as $equipmentId => $sourceKit) {
            $equipmentId = (string) $equipmentId;
            $source = [
                'source_kit_id' => $sourceKit['id'] ?? null,
                'source_kit_name' => $sourceKit['name'] ?? null,
            ];
            $line = $existingLines->pull($equipmentId);

            if ($line instanceof ReservationItem) {
                $line->update($source);

                continue;
            }

            $reservation->items()->create(['equipment_item_id' => $equipmentId, ...$source]);
        }

        if ($existingLines->isNotEmpty()) {
            $reservation->items()->whereKey($existingLines->modelKeys())->delete();
        }
    }

    /**
     * @param  array<int, string>  $equipmentIds
     * @return array<int, array{equipment_item_id: string}>
     */
    private function ledgerItems(array $equipmentIds): array
    {
        return collect($equipmentIds)->map(fn (string $id): array => ['equipment_item_id' => $id])->all();
    }
}
