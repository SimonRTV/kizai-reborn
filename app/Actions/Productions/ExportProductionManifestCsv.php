<?php

namespace App\Actions\Productions;

use App\Actions\Exports\ExportCsv;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\ReservationItemStatus;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Download the equipment manifest of a production (or of a single reservation) as CSV.
 *
 * One row per equipment item with its serial number, for insurance declarations and ATA carnets.
 * The shared CSV export escapes spreadsheet formulas and caps the file at 10 000 rows. The replacement
 * value columns are only written when asked for (who may see the catalog's financial fields), and stay
 * empty for equipment that was not issued at checkout.
 */
class ExportProductionManifestCsv
{
    /** @var list<string> */
    public const HEADERS = ['Identifiant', 'Nom', 'Fabricant', 'Modèle', 'N° de série', 'Catégorie', 'Kit', 'État', 'Statut actuel', 'Statut de la ligne', 'Réservations'];

    /** @var list<string> */
    public const VALUE_HEADERS = ['Valeur de remplacement', 'Devise'];

    public function __construct(private ExportCsv $csv, private ProductionManifest $manifest) {}

    /**
     * @param  Collection<int, Reservation>  $reservations  With `items.equipmentItem.category`.
     */
    public function handle(Collection $reservations, string $filename, bool $withValues, string $currency): StreamedResponse
    {
        $titles = $reservations->mapWithKeys(fn (Reservation $reservation): array => [$reservation->id => $reservation->title]);
        $rows = [];

        foreach ($this->manifest->rows($reservations, $withValues) as $row) {
            // Equipment left behind at checkout keeps its row, flagged « Non remis », without a declared value.
            $value = $row['line_status'] === ReservationItemStatus::NotIssued->value ? null : ($row['replacement_value_cents'] ?? null);
            $rows[] = [
                $row['asset_tag'],
                $row['name'],
                $row['manufacturer'],
                $row['model'],
                $row['serial_number'],
                $row['category'],
                implode(', ', $row['kits']),
                EquipmentCondition::from($row['condition'])->label(),
                $this->currentStatus($row['lifecycle_status'], $row['custody_status']),
                ReservationItemStatus::from($row['line_status'])->label(),
                implode(' | ', array_map(fn (string $id): string => (string) $titles->get($id), array_values(array_unique($row['reservation_ids'])))),
                ...($withValues ? [
                    $value === null ? null : number_format($value / 100, 2, '.', ''),
                    $value === null ? null : $currency,
                ] : []),
            ];
        }

        return $this->csv->download($rows, $filename, [...self::HEADERS, ...($withValues ? self::VALUE_HEADERS : [])]);
    }

    /**
     * Where the item is right now: out of service states win over custody.
     */
    private function currentStatus(string $lifecycle, string $custody): string
    {
        $lifecycleStatus = EquipmentLifecycleStatus::from($lifecycle);

        return $lifecycleStatus === EquipmentLifecycleStatus::Active
            ? EquipmentCustodyStatus::from($custody)->label()
            : $lifecycleStatus->label();
    }
}
