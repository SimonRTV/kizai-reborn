<?php

namespace App\Actions\Ledger;

use App\Actions\Exports\ExportCsv;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stream the station ledger (or one equipment item's history) as CSV in sequence order.
 *
 * Unlike table exports there is no row cap: the ledger is audit evidence and is streamed lazily.
 * Every cell goes through the shared formula-injection guard; the file starts with a UTF-8 BOM.
 */
class ExportLedgerCsv
{
    /** @var list<string> */
    public const HEADERS = ['Séquence', 'Date', 'Événement', 'Auteur', 'Résumé', 'Matériel', 'Avant', 'Après', 'Correction de'];

    public function __construct(private ExportCsv $csv) {}

    /**
     * @param  Builder<LedgerEntry>  $query
     * @param  string|null  $equipmentItemId  Only list this item's rows of multi-item entries.
     */
    public function handle(Builder $query, string $filename, ?string $equipmentItemId = null): StreamedResponse
    {
        $query = $query->with([
            'items' => fn ($items) => $items
                ->when($equipmentItemId !== null, fn ($items) => $items->where('equipment_item_id', $equipmentItemId))
                ->with('equipmentItem:id,asset_tag')
                ->orderBy('id'),
            'correctsEntry:id,sequence',
        ]);

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                throw new RuntimeException('Unable to open the CSV output stream.');
            }

            fwrite($output, "\xEF\xBB\xBF");
            $this->writeRow($output, self::HEADERS);

            foreach ($query->lazyById(500, 'ledger_entries.id', 'id') as $entry) {
                /** @var LedgerEntry $entry */
                $items = $entry->items->isEmpty() ? [null] : $entry->items->all();

                foreach ($items as $item) {
                    /** @var LedgerEntryItem|null $item */
                    $this->writeRow($output, [
                        $entry->sequence,
                        $entry->occurred_at->toIso8601String(),
                        $entry->event_type->value,
                        trim($entry->actor_name.' '.$entry->actor_email),
                        $entry->summary,
                        $item?->equipmentItem?->asset_tag,
                        json_encode($item?->before_state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        json_encode($item?->after_state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        $entry->correctsEntry?->sequence,
                    ]);
                }
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  resource  $output
     * @param  array<int, string|int|float|bool|null>  $row
     */
    private function writeRow($output, array $row): void
    {
        fputcsv($output, array_map($this->csv->safeCell(...), $row), ',', '"', '');
    }
}
