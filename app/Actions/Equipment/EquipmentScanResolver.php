<?php

namespace App\Actions\Equipment;

use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Station;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Resolve a scanned code (scan URL, raw ULID or asset tag) to equipment of one station.
 */
class EquipmentScanResolver
{
    /**
     * @return array{type: 'equipment'|'kit', label: string, equipment: Collection<int, EquipmentItem>, kit: Kit|null}
     */
    public function resolve(Station $station, string $rawCode): array
    {
        $code = trim($rawCode);
        $path = parse_url($code, PHP_URL_PATH);

        if (is_string($path) && preg_match('#/scan/equipment/([0-9A-HJKMNP-TV-Z]{26})/?$#i', $path, $matches) === 1) {
            $equipment = $station->equipmentItems()->whereKey(strtolower($matches[1]))->first();

            return $this->equipmentResult($equipment, $code);
        }

        if (is_string($path) && preg_match('#/scan/kits/([0-9A-HJKMNP-TV-Z]{26})/?$#i', $path, $matches) === 1) {
            $kit = $station->kits()->whereKey(strtolower($matches[1]))->whereNull('archived_at')->with('equipmentItems')->first();

            return $this->kitResult($kit, $code);
        }

        if (preg_match('#^[0-9A-HJKMNP-TV-Z]{26}$#i', $code) === 1) {
            $equipment = $station->equipmentItems()->whereKey(strtolower($code))->first();

            if ($equipment !== null) {
                return $this->equipmentResult($equipment, $code);
            }

            $kit = $station->kits()->whereKey(strtolower($code))->whereNull('archived_at')->with('equipmentItems')->first();

            if ($kit !== null) {
                return $this->kitResult($kit, $code);
            }
        }

        // Typed tags are matched regardless of case ("cam-001" finds "CAM-001"), the exact spelling first.
        $equipment = $station->equipmentItems()
            ->whereRaw('lower(asset_tag) = lower(?)', [$code])
            ->orderByRaw('case when asset_tag = ? then 0 else 1 end', [$code])
            ->first();

        if ($equipment !== null) {
            return $this->equipmentResult($equipment, $code);
        }

        $kit = $station->kits()
            ->whereRaw('lower(asset_tag) = lower(?)', [$code])
            ->orderByRaw('case when asset_tag = ? then 0 else 1 end', [$code])
            ->whereNull('archived_at')
            ->with('equipmentItems')
            ->first();

        return $this->kitResult($kit, $code);
    }

    /** @return array{type: 'equipment', label: string, equipment: Collection<int, EquipmentItem>, kit: null} */
    private function equipmentResult(?EquipmentItem $equipment, string $code): array
    {
        if ($equipment === null) {
            $this->throwUnknownCode($code);
        }

        return [
            'type' => 'equipment',
            'label' => "{$equipment->asset_tag} · {$equipment->name}",
            'equipment' => collect([$equipment]),
            'kit' => null,
        ];
    }

    /** @return array{type: 'kit', label: string, equipment: Collection<int, EquipmentItem>, kit: Kit} */
    private function kitResult(?Kit $kit, string $code): array
    {
        if ($kit === null) {
            $this->throwUnknownCode($code);
        }

        return [
            'type' => 'kit',
            'label' => "{$kit->asset_tag} · {$kit->name}",
            'equipment' => $kit->equipmentItems,
            'kit' => $kit,
        ];
    }

    private function throwUnknownCode(string $code): never
    {
        throw ValidationException::withMessages([
            'code' => "Le code « {$code} » ne correspond à aucun matériel ou kit actif de cette station.",
        ]);
    }
}
