<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordResetCode;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_request_page_renders_the_email_form(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertViewIs('auth.password-reset')
            ->assertSee('Mot de passe oublié ?')
            ->assertSee('Envoyer le code')
            ->assertSee('action="'.route('password.email').'"', false);
    }

    public function test_requesting_a_code_sends_the_email_and_prefills_the_reset_form(): void
    {
        Notification::fake();

        $user = $this->user('code@mail.test');

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('status', 'Si ce compte existe, un code de réinitialisation a été envoyé par e-mail.')
            ->assertSessionHas('password_reset_email', $user->email);

        $this->assertDatabaseHas('otp_codes', [
            'identifier' => $user->id,
            'purpose' => 'password_reset',
        ]);

        Notification::assertSentTo($user, PasswordResetCode::class);

        $this->get(route('password.reset'))
            ->assertOk()
            ->assertSee('value="'.$user->email.'"', false);
    }

    public function test_requesting_a_code_for_an_unknown_email_keeps_the_same_message(): void
    {
        Notification::fake();

        $this->post(route('password.email'), ['email' => 'inconnu@mail.test'])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('status', 'Si ce compte existe, un code de réinitialisation a été envoyé par e-mail.');

        $this->assertDatabaseCount('otp_codes', 0);
    }

    public function test_requesting_a_code_validates_the_email(): void
    {
        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => 'pas-un-email'])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors(['email' => 'Veuillez saisir une adresse e-mail valide.']);
    }

    public function test_user_can_reset_the_password_from_the_web_form(): void
    {
        $user = $this->user('reset@mail.test');
        $code = app(AuthService::class)->forgotPassword($user->email)['code'];

        $this->post(route('password.update'), [
            'email' => $user->email,
            'code' => $code,
            'password' => 'nouveau-mot-de-passe',
            'password_confirmation' => 'nouveau-mot-de-passe',
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Votre mot de passe a été réinitialisé. Connectez-vous.');

        $this->assertTrue(Hash::check('nouveau-mot-de-passe', $user->fresh()->password));
    }

    public function test_an_invalid_code_returns_a_french_error_and_keeps_the_email(): void
    {
        $user = $this->user('invalide@mail.test');
        app(AuthService::class)->forgotPassword($user->email);

        $this->from(route('password.reset'))
            ->post(route('password.update'), [
                'email' => $user->email,
                'code' => '000000',
                'password' => 'nouveau-mot-de-passe',
                'password_confirmation' => 'nouveau-mot-de-passe',
            ])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHasErrors(['code' => 'Le code de réinitialisation est invalide ou expiré.'])
            ->assertSessionHasInput('email', $user->email);
    }

    private function user(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }
}
