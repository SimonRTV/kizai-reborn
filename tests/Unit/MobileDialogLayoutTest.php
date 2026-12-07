<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Every dialog stays inside the visible phone viewport and scrolls, through the shared components.
 */
class MobileDialogLayoutTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function overlayComponents(): array
    {
        return [
            'dialog' => ['dialog/DialogContent.vue', ['max-h-[calc(100dvh-2rem)]', 'overflow-y-auto']],
            'alert dialog' => ['alert-dialog/AlertDialogContent.vue', ['max-h-[calc(100dvh-2rem)]', 'overflow-y-auto']],
            'sheet' => ['sheet/SheetContent.vue', ['max-h-dvh', 'overflow-y-auto']],
            'popover' => ['popover/PopoverContent.vue', ['max-h-(--reka-popover-content-available-height)', 'overflow-y-auto']],
            'submenu' => ['dropdown-menu/DropdownMenuSubContent.vue', ['max-h-(--reka-dropdown-menu-content-available-height)', 'overflow-y-auto']],
        ];
    }

    /**
     * @param  list<string>  $classes
     */
    #[DataProvider('overlayComponents')]
    public function test_shared_overlays_are_bounded_and_scrollable(string $component, array $classes): void
    {
        $source = $this->read($this->resourcePath('components/ui/'.$component));

        foreach ($classes as $class) {
            $this->assertMatchesRegularExpression('/(?<=[\s\'"])'.preg_quote($class, '/').'(?=[\s\'"])/', $source);
        }
    }

    public function test_dialogs_do_not_override_the_shared_mobile_bounds(): void
    {
        $overrides = [];
        $dialogs = 0;

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->resourcePath(''), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'vue' || str_contains($file->getPathname(), '/components/ui/')) {
                continue;
            }

            preg_match_all('/<(?:Alert)?DialogContent\b[^>]*>/', $this->read($file->getPathname()), $tags);

            foreach ($tags[0] as $tag) {
                $dialogs++;

                if (preg_match('/[\s"\'](?:max-h-|overflow-(?:y-)?(?:hidden|visible|clip))/', $tag) === 1) {
                    $overrides[] = $file->getFilename();
                }
            }
        }

        $this->assertGreaterThan(20, $dialogs, 'The dialog scan found too few dialogs.');
        $this->assertSame([], $overrides);
    }

    private function resourcePath(string $path): string
    {
        return dirname(__DIR__, 2).'/resources/js/'.$path;
    }

    private function read(string $path): string
    {
        $source = file_get_contents($path);

        if (! is_string($source)) {
            throw new RuntimeException("The {$path} source file could not be read.");
        }

        return $source;
    }
}
