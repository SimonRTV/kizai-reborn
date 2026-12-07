<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class DateInputStyleTest extends TestCase
{
    public function test_native_date_fields_shrink_to_their_container_on_ios(): void
    {
        $styles = (string) file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertMatchesRegularExpression(
            "/@supports \(-webkit-touch-callout: none\) \{\s*input:is\([^)]*'date'[^)]*'datetime-local'[^)]*\)\s*\{\s*-webkit-appearance: none;/",
            $styles,
        );
    }
}
