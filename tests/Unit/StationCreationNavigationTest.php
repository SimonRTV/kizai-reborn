<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class StationCreationNavigationTest extends TestCase
{
    private function sidebar(): string
    {
        $component = file_get_contents(
            dirname(__DIR__, 2).'/resources/js/components/AppSidebar.vue',
        );

        $this->assertIsString($component);

        return $component;
    }

    /**
     * @return array<string, string>
     */
    private function attributesOfTagContaining(string $component, string $tag, string $text): array
    {
        $this->assertSame(
            1,
            preg_match('/<'.$tag.'\b((?:(?!<'.$tag.'\b)[^>])*)>\s*'.preg_quote($text, '/').'/u', $component, $matches),
            "No <{$tag}> rendering \"{$text}\" was found.",
        );

        preg_match_all('/([:@]?[\w.-]+)="([^"]*)"/', $matches[1], $attributes, PREG_SET_ORDER);

        $attributesByName = [];

        foreach ($attributes as $attribute) {
            $attributesByName[$attribute[1]] = $attribute[2];
        }

        return $attributesByName;
    }

    public function test_station_creation_link_is_gated_by_the_create_station_ability(): void
    {
        $attributes = $this->attributesOfTagContaining($this->sidebar(), 'Link', '+ Nouvel espace de station');

        $this->assertArrayHasKey('v-if', $attributes);
        $this->assertStringContainsString('can.createStation', $attributes['v-if']);
        $this->assertStringContainsString('stationCreateUrl', $attributes['v-if']);
        $this->assertSame('stationCreateUrl', $attributes[':href'] ?? null);
        $this->assertContains('group-data-[collapsible=icon]:hidden', preg_split('/\s+/', $attributes['class'] ?? ''));
    }

    public function test_station_create_url_comes_from_the_shared_navigation_prop(): void
    {
        $component = $this->sidebar();

        $this->assertStringContainsString('page.props.navigation.stationCreateUrl', $component);
        $this->assertStringNotContainsString("from '@/routes/stations'", $component);
        $this->assertStringNotContainsString('membership?.is_owner', $component);
    }

    public function test_station_switcher_is_a_native_select_hidden_when_collapsed(): void
    {
        $component = $this->sidebar();

        $this->assertMatchesRegularExpression('/<label\s[^>]*v-if="stations\.length"/', $component);
        $this->assertStringContainsString('Station active', $component);
        $this->assertStringContainsString('@update:model-value="changeStation"', $component);
        $this->assertStringContainsString("import { NativeSelect } from '@/components/ui/native-select';", $component);
        $this->assertStringNotContainsString('<select', $component);
        $this->assertStringContainsString('switchMethod(stationId).url', $component);
        $this->assertStringContainsString("import { switchMethod } from '@/actions/App/Http/Controllers/StationController';", $component);
        $this->assertStringNotContainsString('`/stations/', $component);

        $this->assertSame(1, preg_match('/<label\s([^>]*)v-if="stations\.length"([^>]*)>/', $component, $label));
        $this->assertContains('group-data-[collapsible=icon]:hidden', preg_split('/[\s"]+/', $label[1].' '.$label[2]));
    }

    public function test_station_switcher_is_a_phone_sized_target_that_shows_the_active_station_again_after_a_refused_switch(): void
    {
        $component = $this->sidebar();

        $this->assertSame(1, preg_match('/<NativeSelect\b([^>]*)>/', $component, $select));
        $classes = preg_split('/\s+/', $this->attributeValue($select[1], 'class'));
        // 44px touch target and 16px text on phones (no iOS zoom on focus), compact from md up.
        $this->assertContains('min-h-11', $classes);
        $this->assertContains('text-base', $classes);
        $this->assertContains('md:min-h-9', $classes);
        $this->assertContains('md:text-sm', $classes);
        $this->assertSame('selectedStationId', $this->attributeValue($select[1], ':model-value'));
        $this->assertMatchesRegularExpression('/onFinish: \(\) => \{\s+selectedStationId\.value = activeStation\.value\?\.id;/', $component);
    }

    private function attributeValue(string $attributes, string $name): string
    {
        $this->assertSame(1, preg_match('/(?:^|\s)'.preg_quote($name, '/').'="([^"]*)"/', $attributes, $match), "No {$name} attribute.");

        return $match[1];
    }

    public function test_material_navigation_uses_explicit_groups_built_on_the_server(): void
    {
        $component = $this->sidebar();

        $this->assertStringContainsString('page.props.navigation.material', $component);
        $this->assertStringContainsString("materialItems('workspace')", $component);
        $this->assertStringContainsString("materialItems('administration')", $component);
        $this->assertStringContainsString(':items="administrationItems"', $component);
        $this->assertStringNotContainsString('item.icon !== Users', $component);
    }
}
