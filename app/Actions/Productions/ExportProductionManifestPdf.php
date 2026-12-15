<?php

namespace App\Actions\Productions;

use App\Enums\EquipmentCondition;
use App\Enums\ReservationItemStatus;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

/**
 * Download the equipment manifest of a production as a paginated A4 landscape PDF.
 *
 * Same rows as the CSV export, one per equipment item, but never with replacement values: the document
 * identifies the equipment (serial numbers, condition) and is safe to hand to anyone. Equipment that was
 * not issued at checkout keeps its row, flagged « Non remis ».
 *
 * @phpstan-import-type ManifestRow from ProductionManifest
 *
 * @phpstan-type PdfRow array{asset_tag: string, name: string, category: string|null, model: string, serial_number: string, kits: string, condition: string, status: string, not_issued: bool}
 * @phpstan-type PdfData array{station: string, title: string, client: string|null, days: string, location: string|null, generated_at: string, generated_by: string, rows: list<PdfRow>, reservations_count: int, not_issued_count: int, empty_message: string}
 */
class ExportProductionManifestPdf
{
    public const MAX_ROWS = 2000;

    public const VIEW = 'exports.production-manifest';

    public function __construct(private ProductionManifest $manifest) {}

    /**
     * @param  Collection<int, Reservation>  $reservations  With `items.equipmentItem.category`.
     */
    public function handle(Production $production, Collection $reservations, string $filename, User $generatedBy): Response
    {
        return $this->download($this->data($production, $reservations, $generatedBy), $filename);
    }

    /**
     * The manifest of a single reservation, as the same document.
     *
     * @param  Reservation  $reservation  With `station`, `production` and `items.equipmentItem.category`.
     */
    public function handleReservation(Reservation $reservation, string $filename, User $generatedBy): Response
    {
        return $this->download($this->reservationData($reservation, $generatedBy), $filename);
    }

    /**
     * @param  PdfData  $data
     */
    private function download(array $data, string $filename): Response
    {
        abort_if(count($data['rows']) > self::MAX_ROWS, 422, 'Ce manifeste dépasse 2 000 éléments : utilisez l’export CSV.');

        return response($this->render(view(self::VIEW, $data)->render(), $data['title']), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * What the document shows, already formatted for print.
     *
     * @param  Collection<int, Reservation>  $reservations  With `items.equipmentItem.category`.
     * @return PdfData
     */
    public function data(Production $production, Collection $reservations, User $generatedBy): array
    {
        return $this->build(
            $production->station,
            filled($production->code) ? "{$production->code} · {$production->name}" : $production->name,
            $production->client,
            $this->days($production->starts_on, $production->ends_on),
            $production->location_name,
            $reservations,
            $generatedBy,
            'Aucun matériel réservé pour cette production.',
        );
    }

    /**
     * What the document of a single reservation shows: its title, its period and its destination.
     *
     * @param  Reservation  $reservation  With `station`, `production` and `items.equipmentItem.category`.
     * @return PdfData
     */
    public function reservationData(Reservation $reservation, User $generatedBy): array
    {
        $station = $reservation->station;
        $timezone = $station->timezone;

        return $this->build(
            $station,
            $reservation->title,
            $reservation->production?->name,
            $this->days($reservation->starts_at->copy()->setTimezone($timezone), $reservation->ends_at->copy()->setTimezone($timezone)),
            filled($reservation->destination) ? $reservation->destination : null,
            new Collection([$reservation]),
            $generatedBy,
            'Aucun matériel dans cette réservation.',
        );
    }

    /**
     * « 12.12.2026 » for a single day, « 12.12.2026 – 13.12.2026 » otherwise.
     */
    private function days(CarbonInterface $startsOn, CarbonInterface $endsOn): string
    {
        return $startsOn->isSameDay($endsOn)
            ? $startsOn->format('d.m.Y')
            : $startsOn->format('d.m.Y').' – '.$endsOn->format('d.m.Y');
    }

    /**
     * @param  Collection<int, Reservation>  $reservations  With `items.equipmentItem.category`.
     * @return PdfData
     */
    private function build(Station $station, string $title, ?string $client, string $days, ?string $location, Collection $reservations, User $generatedBy, string $emptyMessage): array
    {
        $rows = $this->manifest->rows($reservations, false);
        $notIssued = ReservationItemStatus::NotIssued->value;

        return [
            'station' => $station->name,
            'title' => $title,
            'client' => $client,
            'days' => $days,
            'location' => $location,
            'generated_at' => now($station->timezone)->format('d.m.Y à H:i'),
            'generated_by' => $generatedBy->name,
            'rows' => array_map(fn (array $row): array => [
                'asset_tag' => $row['asset_tag'],
                'name' => $row['name'],
                'category' => $row['category'],
                'model' => implode(' ', array_filter([$row['manufacturer'], $row['model']], filled(...))) ?: '—',
                'serial_number' => $row['serial_number'] ?? '—',
                'kits' => implode(', ', $row['kits']) ?: '—',
                'condition' => EquipmentCondition::from($row['condition'])->label(),
                'status' => $this->manifest->currentStatusLabel($row['lifecycle_status'], $row['custody_status']),
                'not_issued' => $row['line_status'] === $notIssued,
            ], $rows),
            'reservations_count' => $reservations->count(),
            'not_issued_count' => count(array_filter($rows, fn (array $row): bool => $row['line_status'] === $notIssued)),
            'empty_message' => $emptyMessage,
        ];
    }

    /**
     * Render the document with the bundled DejaVu fonts (accents included) and number its pages.
     * Nothing is fetched from the network or the disk, and no PHP runs from the document.
     */
    private function render(string $html, string $title): string
    {
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontDir($cache);
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setChroot($cache);

        $pdf = new Dompdf($options);
        $pdf->setPaper('a4', 'landscape');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $pdf->addInfo('Title', 'Manifeste du matériel – '.$title);

        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $label = 'Page {PAGE_NUM} / {PAGE_COUNT}';
        $canvas->page_text($canvas->get_width() - 34 - $pdf->getFontMetrics()->getTextWidth('Page 00 / 00', $font, 7.5), $canvas->get_height() - 26, $label, $font, 7.5, [0.42, 0.45, 0.5]);

        return (string) $pdf->output();
    }
}
