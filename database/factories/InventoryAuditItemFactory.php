<?php

namespace Database\Factories;

use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\InventoryAuditItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InventoryAuditItem>
 */
class InventoryAuditItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inventory_audit_id' => InventoryAudit::factory(),
            'equipment_item_id' => EquipmentItem::factory(),
            'expected' => true,
            'result' => 'pending',
        ];
    }
}
