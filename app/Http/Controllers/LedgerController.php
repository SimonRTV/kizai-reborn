<?php

namespace App\Http\Controllers;

use App\Actions\Ledger\CorrectLedgerEntry;
use App\Actions\Ledger\ExportLedgerCsv;
use App\Enums\LedgerEventType;
use App\Enums\StationCapability;
use App\Http\Requests\Checkouts\ExportLedgerRequest;
use App\Http\Requests\Checkouts\IndexLedgerRequest;
use App\Http\Requests\Checkouts\StoreLedgerCorrectionRequest;
use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use App\Models\Station;
use App\Models\User;
use App\Policies\LedgerEntryPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LedgerController extends Controller
{
    public function index(IndexLedgerRequest $request): Response
    {
        $station = $this->currentStation($request);

        /** @var User $user */
        $user = $request->user();
        $filters = $request->filters();
        $entries = $this->query($station, $filters)
            ->with(['items.equipmentItem:id,asset_tag,name', 'reservation:id,title', 'kit:id,name'])
            ->latest('sequence')
            ->paginate(40)
            ->withQueryString();

        $entries->getCollection()->each(function (LedgerEntry $entry): void {
            $entry->items->each(fn (LedgerEntryItem $item) => $item->equipmentItem->withoutAppends());
            $entry->kit?->withoutAppends();
        });

        return Inertia::render('ledger/Index', [
            'entries' => $entries,
            'filters' => (object) $filters,
            'eventTypes' => collect(LedgerEventType::cases())
                ->map(fn (LedgerEventType $type): array => ['value' => $type->value, 'label' => $type->filterLabel()])
                ->values()
                ->all(),
            'canCorrect' => $user->can(LedgerEntryPolicy::CORRECT) && $user->canInStation($station, StationCapability::ViewLedger),
            'canExport' => $user->can('export', LedgerEntry::class),
            'timezone' => $station->timezone,
        ]);
    }

    public function correct(StoreLedgerCorrectionRequest $request, LedgerEntry $ledgerEntry, CorrectLedgerEntry $correctLedgerEntry): RedirectResponse
    {
        $station = $this->currentStation($request);
        abort_unless($ledgerEntry->station_id === $station->id, 404);

        /** @var User $user */
        $user = $request->user();
        $correctLedgerEntry->handle($ledgerEntry, $user, $request->string('reason')->toString());

        return $this->withSuccessToast(back(), 'Correction ajoutée au registre.');
    }

    public function export(ExportLedgerRequest $request, ExportLedgerCsv $exportLedgerCsv): StreamedResponse
    {
        $station = $this->currentStation($request);

        return $exportLedgerCsv->handle($this->query($station, $request->filters()), "{$station->slug}-equipment-ledger.csv");
    }

    public function exportEquipment(ExportLedgerRequest $request, EquipmentItem $equipmentItem, ExportLedgerCsv $exportLedgerCsv): StreamedResponse
    {
        $station = $this->currentStation($request);
        abort_unless($equipmentItem->station_id === $station->id, 404);
        $query = $this->query($station, $request->filters())
            ->whereHas('items', fn (Builder $query) => $query->where('equipment_item_id', $equipmentItem->id));

        return $exportLedgerCsv->handle($query, "{$equipmentItem->asset_tag}-ledger.csv", $equipmentItem->id);
    }

    /**
     * @param  array{event_type?: string, search?: string, from?: string, to?: string}  $filters
     * @return Builder<LedgerEntry>
     */
    private function query(Station $station, array $filters): Builder
    {
        $eventType = $filters['event_type'] ?? null;
        $search = isset($filters['search']) ? trim($filters['search']) : null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        return LedgerEntry::query()
            ->where('station_id', $station->id)
            ->when($eventType !== null, fn (Builder $query) => $query->where('event_type', $eventType))
            ->when(filled($search), function (Builder $query) use ($search): void {
                $pattern = '%'.$search.'%';
                $query->where(fn (Builder $query) => $query->where('summary', 'like', $pattern)->orWhere('actor_name', 'like', $pattern));
            })
            ->when($from !== null, fn (Builder $query) => $query->where('occurred_at', '>=', Carbon::createFromFormat('Y-m-d', (string) $from, $station->timezone)?->startOfDay()->utc()))
            ->when($to !== null, fn (Builder $query) => $query->where('occurred_at', '<=', Carbon::createFromFormat('Y-m-d', (string) $to, $station->timezone)?->endOfDay()->utc()));
    }
}
