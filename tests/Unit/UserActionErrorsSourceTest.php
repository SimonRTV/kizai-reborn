<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source guards: the safeguards of the account actions (last administrator, only active owner of a station,
 * open reservations) come back under the `user` error key, which the admin screens must surface.
 */
class UserActionErrorsSourceTest extends TestCase
{
    private function read(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$path);

        $this->assertIsString($source, $path);

        return $source;
    }

    public function test_the_helper_shows_the_user_error_as_an_error_toast(): void
    {
        $helper = $this->read('components/users/userActionErrors.ts');

        $this->assertStringContainsString("import { toast } from 'vue-sonner';", $helper);
        $this->assertStringContainsString('export function showUserActionError(errors: Record<string, string>): void', $helper);
        $this->assertStringContainsString('toast.error(', $helper);
        $this->assertStringContainsString('errors.user ??', $helper);
        $this->assertStringContainsString('Object.values(errors)[0]', $helper);
    }

    /**
     * @return array<string, array{string, list<string>, int}>
     */
    public static function components(): array
    {
        return [
            'UserAccountActions' => ['components/users/UserAccountActions.vue', ['deleteOpen', 'disableOpen', 'securityResetOpen'], 5],
            'UserTableActions' => ['components/users/UserTableActions.vue', ['deleteOpen', 'disableOpen'], 3],
            'DeleteUserButton' => ['components/users/DeleteUserButton.vue', ['isOpen'], 1],
        ];
    }

    /**
     * @param  list<string>  $dialogs
     */
    #[DataProvider('components')]
    public function test_every_account_action_reports_its_refusal(string $path, array $dialogs, int $requests): void
    {
        $component = $this->read($path);

        $this->assertStringContainsString(
            "import { showUserActionError } from '@/components/users/userActionErrors';",
            $component,
        );
        $this->assertSame(
            $requests,
            preg_match_all('/router\.(post|delete)\(/', $component),
            "{$path} sends an unexpected number of requests.",
        );
        $this->assertSame(
            $requests,
            preg_match_all('/onError:/', $component),
            "Every request of {$path} needs an onError handler.",
        );
        $this->assertSame(
            $requests,
            preg_match_all('/showUserActionError(\(errors\)|,)/', $component),
            "Every onError handler of {$path} must show the refusal.",
        );

        foreach ($dialogs as $dialog) {
            $this->assertMatchesRegularExpression(
                '/onError: \(errors\) => \{\s+'.$dialog.'\.value = false;\s+showUserActionError\(errors\);/',
                $component,
                "{$path} must close the {$dialog} confirmation so the refusal is readable.",
            );
        }
    }

    public function test_the_user_pages_render_the_components_that_surface_the_refusals(): void
    {
        $this->assertStringContainsString('<UserAccountActions :user="user" />', $this->read('pages/users/Show.vue'));
        $this->assertStringContainsString('h(UserTableActions, { user: row.original })', $this->read('components/users/userColumns.ts'));
    }

    public function test_the_sidebar_links_to_the_station_administration_for_platform_administrators(): void
    {
        $sidebar = $this->read('components/AppSidebar.vue');

        $this->assertStringContainsString(
            "import { index as stationAdministrationIndex } from '@/actions/App/Http/Controllers/StationAdministrationController';",
            $sidebar,
        );
        $this->assertMatchesRegularExpression(
            "/page\.props\.auth\.can\.administerStations\s+\? \[\s+\{\s+title: 'Stations',\s+href: stationAdministrationIndex\(\),/",
            $sidebar,
        );
        $this->assertStringContainsString('administerStations: boolean;', $this->read('types/auth.ts'));
    }

    public function test_the_station_administration_page_uses_wayfinder_and_controlled_fields(): void
    {
        $page = $this->read('pages/stations/Administration.vue');

        foreach ([
            "from '@/actions/App/Http/Controllers/StationAdministrationController';",
            'assignManager.form(managerStation.id)',
            'archive.url(station.id)',
            'restore.url(station.id)',
            '<NativeSelect',
            'name="user_id"',
            'default-value=""',
            'onError: showError',
            'errors.station ??',
            'Nommer un responsable',
            'Sans responsable actif',
            // Phone layout: the header row disappears and every station becomes a stacked block.
            '<TableHeader class="max-md:hidden">',
            'class="max-md:grid max-md:gap-3 max-md:py-4"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }

        $this->assertStringNotContainsString('<Head', $page);
        $this->assertDoesNotMatchRegularExpression('/<select\b/', $page);
        $this->assertDoesNotMatchRegularExpression('/["\'`]\/stations\//', $page, 'URLs must come from Wayfinder.');
    }
}
