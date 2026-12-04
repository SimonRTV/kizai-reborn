<?php

namespace Database\Factories;

use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LedgerEntryItem>
 */
class LedgerEntryItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ledger_entry_id' => LedgerEntry::factory(),
            'equipment_item_id' => EquipmentItem::factory(),
            'before_state' => null,
            'after_state' => ['custody_status' => 'available'],
        ];
    }
}
