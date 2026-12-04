<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class ProductionErrorHandlingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        app()->detectEnvironment(fn (): string => 'testing');

        parent::tearDown();
    }

    public function test_production_refuses_sqlite_because_booking_locks_require_row_level_support(): void
    {
        $connection = config('database.default');

        app()->detectEnvironment(fn (): string => 'production');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.driver' => 'sqlite']);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Kizai production requires a database with row-level locking.');

            (new AppServiceProvider(app()))->boot();
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
            config(['database.default' => $connection]);
        }
    }

    public function test_production_inertia_failures_render_a_usable_error_page(): void
    {
        app()->detectEnvironment(fn (): string => 'production');

        $this->get('/missing-production-page')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Error')
                ->where('status', 404));

        $this->get('/missing-production-page', $this->inertiaHeaders())
            ->assertNotFound()
            ->assertHeader(Header::INERTIA, 'true')
            ->assertJsonPath('component', 'Error')
            ->assertJsonPath('props.status', 404);

        $this->getJson('/api/missing-production-endpoint')
            ->assertNotFound()
            ->assertHeaderMissing(Header::INERTIA)
            ->assertJsonStructure(['message']);
    }

    public function test_production_error_pages_cover_forbidden_and_server_errors_with_localized_titles(): void
    {
        Route::middleware('web')->get('/forbidden-production-page', fn () => abort(403));
        Route::middleware('web')->get('/broken-production-page', fn () => throw new RuntimeException('Boom'));
        Route::middleware('web')->get('/teapot-production-page', fn () => abort(418));

        // Migrate the lazily refreshed database before switching to production (migrations refuse to run there).
        $user = User::factory()->create();

        app()->detectEnvironment(fn (): string => 'production');
        config(['app.debug' => false]);

        $this->actingAs($user)
            ->get('/forbidden-production-page')
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403))
            ->assertSee('Accès interdit', false);

        $this->get('/broken-production-page')
            ->assertStatus(500)
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 500));

        $this->get('/teapot-production-page')->assertStatus(418)->assertDontSee('"component":"Error"', false);
    }

    public function test_the_not_found_copy_is_neutral_for_public_and_material_pages(): void
    {
        $errorPage = (string) file_get_contents(resource_path('js/pages/Error.vue'));

        $this->assertStringContainsString("title: 'Cette page est introuvable.'", $errorPage);
        $this->assertStringNotContainsString('Cette page de matériel ou cette réservation est introuvable.', $errorPage);
    }

    public function test_error_pages_are_not_used_outside_production(): void
    {
        $this->get('/missing-local-page')
            ->assertNotFound()
            ->assertDontSee('"component":"Error"', false);
    }

    public function test_expired_inertia_sessions_return_safely_with_a_one_time_error_toast(): void
    {
        Route::post('/expired-session-test', fn () => abort(419))->middleware('web');

        $this->from('/dashboard')
            ->withHeader(Header::INERTIA, 'true')
            ->post('/expired-session-test')
            ->assertRedirect('/dashboard')
            ->assertInertiaFlash('toast', [
                'type' => 'error',
                'message' => 'Votre session a expiré. Veuillez réessayer.',
            ]);
    }

    public function test_expired_sessions_without_inertia_keep_the_default_response(): void
    {
        Route::post('/expired-session-plain-test', fn () => abort(419))->middleware('web');

        $this->from('/dashboard')
            ->post('/expired-session-plain-test')
            ->assertStatus(419);
    }

    /**
     * @return array<string, string>
     */
    private function inertiaHeaders(): array
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));

        return [
            Header::INERTIA => 'true',
            Header::VERSION => $version ?? '',
        ];
    }
}
