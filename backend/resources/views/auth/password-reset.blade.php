<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#FAF8F4">
    <meta name="description" content="Réinitialisation du mot de passe du back-office Béninfood.">
    <title>{{ $mode === 'request' ? 'Mot de passe oublié' : 'Nouveau mot de passe' }} — Béninfood Back-office</title>
    <link rel="icon" href="{{ asset('assets/img/favicon-beninfood.jpeg') }}" type="image/jpeg">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('assets/css/login.css') }}">
</head>
<body class="login-page">
    <main class="login-shell login-shell--centered">
        <section class="login-panel" aria-labelledby="reset-title">
            <div class="panel-grid" aria-hidden="true"></div>

            <div class="login-card">
                <header class="login-card-header">
                    <span class="security-orb" aria-hidden="true">
                        <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M16 3.5l10 4.2v7.2c0 6.3-4.2 11.4-10 13.6C10.2 26.3 6 21.2 6 14.9V7.7L16 3.5Z"/>
                            <circle cx="16" cy="13.2" r="3.1"/>
                            <path d="M10.6 22c.8-2.7 2.9-4.2 5.4-4.2s4.6 1.5 5.4 4.2"/>
                        </svg>
                    </span>
                    <p class="card-eyebrow">Espace sécurisé</p>
                    <h2 id="reset-title">{{ $mode === 'request' ? 'Mot de passe oublié ?' : 'Nouveau mot de passe' }}</h2>
                    <p class="card-subtitle">
                        {{ $mode === 'request'
                            ? 'Saisissez votre adresse e-mail : nous vous enverrons un code de réinitialisation.'
                            : 'Saisissez le code reçu par e-mail et votre nouveau mot de passe.' }}
                    </p>
                </header>

                @if (session('status'))
                    <p class="reset-status" role="status">{{ session('status') }}</p>
                @endif

                @if ($mode === 'request')
                    <form class="login-form" method="POST" action="{{ route('password.email') }}">
                        @csrf

                        <div class="form-field {{ $errors->has('email') ? 'has-error' : '' }}">
                            <label for="email">Adresse e-mail</label>
                            <div class="input-shell">
                                <span class="input-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="3" y="5" width="18" height="14" rx="2.5"/>
                                        <path d="m4.5 7 7.5 6 7.5-6"/>
                                    </svg>
                                </span>
                                <input id="email"
                                       type="email"
                                       name="email"
                                       value="{{ old('email') }}"
                                       placeholder="Entrez votre adresse e-mail"
                                       autocomplete="username"
                                       inputmode="email"
                                       spellcheck="false"
                                       required
                                       autofocus
                                       @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                            </div>
                            @error('email')
                                <p class="field-error" id="email-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <button class="submit-button" type="submit">
                            <span class="submit-label">Envoyer le code</span>
                        </button>
                    </form>
                @else
                    <form class="login-form" method="POST" action="{{ route('password.update') }}">
                        @csrf

                        <div class="form-field {{ $errors->has('email') ? 'has-error' : '' }}">
                            <label for="email">Adresse e-mail</label>
                            <div class="input-shell">
                                <span class="input-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="3" y="5" width="18" height="14" rx="2.5"/>
                                        <path d="m4.5 7 7.5 6 7.5-6"/>
                                    </svg>
                                </span>
                                <input id="email"
                                       type="email"
                                       name="email"
                                       value="{{ old('email', session('password_reset_email', '')) }}"
                                       placeholder="Entrez votre adresse e-mail"
                                       autocomplete="username"
                                       inputmode="email"
                                       spellcheck="false"
                                       required
                                       autofocus
                                       @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                            </div>
                            @error('email')
                                <p class="field-error" id="email-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-field {{ $errors->has('code') ? 'has-error' : '' }}">
                            <label for="code">Code de réinitialisation</label>
                            <div class="input-shell">
                                <span class="input-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="5" y="4" width="14" height="17" rx="2.5"/>
                                        <path d="M9 4.5V3h6v1.5M9 9h6M9 13h6M9 17h4"/>
                                    </svg>
                                </span>
                                <input id="code"
                                       type="text"
                                       name="code"
                                       inputmode="numeric"
                                       autocomplete="one-time-code"
                                       maxlength="6"
                                       placeholder="Code à 6 chiffres"
                                       required
                                       @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                            </div>
                            @error('code')
                                <p class="field-error" id="code-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-field {{ $errors->has('password') ? 'has-error' : '' }}">
                            <label for="password">Nouveau mot de passe</label>
                            <div class="input-shell">
                                <span class="input-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="4.5" y="10" width="15" height="10.5" rx="2.5"/>
                                        <path d="M8 10V7.5a4 4 0 0 1 8 0V10M12 14.2v2.4"/>
                                    </svg>
                                </span>
                                <input id="password"
                                       type="password"
                                       name="password"
                                       placeholder="8 caractères minimum"
                                       autocomplete="new-password"
                                       required
                                       @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                            </div>
                            @error('password')
                                <p class="field-error" id="password-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-field">
                            <label for="password_confirmation">Confirmer le mot de passe</label>
                            <div class="input-shell">
                                <span class="input-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="4.5" y="10" width="15" height="10.5" rx="2.5"/>
                                        <path d="M8 10V7.5a4 4 0 0 1 8 0V10M12 14.2v2.4"/>
                                    </svg>
                                </span>
                                <input id="password_confirmation"
                                       type="password"
                                       name="password_confirmation"
                                       placeholder="Confirmez votre mot de passe"
                                       autocomplete="new-password"
                                       required>
                            </div>
                        </div>

                        <button class="submit-button" type="submit">
                            <span class="submit-label">Réinitialiser le mot de passe</span>
                        </button>
                    </form>
                @endif

                <div class="card-divider" aria-hidden="true"></div>

                <p class="reset-back">
                    <a class="quiet-link" href="{{ route('login') }}">Retour à la connexion</a>
                </p>
            </div>
        </section>
    </main>
</body>
</html>
