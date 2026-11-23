import './bootstrap';

document.querySelectorAll('form[data-confirmar]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirmar)) {
            event.preventDefault();
        }
    });
});

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const originalLabel = button.getAttribute('aria-label');
    button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.passwordToggle);
        const visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        button.textContent = visible ? 'Ocultar' : 'Mostrar';
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? originalLabel.replace('Mostrar', 'Ocultar') : originalLabel);
    });
});
