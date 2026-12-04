<?php

namespace Database\Factories;

use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds a plan that targets one equipment item of the plan's station (see forCategory()).
 *
 * @extends Factory<MaintenancePlan>
 */
class MaintenancePlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'station_id' => Station::factory(),
            'equipment_item_id' => fn (array $attributes) => EquipmentItem::factory()->state(['station_id' => $attributes['station_id']]),
            'equipment_category_id' => null,
            'name' => fake()->randomElement(['Révision annuelle', 'Nettoyage du capteur', 'Étalonnage', 'Contrôle électrique']),
            'interval_months' => 12,
            'interval_km' => null,
            'lead_days' => 14,
            'next_due_on' => now()->addMonths(6)->toDateString(),
            'next_due_km' => null,
            'last_done_on' => now()->subMonths(6)->toDateString(),
            'is_active' => true,
        ];
    }

    /**
     * Target one existing equipment item, in that item's station.
     */
    public function forItem(EquipmentItem $equipmentItem): static
    {
        return $this->state([
            'station_id' => $equipmentItem->station_id,
            'equipment_item_id' => $equipmentItem->id,
            'equipment_category_id' => null,
        ]);
    }

    /**
     * Target every item of a category instead of one item: an existing category (the plan then
     * lives in that category's station), or a new one in the plan's station when omitted.
     */
    public function forCategory(?EquipmentCategory $category = null): static
    {
        if ($category instanceof EquipmentCategory) {
            return $this->state([
                'station_id' => $category->station_id,
                'equipment_item_id' => null,
                'equipment_category_id' => $category->id,
            ]);
        }

        return $this->state([
            'equipment_item_id' => null,
            'equipment_category_id' => fn (array $attributes) => EquipmentCategory::factory()->state(['station_id' => $attributes['station_id']]),
        ]);
    }

    /**
     * A mileage-based plan, as used for vehicle servicing.
     */
    public function byMileage(int $intervalKm = 30_000, int $nextDueKm = 60_000): static
    {
        return $this->state([
            'interval_months' => null,
            'interval_km' => $intervalKm,
            'next_due_on' => null,
            'next_due_km' => $nextDueKm,
        ]);
    }

    /**
     * Due soon: the due date falls inside the lead window.
     */
    public function dueSoon(): static
    {
        return $this->state(['next_due_on' => now()->addDays(7)->toDateString()]);
    }

    public function overdue(): static
    {
        return $this->state(['next_due_on' => now()->subDays(7)->toDateString()]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
