<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CatalogImageLayoutTest extends TestCase
{
    public function test_photos_and_missing_image_placeholders_share_a_square_frame(): void
    {
        $component = file_get_contents(dirname(__DIR__, 2).'/resources/js/components/material/CatalogImage.vue');

        $this->assertMatchesRegularExpression('/<template>\s*<div\s+class="[^"]*\baspect-square\b/', $component);
        $this->assertMatchesRegularExpression('/<img\b[^>]*class="[^"]*\bobject-cover\b/', $component);
    }

    public function test_catalogs_details_and_upload_previews_use_the_shared_image_ratio(): void
    {
        foreach (['pages/equipment/Index.vue', 'pages/kits/Index.vue', 'pages/equipment/Show.vue', 'components/equipment/CatalogImageField.vue'] as $path) {
            $component = file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$path);

            $this->assertStringContainsString('<CatalogImage', $component, $path);
            $this->assertDoesNotMatchRegularExpression('/<CatalogImage\b[^>]*\baspect-/', $component, $path);
            $this->assertDoesNotMatchRegularExpression("/previewClass:\\s*'[^']*\\baspect-/", $component, $path);
        }
    }
}
