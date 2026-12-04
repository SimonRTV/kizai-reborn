<?php

namespace Tests\Feature\Material;

use App\Models\ConditionReport;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\InventoryAuditItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaterialSchemaTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function materialModels(): array
    {
        return [
            'station' => [Station::class],
            'station invitation' => [StationInvitation::class],
            'location' => [Location::class],
            'equipment category' => [EquipmentCategory::class],
            'equipment item' => [EquipmentItem::class],
            'kit' => [Kit::class],
            'reservation' => [Reservation::class],
            'reservation item' => [ReservationItem::class],
            'condition report' => [ConditionReport::class],
            'equipment issue' => [EquipmentIssue::class],
            'ledger entry' => [LedgerEntry::class],
            'ledger entry item' => [LedgerEntryItem::class],
            'inventory audit' => [InventoryAudit::class],
            'inventory audit item' => [InventoryAuditItem::class],
            'production' => [Production::class],
            'vehicle' => [Vehicle::class],
            'maintenance plan' => [MaintenancePlan::class],
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    #[DataProvider('materialModels')]
    public function test_every_material_model_persists_through_its_factory(string $modelClass): void
    {
        $model = $modelClass::factory()->create();

        $this->assertModelExists($model);
        $this->assertTrue($modelClass::query()->whereKey($model->getKey())->exists());
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function ulidModels(): array
    {
        return [
            'equipment item' => [EquipmentItem::class],
            'kit' => [Kit::class],
            'reservation' => [Reservation::class],
            'inventory audit' => [InventoryAudit::class],
            'production' => [Production::class],
            'vehicle' => [Vehicle::class],
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    #[DataProvider('ulidModels')]
    public function test_ulid_keyed_models_use_ulid_primary_keys(string $modelClass): void
    {
        $model = $modelClass::factory()->create();

        $this->assertIsString($model->getKey());
        $this->assertTrue(Str::isUlid($model->getKey()));
        $this->assertFalse($model->getIncrementing());
    }

    public function test_ledger_entries_cannot_be_updated(): void
    {
        $entry = LedgerEntry::factory()->create();

        $this->expectException(LogicException::class);

        $entry->update(['summary' => 'Réécriture']);
    }

    public function test_ledger_entries_cannot_be_deleted(): void
    {
        $entry = LedgerEntry::factory()->create();

        try {
            $entry->delete();
            $this->fail('Deleting a ledger entry must throw.');
        } catch (LogicException) {
            $this->assertModelExists($entry);
        }
    }

    public function test_ledger_entry_items_are_immutable(): void
    {
        $item = LedgerEntryItem::factory()->create();

        $this->expectException(LogicException::class);

        $item->update(['after_state' => ['custody_status' => 'checked_out']]);
    }

    public function test_asset_tags_are_unique_per_station(): void
    {
        $station = Station::factory()->create();
        EquipmentItem::factory()->for($station)->create(['asset_tag' => 'CAM-001']);

        $this->expectException(QueryException::class);

        EquipmentItem::factory()->for($station)->create(['asset_tag' => 'CAM-001']);
    }

    public function test_asset_tags_can_be_reused_across_stations(): void
    {
        EquipmentItem::factory()->for(Station::factory())->create(['asset_tag' => 'CAM-001']);
        $other = EquipmentItem::factory()->for(Station::factory())->create(['asset_tag' => 'CAM-001']);

        $this->assertSame(2, EquipmentItem::query()->where('asset_tag', 'CAM-001')->count());
        $this->assertModelExists($other);
    }

    public function test_catalog_tables_have_no_image_path_and_no_photo_table_exists(): void
    {
        $this->assertFalse(Schema::hasColumn('equipment_items', 'image_path'));
        $this->assertFalse(Schema::hasColumn('kits', 'image_path'));
        $this->assertFalse(Schema::hasTable('condition_report_photos'));
        $this->assertTrue(Schema::hasColumns('reservation_items', ['prepared_by_id', 'prepared_at', 'source_kit_id', 'source_kit_name']));
        $this->assertTrue(Schema::hasColumn('equipment_items', 'acquired_on'));
        $this->assertTrue(Schema::hasColumn('users', 'current_station_id'));
    }

    public function test_an_equipment_item_belongs_to_at_most_one_kit(): void
    {
        $station = Station::factory()->create();
        $item = EquipmentItem::factory()->for($station)->create();
        Kit::factory()->for($station)->create()->equipmentItems()->attach($item);

        $this->expectException(QueryException::class);

        Kit::factory()->for($station)->create()->equipmentItems()->attach($item);
    }

    public function test_inventory_audit_raw_codes_accept_long_scanned_urls(): void
    {
        $code = 'https://example.test/scan/equipment/'.str_repeat('A', 1900);
        $item = InventoryAuditItem::factory()->create(['raw_code' => $code, 'equipment_item_id' => null, 'expected' => false, 'result' => 'unknown']);

        $this->assertSame($code, $item->fresh()?->raw_code);
    }
}
