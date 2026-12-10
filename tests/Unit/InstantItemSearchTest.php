<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

class InstantItemSearchTest extends TestCase
{
    public function test_item_searches_use_a_shared_short_debounce(): void
    {
        $source = $this->frontendSource('composables/useInstantItemSearch.ts');

        $this->assertStringContainsString('watchDebounced(search, searchItems', $source);
        $this->assertStringContainsString('const itemSearchDebounceMilliseconds = 250;', $source);
    }

    public function test_equipment_inventory_applies_its_filters_without_a_filter_button(): void
    {
        $source = $this->frontendSource('pages/equipment/Index.vue');

        $this->assertStringContainsString('useInstantItemSearch(', $source);
        $this->assertStringContainsString('() => filters.search', $source);
        $this->assertStringContainsString('@submit.prevent="applyFilters"', $source);
        $this->assertStringNotContainsString('Filtrer', $source);

        $this->assertMatchesRegularExpression(
            '/watch\(\s*\(\) => \[\s*filters\.category,\s*filters\.location,\s*filters\.lifecycle,\s*filters\.custody,\s*\],\s*applyFilters,\s*\);/',
            $source,
        );
    }

    public function test_equipment_inventory_supports_cart_selection_before_continuing_to_checkout(): void
    {
        $source = $this->frontendSource('pages/equipment/Index.vue');

        $this->assertStringContainsString('<CartToggleButton', $source);
        $this->assertStringContainsString('kind="equipment"', $source);
        $this->assertStringContainsString(':in-cart="isSelected(item)"', $source);
        $this->assertStringContainsString(':available="isAvailable(item)"', $source);
        $this->assertStringContainsString("import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';", $source);

        // The availability hint of the old page moved with the floating bar into the shared cart bar component.
        $this->assertStringContainsString('<CheckoutCartBar :count="selectedSourceCount" />', $source);
        $this->assertStringContainsString(
            'Vérifiez la disponibilité avant de confirmer.',
            $this->frontendSource('components/checkouts/CheckoutCartBar.vue'),
        );
    }

    private function frontendSource(string $path): string
    {
        $source = @file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$path);

        if (! is_string($source)) {
            throw new RuntimeException("The {$path} frontend source could not be read.");
        }

        return $source;
    }
}
