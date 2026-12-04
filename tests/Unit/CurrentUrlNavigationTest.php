<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CurrentUrlNavigationTest extends TestCase
{
    public function test_navigation_targets_are_compared_by_pathname_without_query_parameters(): void
    {
        $composable = file_get_contents(
            dirname(__DIR__, 2).'/resources/js/composables/useCurrentUrl.ts',
        );

        $this->assertIsString($composable);

        preg_match(
            '/function isCurrentUrl[\s\S]*?(?=\n    function isCurrentOrParentUrl)/',
            $composable,
            $matches,
        );

        $isCurrentUrl = $matches[0] ?? null;

        $this->assertIsString($isCurrentUrl);
        $this->assertStringContainsString('new URL(', $isCurrentUrl);
        $this->assertStringContainsString('urlString,', $isCurrentUrl);
        $this->assertStringContainsString('return comparePath(absoluteUrl.pathname);', $isCurrentUrl);
        $this->assertStringNotContainsString("if (!urlString.startsWith('http'))", $isCurrentUrl);
    }
}
