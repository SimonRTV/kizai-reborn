<?php

namespace App\Actions\Equipment;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\Station;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Create or update an equipment item, its catalog image and its ledger entry.
 *
 * Workflow-owned state (lifecycle, custody, retirement) is never taken from the input.
 */
class SaveEquipmentItem
{
    /** @var list<string> */
    private const EDITABLE_FIELDS = [
        'asset_tag', 'name', 'manufacturer', 'model', 'serial_number', 'acquired_on', 'description',
        'equipment_category_id', 'current_location_id', 'condition',
        'purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference',
        'is_external_rental', 'rental_due_back_on',
    ];

    public function __construct(
        private RecordLedgerEntry $ledger,
        private StoreCatalogImage $images,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Station $station, User $actor, array $data, ?EquipmentItem $equipmentItem = null): EquipmentItem
    {
        $image = $data['image'] ?? null;
        $removeImage = (bool) ($data['remove_image'] ?? false);
        $attributes = array_intersect_key($data, array_flip(self::EDITABLE_FIELDS));

        return DB::transaction(function () use ($station, $actor, $attributes, $equipmentItem, $image, $removeImage): EquipmentItem {
            if ($equipmentItem !== null) {
                $equipmentItem = EquipmentItem::query()->lockForUpdate()->findOrFail($equipmentItem->id);
            }

            $before = $equipmentItem === null ? null : $this->state($equipmentItem);

            if ($equipmentItem === null) {
                $equipmentItem = $station->equipmentItems()->create($attributes);
                $event = LedgerEventType::EquipmentCreated;
                $summary = "Matériel {$equipmentItem->asset_tag} créé";
            } else {
                $equipmentItem->update($attributes);
                $event = LedgerEventType::EquipmentUpdated;
                $summary = "Matériel {$equipmentItem->asset_tag} mis à jour";
            }

            if ($image instanceof UploadedFile) {
                $this->images->handle($actor, $equipmentItem, $image);
            } elseif ($removeImage) {
                $this->images->remove($equipmentItem);
            }

            $this->ledger->handle($station, $actor, $event, $summary, [[
                'equipment_item_id' => $equipmentItem->id,
                'before' => $before,
                'after' => $this->state($equipmentItem->fresh()),
            ]]);

            return $equipmentItem->fresh(['category', 'currentLocation', 'attachments']);
        });
    }

    /**
     * Ledger snapshot of an item (never a file path: the image is referenced by its media id).
     *
     * The snapshot holds the value and warranty details: the ledger is only readable by station managers.
     *
     * @return array<string, mixed>
     */
    public static function state(EquipmentItem $equipmentItem): array
    {
        return [
            ...$equipmentItem->only([
                'asset_tag', 'name', 'manufacturer', 'model', 'serial_number', 'equipment_category_id',
                'current_location_id', 'condition', 'lifecycle_status', 'custody_status', 'retired_at',
                'purchase_price_cents', 'replacement_value_cents', 'supplier', 'invoice_reference', 'is_external_rental',
            ]),
            'rental_due_back_on' => $equipmentItem->rental_due_back_on?->toDateString(),
            'image_media_id' => $equipmentItem->attachments()->value('media.id'),
            'acquired_on' => $equipmentItem->acquired_on?->toDateString(),
            'warranty_until' => $equipmentItem->warranty_until?->toDateString(),
        ];
    }
}
