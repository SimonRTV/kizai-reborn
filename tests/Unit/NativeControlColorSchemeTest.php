<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class NativeControlColorSchemeTest extends TestCase
{
    public function test_native_controls_follow_the_application_appearance_instead_of_the_operating_system(): void
    {
        $stylesheet = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertIsString($stylesheet);

        $this->assertMatchesRegularExpression('/\nhtml \{\s*color-scheme: light;\s*\}/', $stylesheet);
        $this->assertMatchesRegularExpression('/\nhtml\.dark \{\s*color-scheme: dark;\s*\}/', $stylesheet);
    }

    public function test_the_dark_color_scheme_is_declared_after_the_light_default(): void
    {
        $stylesheet = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertIsString($stylesheet);

        $lightRule = strpos($stylesheet, "\nhtml {\n    color-scheme: light;");
        $darkRule = strpos($stylesheet, "\nhtml.dark {\n    color-scheme: dark;");

        $this->assertIsInt($lightRule);
        $this->assertIsInt($darkRule);
        $this->assertGreaterThan($lightRule, $darkRule);
    }
}
