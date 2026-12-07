<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CheckoutFormLayoutTest extends TestCase
{
    public function test_mobile_checkout_controls_can_shrink_inside_the_form(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/checkouts/Create.vue');

        $this->assertMatchesRegularExpression(
            '/<section\s+(?=[^>]*v-if="canCheckoutImmediately")(?=[^>]*class="[^"]*\bmin-w-0\b)[^>]*>/',
            $page,
        );
        $this->assertMatchesRegularExpression(
            '/<article\s+(?=[^>]*v-for="item in availableItems")(?=[^>]*class="[^"]*\bmin-w-0\b)[^>]*>/',
            $page,
        );
        $this->assertMatchesRegularExpression(
            '/<ConditionSelect\s+(?=[^>]*:name="`items\[\$\{item\.id\}\]\[condition\]`")[^>]*\/>/',
            $page,
        );
        $this->assertMatchesRegularExpression(
            '/<EvidencePhotoInput\s+(?=[^>]*:name="`items\[\$\{item\.id\}\]\[photos\]\[\]`")[^>]*\/>/',
            $page,
        );
    }

    public function test_physical_checks_are_per_item_and_damage_controls_follow_the_observed_condition(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/checkouts/Create.vue');

        $this->assertStringContainsString('v-model="confirmed[item.id]"', $page);
        $this->assertStringContainsString(':value="conditions[item.id]"', $page);
        $this->assertMatchesRegularExpression('/<label\s+v-if="conditions\[item.id\] === \'damaged_usable\'"/', $page);
        $this->assertMatchesRegularExpression('/<ConditionSelect\b[^>]*@update:model-value="\s*confirmed\[item.id\] = false\s*"/', $page);
        $this->assertStringContainsString('props.canCheckoutImmediately ? unavailableItems.value : props.cart.items', $page);
    }

    public function test_shared_checkout_controls_can_shrink_and_stay_readable_on_phones(): void
    {
        $root = dirname(__DIR__, 2).'/resources/js/components/';
        $conditionSelect = (string) file_get_contents($root.'checkouts/ConditionSelect.vue');
        $nativeSelect = (string) file_get_contents($root.'ui/native-select/NativeSelect.vue');
        $evidenceInput = (string) file_get_contents($root.'checkouts/EvidencePhotoInput.vue');

        $this->assertMatchesRegularExpression('/<div class="[^"]*\bmin-w-0\b[^"]*">\s*<label/', $conditionSelect);
        $this->assertStringContainsString('<NativeSelect', $conditionSelect);

        foreach (['w-full', 'min-w-0', 'text-base', 'md:text-sm'] as $class) {
            $this->assertMatchesRegularExpression('/\b'.preg_quote($class, '/').'\b/', $nativeSelect, "NativeSelect must carry {$class}.");
        }

        $this->assertMatchesRegularExpression(
            '/<input\s+(?=[^>]*type="file")(?=[^>]*class="[^"]*\bw-full\b)(?=[^>]*class="[^"]*\bmin-w-0\b)[^>]*\/>/',
            $evidenceInput,
        );
    }
}
