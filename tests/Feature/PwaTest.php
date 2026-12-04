<?php

namespace Tests\Feature;

use App\Actions\ApplicationSettings\FaviconSettings;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PwaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_web_manifest_exposes_the_installable_app_metadata(): void
    {
        $this->get(route('web-manifest'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('description', 'Réservations, remises et inventaires du matériel.')
            ->assertJsonPath('start_url', '/dashboard')
            ->assertJsonPath('scope', '/')
            ->assertJsonPath('lang', 'fr-CH')
            ->assertJsonPath('display', 'standalone')
            ->assertJsonPath('shortcuts', [
                ['name' => 'Scanner et sortir', 'short_name' => 'Scanner', 'url' => '/checkouts/create'],
                ['name' => 'Inventaires physiques', 'short_name' => 'Inventaires', 'url' => '/inventory-audits'],
            ]);
    }

    public function test_the_default_theme_and_splash_colours_are_kizai_jade(): void
    {
        $this->assertSame('#173f37', FaviconSettings::DEFAULT_THEME_COLOR);
        $this->assertSame('#173f37', FaviconSettings::DEFAULT_BACKGROUND_COLOR);

        $this->get(route('web-manifest'))
            ->assertOk()
            ->assertJsonPath('theme_color', '#173f37')
            ->assertJsonPath('background_color', '#173f37');

        $this->withoutVite()
            ->get(route('login'))
            ->assertOk()
            ->assertSee('name="theme-color" content="#173f37"', false)
            ->assertDontSee('#ff2d20', false);

        $this->assertStringContainsString(
            '<meta name="theme-color" content="'.FaviconSettings::DEFAULT_THEME_COLOR.'"',
            (string) file_get_contents(public_path('offline.html')),
        );
    }

    public function test_the_app_ships_with_the_kizai_name_and_brand_assets(): void
    {
        $this->assertMatchesRegularExpression('/^APP_NAME=Kizai$/m', (string) file_get_contents(base_path('.env.example')));
        $this->assertSame('Kizai', config('app.name'));
        $this->get(route('web-manifest'))->assertJsonPath('name', 'Kizai')->assertJsonPath('short_name', 'Kizai');

        $favicon = $this->publicFile('favicon.svg');
        $this->assertStringContainsString('M37.6 15.8a16 16 0 1 0 0 16.4', $favicon);
        $this->assertStringContainsString('#cd6d4c', $favicon);
        $this->assertStringNotContainsString('#ff2d20', $favicon);

        $logoIcon = (string) file_get_contents(resource_path('js/components/AppLogoIcon.vue'));
        $this->assertStringContainsString('M37.6 15.8a16 16 0 1 0 0 16.4', $logoIcon);
        $this->assertStringContainsString('v-if="iconUrl"', $logoIcon);

        foreach (['web-app-manifest-192x192.png' => 192, 'web-app-manifest-512x512.png' => 512, 'favicon-96x96.png' => 96, 'apple-touch-icon.png' => 180] as $icon => $size) {
            $dimensions = getimagesize(public_path($icon));
            $this->assertIsArray($dimensions);
            $this->assertSame([$size, $size], [$dimensions[0], $dimensions[1]]);
        }
    }

    public function test_pages_expose_the_installable_web_app_meta_tags(): void
    {
        $this->withoutVite();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('rel="manifest" href="'.route('web-manifest').'"', false)
            ->assertSee('name="mobile-web-app-capable" content="yes"', false)
            ->assertSee('name="apple-mobile-web-app-capable" content="yes"', false)
            ->assertSee('name="apple-mobile-web-app-status-bar-style" content="default"', false);
    }

    public function test_manifest_shortcuts_point_to_the_checkout_scanner_and_inventory_audits(): void
    {
        $this->assertSame(route('dashboard', absolute: false), '/dashboard');
        $this->assertSame([
            ['name' => 'Scanner et sortir', 'short_name' => 'Scanner', 'url' => route('checkouts.create', absolute: false)],
            ['name' => 'Inventaires physiques', 'short_name' => 'Inventaires', 'url' => route('inventory-audits.index', absolute: false)],
        ], app(FaviconSettings::class)->manifestShortcuts());
        $this->assertSame('/checkouts/create', route('checkouts.create', absolute: false));
        $this->assertSame('/inventory-audits', route('inventory-audits.index', absolute: false));
    }

    public function test_the_service_worker_precaches_the_template_icons_and_the_offline_page(): void
    {
        $serviceWorker = $this->publicFile('sw.js');

        foreach (['/offline.html', '/favicon.ico', '/favicon.svg', '/favicon-96x96.png', '/apple-touch-icon.png', '/web-app-manifest-192x192.png', '/web-app-manifest-512x512.png'] as $asset) {
            $this->assertStringContainsString("'{$asset}'", $serviceWorker);
            $this->assertFileExists(public_path(ltrim($asset, '/')));
        }

        $this->assertStringNotContainsString('manifest.webmanifest', $serviceWorker);
        $this->assertStringNotContainsString('pwa-icon', $serviceWorker);
        $this->assertStringContainsString("request.mode === 'navigate'", $serviceWorker);
        $this->assertStringContainsString("url.pathname.startsWith('/build/')", $serviceWorker);
        $this->assertStringContainsString("request.method !== 'GET'", $serviceWorker);
        $this->assertFileDoesNotExist(public_path('manifest.webmanifest'));
        $this->assertFileDoesNotExist(public_path('robots.txt'));
    }

    public function test_the_offline_page_is_a_self_contained_french_page(): void
    {
        $offline = $this->publicFile('offline.html');

        $this->assertStringContainsString('<html lang="fr">', $offline);
        $this->assertStringContainsString('<title>Kizai — Hors ligne</title>', $offline);
        $this->assertStringContainsString('Kizai est hors ligne', $offline);
        $this->assertStringContainsString('Reconnectez-vous pour les faire valider par la station.', $offline);
        $this->assertDoesNotMatchRegularExpression('/<(link|script)\b[^>]*(href|src)=/i', $offline);
    }

    public function test_the_app_entry_registers_the_service_worker_in_production_only(): void
    {
        $entry = (string) file_get_contents(resource_path('js/app.ts'));

        $this->assertMatchesRegularExpression(
            "/if\s*\(\s*'serviceWorker' in navigator\s*&&\s*import\.meta\.env\.PROD\s*\)\s*\{[^}]*navigator\.serviceWorker\.register\('\/sw\.js'\)/s",
            $entry,
        );
    }

    private function publicFile(string $name): string
    {
        $path = public_path($name);
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
