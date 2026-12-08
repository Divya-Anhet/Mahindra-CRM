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

document.querySelectorAll('form[data-referral-check]').forEach((form) => {
    const button = form.querySelector('button[type="submit"]');
    const phone = form.elements.namedItem('wa_number');
    const error = form.querySelector('[data-referral-error]');
    let checking = false;
    let checked = false;

    form.addEventListener('submit', async (event) => {
        if (checked) {
            checked = false;
            return;
        }

        event.preventDefault();
        if (checking) return;

        checking = true;
        button.disabled = true;
        form.setAttribute('aria-busy', 'true');
        error.hidden = true;
        const checkedNumber = phone.value;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-UDO-Referral-Check': '1' },
                body: new FormData(form),
                redirect: 'error',
            });
            if (response.status === 204 && phone.value === checkedNumber) {
                checked = true;
            } else if (!response.ok) {
                const message = await response.json().catch(() => ({}));
                error.textContent = message.errors?.wa_number?.[0] ?? message.message
                    ?? 'Unable to check your referral. Review the details and try again.';
                error.hidden = false;
            }
        } catch {
            error.textContent = 'Unable to check your referral. Reconnect and try again.';
            error.hidden = false;
        } finally {
            checking = false;
            button.disabled = false;
            form.removeAttribute('aria-busy');
        }

        if (checked) {
            form.requestSubmit();
            checked = false;
        } else if (!error.hidden) {
            phone.focus();
        }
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
        if (event.defaultPrevented) return;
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
