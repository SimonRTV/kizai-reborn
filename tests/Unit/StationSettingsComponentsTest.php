<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class StationSettingsComponentsTest extends TestCase
{
    private function source(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/'.$path);

        $this->assertIsString($source, $path);

        return $source;
    }

    /**
     * @return list<string>
     */
    private function stationSources(): array
    {
        $root = dirname(__DIR__, 2).'/resources/js/';
        $files = [
            ...(glob($root.'components/stations/*.vue') ?: []),
            ...(glob($root.'pages/stations/*.vue') ?: []),
            ...(glob($root.'pages/invitations/*.vue') ?: []),
        ];

        $this->assertNotEmpty($files);

        return $files;
    }

    public function test_station_forms_never_bind_a_native_control_with_a_one_way_value(): void
    {
        foreach ($this->stationSources() as $file) {
            $source = (string) file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression('/<select\b/', $source, $file.' must use NativeSelect.');
            $this->assertDoesNotMatchRegularExpression('/<(input|textarea|NativeSelect)\b[^>]*\s:value=/s', $source, $file.' resets a control on re-render.');
        }
    }

    public function test_member_roles_and_location_types_keep_their_selection_in_state(): void
    {
        $memberRow = $this->source('resources/js/components/stations/StationMemberRow.vue');
        $locations = $this->source('resources/js/components/stations/StationLocationsPanel.vue');
        $colorField = $this->source('resources/js/components/stations/StationCategoryColorField.vue');
        $editor = $this->source('resources/js/components/stations/StationDirectoryForm.vue');

        $this->assertStringContainsString('<NativeSelect', $memberRow);
        $this->assertStringContainsString(':default-value="member.role"', $memberRow);
        $this->assertStringContainsString('location?.type ?? locationTypes[0]?.value', $locations);
        $this->assertStringContainsString('v-model="isActive"', $editor);
        $this->assertStringContainsString('v-model="color"', $colorField);
        $this->assertStringContainsString('v-model="picker"', $colorField);
    }

    public function test_the_timezone_is_a_select_fed_by_the_server_list(): void
    {
        $select = $this->source('resources/js/components/stations/TimezoneSelect.vue');

        $this->assertStringContainsString('timezones: string[]', $select);
        $this->assertStringContainsString('<NativeSelect', $select);
        $this->assertStringContainsString('<optgroup', $select);

        foreach (['resources/js/pages/stations/Create.vue', 'resources/js/components/stations/StationIdentityForm.vue'] as $path) {
            $source = $this->source($path);

            $this->assertStringContainsString('<TimezoneSelect', $source, $path);
            $this->assertStringContainsString(':timezones="timezones"', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/<Input\b[^>]*name="timezone"/s', $source, $path);
        }
    }

    public function test_the_invitation_form_states_the_configured_validity_in_french(): void
    {
        $panel = $this->source('resources/js/components/stations/StationTeamPanel.vue');

        $this->assertStringContainsString('invitationExpiryDays: number', $panel);
        $this->assertStringContainsString('Envoyer l’invitation valable {{ invitationValidity }}', $panel);
        $this->assertStringNotContainsString('7 jours', $panel);
        $this->assertStringNotContainsString('crew@example.com', $panel);
        $this->assertStringContainsString('placeholder="prenom.nom@exemple.ch"', $panel);
        $this->assertStringContainsString('Invitations en attente', $panel);
        $this->assertStringContainsString('Invitations expirées', $panel);
    }

    public function test_invitations_can_be_resent_and_expired_ones_are_marked(): void
    {
        $row = $this->source('resources/js/components/stations/StationInvitationRow.vue');
        $settings = $this->source('resources/js/pages/stations/Settings.vue');

        $this->assertStringContainsString('Renvoyer', $row);
        $this->assertStringContainsString('v-if="invitation.can_resend"', $row);
        $this->assertStringContainsString('Expirée', $row);
        $this->assertStringContainsString('StationInvitationController.resend(invitation.id)', $settings);
        $this->assertStringContainsString('errors.invitation', $settings);
    }

    public function test_locations_and_categories_show_their_usage_and_confirm_deactivation(): void
    {
        $locations = $this->source('resources/js/components/stations/StationLocationsPanel.vue');
        $categories = $this->source('resources/js/components/stations/StationCategoriesPanel.vue');
        $editor = $this->source('resources/js/components/stations/StationDirectoryForm.vue');

        foreach ([$locations, $categories] as $panel) {
            $this->assertStringContainsString('EquipmentItemController.index(', $panel);
            $this->assertStringContainsString('canViewEquipment &&', $panel);
            $this->assertStringContainsString('items_count', $panel);
            $this->assertStringContainsString(':deactivation-description="deactivationDescription(', $panel);
        }

        $this->assertStringContainsString('location: location.id', $locations);
        $this->assertStringContainsString('category: category.id', $categories);
        $this->assertStringContainsString('name="notes"', $locations);
        $this->assertStringContainsString('kits_count', $locations);
        $this->assertStringContainsString('Désactiver cet emplacement ?', $locations);
        $this->assertStringContainsString('Désactiver cette catégorie ?', $categories);
        $this->assertStringContainsString(':on-before="confirmBeforeDeactivation"', $editor);
        $this->assertStringContainsString('<ConfirmationAction', $editor);
    }

    public function test_station_directories_filter_the_list_and_open_one_editor_on_demand(): void
    {
        $directory = $this->source('resources/js/components/stations/StationDirectory.vue');

        $this->assertStringContainsString('v-model="query"', $directory);
        $this->assertStringContainsString('v-model="status"', $directory);
        $this->assertStringContainsString('v-model="type"', $directory);
        $this->assertStringContainsString(':entries="results"', $directory);
        $this->assertStringContainsString('<Dialog v-model:open="open">', $directory);
        $this->assertStringContainsString('@close-auto-focus="restoreFocus"', $directory);

        foreach (['StationLocationsPanel', 'StationCategoriesPanel'] as $component) {
            $panel = $this->source("resources/js/components/stations/{$component}.vue");
            $this->assertStringContainsString('<StationDirectory', $panel);
            $this->assertStringContainsString('#editor=', $panel);
            $this->assertStringContainsString('.store.form()', $panel);
            $this->assertStringContainsString('.update.form(', $panel);
        }
    }

    public function test_locations_and_categories_have_their_own_settings_pages(): void
    {
        $settings = $this->source('resources/js/pages/stations/Settings.vue');
        $locations = $this->source('resources/js/pages/stations/Locations.vue');
        $categories = $this->source('resources/js/pages/stations/Categories.vue');
        $navigation = $this->source('resources/js/components/stations/StationSettingsNav.vue');

        $this->assertStringNotContainsString('StationLocationsPanel', $settings);
        $this->assertStringNotContainsString('StationCategoriesPanel', $settings);
        $this->assertStringContainsString('<StationLocationsPanel', $locations);
        $this->assertStringContainsString('<StationCategoriesPanel', $categories);

        foreach ([$settings, $locations, $categories] as $page) {
            $this->assertStringContainsString('<PageHeader', $page);
            $this->assertStringContainsString('<StationSettingsNav :sections="sections" />', $page);
            $this->assertStringNotContainsString('<Head', $page);
        }

        $this->assertStringContainsString("isCurrentUrl(section.href) ? 'page' : undefined", $navigation);
        $this->assertStringNotContainsString('isCurrentOrParentUrl', $navigation);
    }

    public function test_the_invitation_page_lets_another_account_sign_out(): void
    {
        $page = $this->source('resources/js/pages/invitations/Show.vue');

        $this->assertStringContainsString('switchAccountUrl: string | null', $page);
        $this->assertStringContainsString(':action="switchAccountUrl"', $page);
        $this->assertStringContainsString('Se déconnecter et changer de compte', $page);
        $this->assertStringContainsString('{{ currentEmail }}', $page);
        $this->assertStringNotContainsString('<Head', $page);
    }

    public function test_the_example_environment_disables_registration_and_enables_auto_join(): void
    {
        $environment = $this->source('.env.example');

        $this->assertMatchesRegularExpression('/^FORTIFY_REGISTRATION_ENABLED=false$/m', $environment);
        $this->assertMatchesRegularExpression('/^STATIONS_AUTO_JOIN=true$/m', $environment);
    }

    public function test_the_demo_image_seeder_tolerates_a_failed_glob(): void
    {
        $seeder = $this->source('database/seeders/DemoImageSeeder.php');

        $this->assertStringContainsString("glob(public_path('images/demo-avatars/*.webp')) ?: []", $seeder);
    }
}
