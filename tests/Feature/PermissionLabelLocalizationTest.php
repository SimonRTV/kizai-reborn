<?php

namespace Tests\Feature;

use App\Actions\Permissions\DiscoverPolicyPermissions;
use App\Policies\StationPolicy;
use Illuminate\Support\Str;
use Tests\TestCase;

class PermissionLabelLocalizationTest extends TestCase
{
    public function test_the_station_administration_permission_is_labelled_in_french(): void
    {
        $permission = app(DiscoverPolicyPermissions::class)->handle()->find(StationPolicy::ADMINISTER);

        $this->assertSame('Administrer', $permission['label'] ?? null);
        $this->assertSame('Stations', $permission['group_label'] ?? null);
        $this->assertTrue($permission['sensitive'] ?? false);
        $this->assertStringContainsString('nommer un propriétaire', (string) ($permission['description'] ?? ''));
    }

    public function test_every_policy_permission_has_a_french_label_group_and_description(): void
    {
        /** @var array<string, string> $translations */
        $translations = json_decode((string) file_get_contents(lang_path('fr.json')), true, flags: JSON_THROW_ON_ERROR);
        $permissions = app(DiscoverPolicyPermissions::class)->handle()->permissions;

        $this->assertNotEmpty($permissions);

        foreach ($permissions as $name => $definition) {
            $action = Str::of(Str::afterLast($name, '.'))->replace('_', ' ')->headline()->toString();
            $group = Str::of(Str::before($name, '.'))->replace('_', ' ')->headline()->toString();

            $this->assertArrayHasKey($action, $translations, "The action label of {$name} ('{$action}') has no French translation.");
            $this->assertArrayHasKey($group, $translations, "The group label of {$name} ('{$group}') has no French translation.");
            $this->assertSame($translations[$action], $definition['label']);
            $this->assertSame($translations[$group], $definition['group_label']);
            $this->assertDoesNotMatchRegularExpression(
                '/^(Manage|View|Create|Update|Delete|Allows) /',
                $definition['description'],
                "The description of {$name} is not in French.",
            );
        }
    }
}
