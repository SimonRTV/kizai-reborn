<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class EquipmentStatusLabelsTest extends TestCase
{
    public function test_equipment_catalog_statuses_identify_the_value_they_describe(): void
    {
        $component = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/equipment/Index.vue');

        $this->assertIsString($component);
        $this->assertMatchesRegularExpression('/Cycle de vie[\s\S]+:status="item\.lifecycle_status"/', $component);
        $this->assertMatchesRegularExpression('/Garde[\s\S]+:status="item\.custody_status"/', $component);
        $this->assertMatchesRegularExpression('/État[\s\S]+:status="item\.condition"/', $component);
    }
}
