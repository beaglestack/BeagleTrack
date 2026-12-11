'use strict';

const setupForm = document.querySelector('#setup-form');
if (setupForm) {
    const { password, password_confirmation: confirmation } = setupForm.elements;
    const toggle = document.querySelector('#toggle-setup-password');
    const validate = () => confirmation.setCustomValidity(
        confirmation.value && confirmation.value !== password.value ? setupForm.dataset.passwordMismatch : ''
    );
    password.addEventListener('input', validate);
    confirmation.addEventListener('input', validate);
    setupForm.addEventListener('submit', (event) => {
        validate();
        if (!confirmation.reportValidity()) event.preventDefault();
    });
    toggle.hidden = false;
    toggle.addEventListener('click', () => {
        const reveal = toggle.getAttribute('aria-pressed') === 'false';
        password.type = confirmation.type = reveal ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(reveal));
    });
}
