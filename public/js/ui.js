const offlineNotice = document.getElementById('offline-notice');

function updateConnectionNotice() {
    if (offlineNotice) {
        offlineNotice.hidden = navigator.onLine;
    }
}

window.addEventListener('online', updateConnectionNotice);
window.addEventListener('offline', updateConnectionNotice);
updateConnectionNotice();

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const input = document.getElementById(button.dataset.passwordToggle);

    if (!input) return;

    button.hidden = false;
    button.setAttribute('aria-label', 'Show password');
    button.addEventListener('click', () => {
        const visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        button.textContent = visible ? 'Hide' : 'Show';
        button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
    });
});

document.querySelectorAll('form[data-busy-label]').forEach((form) => {
    const button = form.querySelector('button[type="submit"]');
    if (!button) return;

    const originalContent = Array.from(button.childNodes);
    const reset = () => {
        button.disabled = false;
        button.replaceChildren(...originalContent);
        form.removeAttribute('aria-busy');
    };

    form.addEventListener('submit', (event) => {
        if (!navigator.onLine || form.hasAttribute('aria-busy')) {
            event.preventDefault();
            updateConnectionNotice();
            return;
        }

        form.setAttribute('aria-busy', 'true');
        button.disabled = true;
        button.textContent = form.dataset.busyLabel;
    });

    window.addEventListener('pageshow', reset);
});
