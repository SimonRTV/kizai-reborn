<?php

namespace Tests\Feature;

use App\Actions\Permissions\DiscoverPolicyPermissions;
use App\Models\User;
use App\Notifications\UserPasswordSetup;
use App\Policies\PagePolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_application_uses_french_locales(): void
    {
        $this->assertSame('fr', app()->getLocale());
        $this->assertSame('fr', config('app.fallback_locale'));
        $this->assertSame('fr_CH', config('app.faker_locale'));
    }

    public function test_pages_are_rendered_in_french(): void
    {
        $this->withoutVite();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<html lang="fr"', false);
    }

    public function test_framework_messages_are_translated_into_french(): void
    {
        $this->assertSame('Le champ nom est obligatoire.', __('validation.required', ['attribute' => 'nom']));
        $this->assertSame(
            'Nous vous avons envoyé le lien de réinitialisation du mot de passe par e-mail.',
            __('passwords.sent'),
        );
    }

    public function test_material_validation_attributes_are_in_french(): void
    {
        $validator = Validator::make([], [
            'asset_tag' => ['required'],
            'responsible_user_id' => ['required'],
            'starts_at' => ['required'],
        ]);

        $this->assertSame('Le champ identifiant d’actif est obligatoire.', $validator->errors()->first('asset_tag'));
        $this->assertSame('Le champ personne responsable est obligatoire.', $validator->errors()->first('responsible_user_id'));
        $this->assertSame('Le champ date de début est obligatoire.', $validator->errors()->first('starts_at'));
    }

    public function test_validation_messages_and_attributes_are_in_french(): void
    {
        $validator = Validator::make([], [
            'email' => ['required'],
        ]);

        $this->assertSame(
            'Le champ adresse e-mail est obligatoire.',
            $validator->errors()->first('email'),
        );
    }

    public function test_application_and_permission_messages_are_in_french(): void
    {
        $permission = app(DiscoverPolicyPermissions::class)
            ->handle()
            ->find(PagePolicy::UPDATE);

        $this->assertSame('La page a été créée.', __('Page created.'));
        $this->assertSame('Modifier', $permission['label'] ?? null);
        $this->assertSame(
            'Modifier les pages existantes.',
            $permission['description'] ?? null,
        );
    }

    public function test_account_setup_notification_is_in_french(): void
    {
        $user = User::factory()->make(['email' => 'marie@example.com']);
        $message = (new UserPasswordSetup('token', invitation: true))
            ->toMail($user);

        $this->assertSame('Configurer votre compte', $message->subject);
        $this->assertSame('Bienvenue !', $message->greeting);
        $this->assertSame('Configurer le compte', $message->actionText);
        $this->assertContains(
            'Un compte a été créé pour vous. Utilisez le bouton ci-dessous pour choisir votre mot de passe.',
            $message->introLines,
        );
    }
}
