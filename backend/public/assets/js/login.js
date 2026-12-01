(() => {
    'use strict';

    const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    const RESET_DELAY_MS = 20000;

    const showFieldError = (input, message) => {
        const field = input.closest('.form-field');

        if (!field) {
            return;
        }

        let error = field.querySelector('[data-client-error]');

        if (!error) {
            error = document.createElement('p');
            error.className = 'field-error';
            error.id = `${input.id}-client-error`;
            error.setAttribute('data-client-error', '');
            field.appendChild(error);
        }

        error.textContent = message;
        field.classList.add('has-error');
        input.setAttribute('aria-invalid', 'true');

        const describedBy = input.getAttribute('aria-describedby');
        input.setAttribute(
            'aria-describedby',
            describedBy && !describedBy.includes(error.id) ? `${describedBy} ${error.id}` : error.id
        );
    };

    const clearFieldError = (input) => {
        const field = input.closest('.form-field');

        if (!field) {
            return;
        }

        field.querySelectorAll('[data-client-error]').forEach((error) => error.remove());

        if (!document.getElementById(`${input.id}-error`)) {
            field.classList.remove('has-error');
        }

        const describedBy = input.getAttribute('aria-describedby');

        if (describedBy) {
            const remaining = describedBy
                .split(/\s+/)
                .filter((id) => id !== '' && !id.endsWith('-client-error'))
                .join(' ');

            if (remaining === '') {
                input.removeAttribute('aria-describedby');
            } else {
                input.setAttribute('aria-describedby', remaining);
            }
        }

        if (!document.getElementById(`${input.id}-error`)) {
            input.removeAttribute('aria-invalid');
        }
    };

    const passwordInput = document.getElementById('password');
    const passwordToggle = document.querySelector('[data-password-toggle]');

    if (passwordInput && passwordToggle) {
        passwordToggle.hidden = false;

        passwordToggle.addEventListener('click', () => {
            const isVisible = passwordInput.type === 'text';

            passwordInput.type = isVisible ? 'password' : 'text';
            passwordToggle.classList.toggle('is-visible', !isVisible);
            passwordToggle.setAttribute('aria-pressed', String(!isVisible));
            passwordToggle.setAttribute(
                'aria-label',
                isVisible ? 'Afficher le mot de passe' : 'Masquer le mot de passe'
            );
            passwordInput.focus({ preventScroll: true });
        });
    }

    const form = document.querySelector('[data-login-form]');
    const submitButton = document.querySelector('[data-submit-button]');
    const submitLabel = document.querySelector('[data-submit-label]');

    if (!form || !submitButton || !submitLabel) {
        return;
    }

    // Les messages français sont affichés par ce script : on désactive les
    // infobulles natives uniquement lorsque JavaScript est disponible.
    form.noValidate = true;

    const emailInput = document.getElementById('email');
    let submitting = false;
    let resetTimer = null;

    const resetSubmitState = () => {
        submitting = false;

        if (resetTimer !== null) {
            window.clearTimeout(resetTimer);
            resetTimer = null;
        }

        submitButton.disabled = false;
        submitButton.classList.remove('is-loading');
        submitButton.removeAttribute('aria-busy');
        submitLabel.textContent = 'Se connecter';
    };

    const validateLoginForm = () => {
        let firstInvalidField = null;

        if (emailInput) {
            clearFieldError(emailInput);

            const email = emailInput.value.trim();

            if (email === '') {
                showFieldError(emailInput, 'Veuillez saisir votre adresse e-mail.');
                firstInvalidField = emailInput;
            } else if (!EMAIL_PATTERN.test(email)) {
                showFieldError(emailInput, 'Veuillez saisir une adresse e-mail valide.');
                firstInvalidField = emailInput;
            }
        }

        if (passwordInput) {
            clearFieldError(passwordInput);

            if (passwordInput.value === '') {
                showFieldError(passwordInput, 'Veuillez saisir votre mot de passe.');
                firstInvalidField = firstInvalidField ?? passwordInput;
            }
        }

        if (firstInvalidField) {
            firstInvalidField.focus({ preventScroll: true });
        }

        return firstInvalidField === null;
    };

    [emailInput, passwordInput].forEach((input) => {
        input?.addEventListener('input', () => clearFieldError(input));
    });

    form.addEventListener('submit', (event) => {
        if (!validateLoginForm()) {
            event.preventDefault();
            return;
        }

        if (submitting) {
            event.preventDefault();
            return;
        }

        submitting = true;
        submitButton.disabled = true;
        submitButton.classList.add('is-loading');
        submitButton.setAttribute('aria-busy', 'true');
        submitLabel.textContent = 'Connexion en cours…';
        resetTimer = window.setTimeout(resetSubmitState, RESET_DELAY_MS);
    });

    window.addEventListener('pageshow', resetSubmitState);
    window.addEventListener('pagehide', resetSubmitState);
})();
