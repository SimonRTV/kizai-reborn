<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class StationCreateLayoutTest extends TestCase
{
    private function component(): string
    {
        $component = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/stations/Create.vue');

        $this->assertIsString($component);

        return $component;
    }

    /**
     * Class tokens of the first opening tag with this name (order-insensitive).
     *
     * @return list<string>
     */
    private function classTokens(string $component, string $tag): array
    {
        $this->assertSame(
            1,
            preg_match('/<'.$tag.'\s[^>]*?\bclass="([^"]*)"/s', $component, $matches),
            "No <{$tag}> with a class attribute was found.",
        );

        return preg_split('/\s+/', trim($matches[1])) ?: [];
    }

    public function test_station_create_header_sits_flush_with_the_card_edge(): void
    {
        $component = $this->component();
        $cardTokens = $this->classTokens($component, 'Card');
        $headerTokens = $this->classTokens($component, 'CardHeader');

        foreach (['gap-0', 'py-0'] as $token) {
            $this->assertContains($token, $cardTokens);
        }

        foreach (['bg-kizai-deep-jade', 'p-6', 'md:p-8'] as $token) {
            $this->assertContains($token, $headerTokens);
        }
    }

    public function test_station_create_page_leaves_the_title_to_the_server(): void
    {
        $this->assertStringNotContainsString('<Head', $this->component());
    }

    public function test_station_create_page_has_one_top_level_heading_outside_card_title(): void
    {
        $component = $this->component();

        $this->assertSame(1, substr_count($component, '<PageHeader'));
        $this->assertSame(0, substr_count($component, '<h1'));
        $this->assertStringNotContainsString('<CardTitle', $component);
    }

    public function test_station_settings_page_uses_the_template_page_header(): void
    {
        $settings = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/stations/Settings.vue');

        $this->assertIsString($settings);
        $this->assertStringContainsString('<PageHeader', $settings);
        $this->assertStringContainsString('title="Paramètres de la station"', $settings);
        $this->assertStringNotContainsString('<Head', $settings);
    }
}
