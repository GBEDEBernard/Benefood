<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Services\AuthService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Réinitialisation du mot de passe du back-office via le code OTP envoyé par e-mail.
 *
 * Le service métier reste le même que celui de l'API mobile : le code est lié
 * à l'identifiant du compte, ce qui évite d'exposer la présence d'un compte.
 */
class PasswordResetController extends Controller
{
    public function showRequest(): View
    {
        return view('auth.password-reset', ['mode' => 'request']);
    }

    public function sendResetCode(Request $request, AuthService $auth): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ], [
            'email.required' => 'Veuillez saisir votre adresse e-mail.',
            'email.email' => 'Veuillez saisir une adresse e-mail valide.',
            'email.max' => 'Cette adresse e-mail est trop longue.',
        ]);

        $auth->forgotPassword($data['email']);

        return redirect()->route('password.reset')
            ->with('status', 'Si ce compte existe, un code de réinitialisation a été envoyé par e-mail.')
            ->with('password_reset_email', $data['email']);
    }

    public function showReset(): View
    {
        return view('auth.password-reset', ['mode' => 'reset']);
    }

    public function reset(Request $request, AuthService $auth): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'code' => ['required', 'string', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'email.required' => 'Veuillez saisir votre adresse e-mail.',
            'email.email' => 'Veuillez saisir une adresse e-mail valide.',
            'email.max' => 'Cette adresse e-mail est trop longue.',
            'code.required' => 'Veuillez saisir le code reçu par e-mail.',
            'code.digits' => 'Le code doit contenir 6 chiffres.',
            'password.required' => 'Veuillez saisir un nouveau mot de passe.',
            'password.min' => 'Le mot de passe doit contenir au moins 8 caractères.',
            'password.confirmed' => 'Les mots de passe ne correspondent pas.',
        ]);

        try {
            $auth->resetPassword($data['email'], $data['code'], $data['password']);
        } catch (DomainException $exception) {
            return back()
                ->withErrors(['code' => $exception->getMessage()])
                ->withInput($request->only('email'));
        }

        return redirect()->route('login')
            ->with('status', 'Votre mot de passe a été réinitialisé. Connectez-vous.');
    }
}
