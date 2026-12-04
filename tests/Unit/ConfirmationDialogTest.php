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
 * Destructive material actions confirm through the template dialogs, never through native prompts.
 */
class ConfirmationDialogTest extends TestCase
{
    private const NATIVE_CONFIRM_PATTERN = '/\bwindow\.confirm\s*\(|(?<![\w.])confirm\s*\(/';

    /**
     * @var list<string>
     */
    private const KIZAI_DIRECTORIES = [
        'pages/equipment',
        'pages/kits',
        'pages/reservations',
        'pages/checkouts',
        'pages/stations',
        'pages/invitations',
        'pages/issues',
        'pages/inventory-audits',
        'pages/ledger',
        'pages/qr-labels',
        'components/material',
        'components/scanning',
        'components/equipment',
        'components/kits',
        'components/reservations',
        'components/checkouts',
        'components/condition-reports',
        'components/ledger',
        'components/issues',
        'components/inventory-audits',
        'components/stations',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function confirmationPages(): array
    {
        return [
            'equipment show' => ['equipment/Show.vue'],
            'kits index' => ['kits/Index.vue'],
            'reservation show' => ['reservations/Show.vue'],
            'station settings' => ['stations/Settings.vue'],
        ];
    }

    #[DataProvider('confirmationPages')]
    public function test_destructive_actions_use_alert_dialogs_instead_of_native_confirms(string $page): void
    {
        $component = $this->read($this->resourcePath('pages/'.$page));

        $usesAlertDialog = str_contains($component, "from '@/components/ui/alert-dialog'");
        $usesConfirmationAction = preg_match('/import\s*\{[^}]*\bConfirmationAction\b[^}]*\}\s*from\s*\'@\/components\/application\'/', $component) === 1
            && str_contains($component, '<ConfirmationAction');

        $this->assertTrue(
            $usesAlertDialog || $usesConfirmationAction,
            "{$page} must confirm destructive actions with the alert dialog or ConfirmationAction.",
        );
        $this->assertDoesNotMatchRegularExpression(self::NATIVE_CONFIRM_PATTERN, $component);
    }

    public function test_kizai_frontend_source_does_not_use_native_confirmation_prompts(): void
    {
        $nativeConfirmFiles = [];
        $scannedFiles = 0;

        foreach ($this->kizaiSourceFiles() as $path) {
            $scannedFiles++;

            if (preg_match(self::NATIVE_CONFIRM_PATTERN, $this->read($path)) === 1) {
                $nativeConfirmFiles[] = str_replace($this->resourcePath(''), '', $path);
            }
        }

        $this->assertGreaterThan(40, $scannedFiles, 'The Kizai source scan found too few files.');
        $this->assertSame([], $nativeConfirmFiles);
    }

    public function test_the_native_confirm_pattern_matches_native_calls_only(): void
    {
        $this->assertMatchesRegularExpression(self::NATIVE_CONFIRM_PATTERN, "if (window.confirm('Supprimer ?')) {}");
        $this->assertMatchesRegularExpression(self::NATIVE_CONFIRM_PATTERN, "if (confirm('Supprimer ?')) {}");
        $this->assertDoesNotMatchRegularExpression(self::NATIVE_CONFIRM_PATTERN, 'dialog.confirm()');
        $this->assertDoesNotMatchRegularExpression(self::NATIVE_CONFIRM_PATTERN, 'function confirmRemoval(): void {}');
        $this->assertDoesNotMatchRegularExpression(self::NATIVE_CONFIRM_PATTERN, 'const needsConfirm = true;');
    }

    /**
     * @return list<string>
     */
    private function kizaiSourceFiles(): array
    {
        $files = [$this->resourcePath('pages/Dashboard.vue')];

        foreach (self::KIZAI_DIRECTORIES as $directory) {
            $path = $this->resourcePath($directory);

            if (! is_dir($path)) {
                continue;
            }

            /** @var iterable<SplFileInfo> $iterator */
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile() && in_array($file->getExtension(), ['ts', 'vue'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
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
