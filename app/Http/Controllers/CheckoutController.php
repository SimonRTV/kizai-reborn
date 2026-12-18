<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutCart;
use App\Actions\Checkouts\CreateQrCheckout;
use App\Actions\Productions\SelectableProductions;
use App\Actions\Reservations\IndivisibleKitMembership;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Checkouts\CheckoutLookupRequest;
use App\Http\Requests\Checkouts\StoreQrCheckoutRequest;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Policies\ReservationPolicy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class CheckoutController extends Controller
{
    /**
     * Review of the scanned cart; `?production=` links the checkout to a production of the station.
     */
    public function create(Request $request, CheckoutCart $checkoutCart, SelectableProductions $selectableProductions): Response
    {
        $station = $this->currentStation($request);
        Gate::authorize('useQrCheckout', Reservation::class);
        Gate::authorize('create', Reservation::class);

        /** @var User $user */
        $user = $request->user();
        $endsAt = $this->endsAt($request, $station);
        $cart = $checkoutCart->snapshot($station, $checkoutCart->contents($request), $endsAt->clone()->utc());
        $canManage = $user->canInStation($station, StationCapability::ManageReservations);
        $productions = Gate::allows('viewAny', Production::class) ? $selectableProductions->options($station) : [];
        $submittedProduction = $request->old('production_id', $request->query('production'));
        $productionId = in_array($submittedProduction, array_column($productions, 'id'), true) ? $submittedProduction : null;

        return Inertia::render('checkouts/Create', [
            'cart' => $cart,
            'defaults' => [
                'ends_at' => $endsAt->format('Y-m-d\TH:i'),
                'responsible_user_id' => $user->id,
                'production_id' => $productionId,
            ],
            'productions' => $productions,
            'pickups' => fn (): array => $this->pickups($station, $user, $productionId),
            'members' => $canManage
                ? $station->users()->orderBy('name')->get(['users.id', 'users.name'])
                    ->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])
                    ->values()
                    ->all()
                : [['id' => $user->id, 'name' => $user->name]],
            'canManage' => $canManage,
            'canCheckoutImmediately' => $user->can(ReservationPolicy::APPROVE)
                && $user->can(ReservationPolicy::HANDOFF)
                && ($canManage || ($user->canAutoApproveFor($station) && $user->canSelfServiceFor($station))),
            'canPrintLabels' => $user->can('printLabels', EquipmentItem::class),
            'timezone' => $station->timezone,
        ]);
    }

    /**
     * @return list<array{id: string, title: string, starts_at: string, responsible: string|null, production: string|null, remaining: int, can_pack: bool}>
     */
    private function pickups(Station $station, User $user, ?string $productionId): array
    {
        if ($user->cannot('viewAny', Reservation::class)) {
            return [];
        }

        $canViewProductions = $user->can('viewAny', Production::class);

        $pickups = $station->reservations()
            ->awaitingHandover()
            ->where('ends_at', '>', now())
            ->when(! $user->canInStation($station, StationCapability::OperateDesk), fn (Builder $query) => $query->concerning($user))
            ->when($productionId !== null, fn (Builder $query) => $query->where('production_id', $productionId))
            ->with('responsibleUser:id,name')
            ->when($canViewProductions, fn (Builder $query) => $query->with('production:id,name'))
            ->withCount(['items as remaining' => fn (Builder $items) => $items->where('status', ReservationItemStatus::Reserved)])
            ->oldest('starts_at')
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->map(function (Reservation $reservation) use ($station, $user, $canViewProductions): array {
                $reservation->setRelation('station', $station);

                return [
                    'id' => $reservation->id,
                    'title' => $reservation->title,
                    'starts_at' => $reservation->starts_at->toIso8601String(),
                    'responsible' => $reservation->responsibleUser?->name,
                    'production' => $canViewProductions ? $reservation->production?->name : null,
                    'remaining' => (int) $reservation->getAttribute('remaining'),
                    'can_pack' => $user->can('pack', $reservation),
                ];
            });

        return array_values($pickups->all());
    }

    public function lookup(CheckoutLookupRequest $request, IndivisibleKitMembership $kitMemberships): JsonResponse
    {
        $station = $this->currentStation($request);
        $search = '%'.$request->string('search')->trim()->toString().'%';
        $matchesSearch = fn (Builder $query): Builder => $query->where(fn (Builder $query) => $query
            ->where('asset_tag', 'like', $search)
            ->orWhere('name', 'like', $search));

        $matchingEquipment = $station->equipmentItems()
            ->where($matchesSearch)
            ->with('attachments')
            ->orderBy('asset_tag')
            ->limit(8)
            ->get();
        // Members of an indivisible kit (a van's fitted loadout) are offered through their kit only.
        $memberships = $kitMemberships->forEquipment($station, $matchingEquipment->modelKeys());
        $indivisibleKitIds = array_values(array_unique(array_column($memberships, 'kit_id')));
        $equipment = $matchingEquipment
            ->reject(fn (EquipmentItem $equipmentItem): bool => isset($memberships[$equipmentItem->id]))
            ->map(fn (EquipmentItem $equipmentItem): array => [
                'type' => 'equipment',
                'id' => $equipmentItem->id,
                'asset_tag' => $equipmentItem->asset_tag,
                'name' => $equipmentItem->name,
                'image_url' => $equipmentItem->image_url,
                'thumbnail_url' => $equipmentItem->thumbnail_url,
                'condition' => $equipmentItem->condition->value,
                'lifecycle_status' => $equipmentItem->lifecycle_status->value,
                'custody_status' => $equipmentItem->custody_status->value,
            ]);
        $kits = $station->kits()
            ->where(fn (Builder $query) => $query
                ->where($matchesSearch)
                ->orWhereIn('id', $indivisibleKitIds))
            ->with('attachments')
            ->withCount('equipmentItems')
            ->orderBy('asset_tag')
            ->limit(8 + count($indivisibleKitIds))
            ->get()
            ->map(fn (Kit $kit): array => [
                'type' => 'kit',
                'id' => $kit->id,
                'asset_tag' => $kit->asset_tag,
                'name' => $kit->name,
                'image_url' => $kit->image_url,
                'thumbnail_url' => $kit->thumbnail_url,
                'archived_at' => $kit->archived_at?->toIso8601String(),
                'item_count' => (int) $kit->getAttribute('equipment_items_count'),
            ]);

        return response()->json(['results' => $equipment->concat($kits)->values()]);
    }

    public function store(StoreQrCheckoutRequest $request, CheckoutCart $checkoutCart, CreateQrCheckout $createCheckout, VehicleLoadoutAvailability $loadouts): RedirectResponse
    {
        $station = $this->currentStation($request);

        /** @var User $user */
        $user = $request->user();
        $reservation = $createCheckout->handle($station, $user, $checkoutCart->contents($request), $request->payload());
        $checkoutCart->clear($request);
        $message = in_array($reservation->status, [ReservationStatus::CheckedOut, ReservationStatus::Completed], true)
            ? 'Sortie du matériel enregistrée.'
            : 'Réservation créée pour approbation et remise.';

        return $this->withReservationToast(to_route('reservations.show', $reservation), $message, $loadouts->note($loadouts->forReservation($reservation), departed: $reservation->status === ReservationStatus::CheckedOut));
    }

    /**
     * Return date shown in the form: the submitted value (in station time) when it is valid and in the future,
     * otherwise tomorrow at the same time.
     */
    private function endsAt(Request $request, Station $station): CarbonInterface
    {
        $submittedValue = $request->old('ends_at', $request->input('ends_at'));
        $value = is_string($submittedValue) ? $submittedValue : null;

        try {
            $endsAt = filled($value) ? CarbonImmutable::parse($value, $station->timezone) : null;
        } catch (Throwable) {
            $endsAt = null;
        }

        if ($endsAt === null || $endsAt->isPast()) {
            return now($station->timezone)->addDay();
        }

        return $endsAt;
    }
}
