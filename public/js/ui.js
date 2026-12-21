const offlineNotice = document.getElementById('offline-notice');

function updateConnectionNotice() {
    if (offlineNotice) {
        offlineNotice.hidden = navigator.onLine;
    }
}

window.addEventListener('online', updateConnectionNotice);
window.addEventListener('offline', updateConnectionNotice);
updateConnectionNotice();

document.querySelectorAll('form[data-drive-slots]').forEach((form) => {
    const showroom = form.elements.namedItem('showroom_id');
    const date = form.elements.namedItem('date');
    const slots = form.elements.namedItem('slot_choice');
    const submit = form.querySelector('button[type="submit"]');
    const status = form.querySelector('[data-slot-status]');
    const retry = form.querySelector('[data-slot-retry]');
    let request;

    async function loadSlots() {
        request?.abort();
        request = new AbortController();
        const { signal } = request;
        const selection = slots.value;
        const keepCurrent = slots.dataset.currentTime && showroom.value === slots.dataset.currentShowroom
            && date.value === slots.dataset.currentDate;
        slots.replaceChildren(new Option('Select an available time', ''));
        if (keepCurrent) {
            slots.add(new Option(`Keep ${slots.dataset.currentTime} (current)`, 'current'));
            if (selection === 'current') slots.value = 'current';
        }
        submit.disabled = !slots.value;
        retry.hidden = true;
        if (!showroom.value || !date.value) {
            status.textContent = 'Choose a showroom and date to see available times.';
            return;
        }

        status.textContent = 'Loading available times…';
        const url = new URL(form.dataset.driveSlots, window.location.href);
        url.search = new URLSearchParams({ showroom_id: showroom.value, date: date.value });
        try {
            const response = await fetch(url, { signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Slot request failed');
            const { data } = await response.json();
            if (signal.aborted) return;
            for (const slot of data) {
                slots.add(new Option(`${slot.time_slot} IST`, String(slot.id)));
            }
            status.textContent = data.length ? '' : 'No available slots for this showroom and date.';
        } catch {
            if (signal.aborted) return;
            status.textContent = 'Could not load the available slots.';
            retry.hidden = false;
        }
    }

    showroom.addEventListener('change', loadSlots);
    date.addEventListener('change', loadSlots);
    retry.addEventListener('click', loadSlots);
    slots.addEventListener('change', () => { submit.disabled = !slots.value; });
    window.addEventListener('pageshow', (event) => { if (event.persisted) loadSlots(); });
    loadSlots();
});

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
    const language = form.elements.namedItem('language');
    const error = form.querySelector('[data-referral-error]');
    let checking = false;
    let checked = false;

    language.addEventListener('change', () => { error.hidden = true; });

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
        const data = new FormData(form);
        let fieldToFocus = phone;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-UDO-Referral-Check': '1' },
                body: data,
                redirect: 'error',
            });
            if (response.status === 204 && phone.value === checkedNumber
                && form.elements.namedItem('consent').checked
                && form.elements.namedItem('consent_text_id').value === data.get('consent_text_id')
                && language.value === data.get('language')) {
                checked = true;
            } else if (!response.ok) {
                const message = await response.json().catch(() => ({}));
                if (language.value !== data.get('language')) return;
                const field = Object.keys(message.errors ?? {})[0];
                error.textContent = message.errors?.[field]?.[0] ?? message.message
                    ?? 'Unable to check your referral. Review the details and try again.';
                fieldToFocus = form.elements.namedItem(field ?? 'wa_number') ?? phone;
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
            fieldToFocus.focus();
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

const leadMessage = document.getElementById('lead-whatsapp');

if (leadMessage) {
    const mode = leadMessage.elements.namedItem('mode');
    const fields = leadMessage.querySelector('[data-custom-message-fields]');
    const help = leadMessage.querySelector('#mode-help');
    const recipients = Array.from(leadMessage.elements).filter((field) => field.name === 'lead_ids[]');
    const recipientStatus = leadMessage.querySelector('#lead-message-recipients');
    const submit = leadMessage.querySelector('button[type="submit"]');

    const updateMode = () => {
        const usesTemplate = mode.value === 'template';
        fields.hidden = usesTemplate;
        fields.disabled = usesTemplate;
        help.textContent = usesTemplate
            ? 'Uses the approved template for each recipient’s language.'
            : 'Custom messages require an open WhatsApp conversation.';
    };

    const updateSelection = () => {
        const selected = recipients.filter((recipient) => recipient.checked).length;
        recipientStatus.textContent = selected
            ? `${selected} ${selected === 1 ? 'recipient' : 'recipients'} selected`
            : 'Select recipients in the leads table.';
        submit.disabled = selected === 0 || leadMessage.hasAttribute('aria-busy');
    };

    mode.addEventListener('change', updateMode);
    recipients.forEach((recipient) => recipient.addEventListener('change', updateSelection));
    window.addEventListener('pageshow', () => {
        updateMode();
        updateSelection();
    });
    updateMode();
    updateSelection();
}
