<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class NativeSelectStyleTest extends TestCase
{
    public function test_native_single_selects_share_an_inset_vertically_centered_chevron(): void
    {
        $stylesheet = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertIsString($stylesheet);

        foreach ([
            'select:not([multiple]):not([size]):not(.appearance-none)',
            'appearance: none;',
            'background-position: right 0.75rem center;',
            'background-repeat: no-repeat;',
            'background-size: 1rem 1rem;',
            'padding-right: 2.5rem;',
            '.dark select:not([multiple]):not([size]):not(.appearance-none)',
            'select.text-white:not([multiple]):not([size]):not(.appearance-none)',
            '@media (forced-colors: active)',
            'appearance: auto;',
        ] as $expected) {
            $this->assertStringContainsString($expected, $stylesheet);
        }
    }

    public function test_the_chevron_rule_follows_the_admin_workspace_select_background(): void
    {
        $stylesheet = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertIsString($stylesheet);

        $workspaceRule = strpos($stylesheet, '.admin-workspace .admin-page select:not([data-slot])');
        $chevronRule = strpos($stylesheet, "\nselect:not([multiple]):not([size]):not(.appearance-none) {");

        $this->assertIsInt($workspaceRule);
        $this->assertIsInt($chevronRule);
        $this->assertGreaterThan($workspaceRule, $chevronRule, 'The chevron must be declared after the workspace `background` shorthand.');
    }

    public function test_kizai_brand_tokens_and_view_transitions_are_defined(): void
    {
        $stylesheet = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertIsString($stylesheet);

        foreach ([
            '--color-kizai-deep-jade: #014548;',
            '--color-kizai-jade: #0b6165;',
            '--color-kizai-soft-jade: #96c2b6;',
            '--color-kizai-terracotta: #cd6d4c;',
            '--color-kizai-mustard: #d6a25c;',
            '--color-kizai-pale-mustard: #f3cb7f;',
            '--color-kizai-charcoal: #222829;',
            '--color-kizai-cream: #faf7f5;',
            '--color-kizai-border: #e7e2dd;',
            '::view-transition-old(root)',
            'animation-name: inertia-page-enter;',
            '@media (prefers-reduced-motion: reduce)',
        ] as $expected) {
            $this->assertStringContainsString($expected, $stylesheet);
        }

        $this->assertStringNotContainsString('kizai-amber', $stylesheet);
    }
}
