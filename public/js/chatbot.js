(() => {
    const root = document.querySelector('[data-chatbot-endpoint]');
    if (!root) return;

    const endpoint = root.dataset.chatbotEndpoint;
    const csrfToken = root.dataset.csrfToken;
    const log = document.getElementById('chatbot-log');
    const optionsHost = document.getElementById('chatbot-options');
    const formHost = document.getElementById('chatbot-form-host');
    const errorBox = document.getElementById('chatbot-error');
    const errorText = document.getElementById('chatbot-error-text');
    const resetBtn = document.getElementById('chatbot-reset');

    const newUuid = () => {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
            const r = (Math.random() * 16) | 0;
            return (c === 'x' ? r : (r & 3) | 8).toString(16);
        });
    };

    const appendMessage = (text, sender) => {
        const bubble = document.createElement('div');
        bubble.className = `chatbot-msg chatbot-msg--${sender}`;
        bubble.textContent = text;
        log.appendChild(bubble);
        log.scrollTop = log.scrollHeight;
    };

    const showError = (msg) => {
        errorText.textContent = msg;
        errorBox.hidden = false;
    };

    const clearError = () => {
        errorBox.hidden = true;
    };

    const renderOptions = (options) => {
        optionsHost.replaceChildren();
        (options || []).forEach((opt) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-outline';
            btn.textContent = opt.label;
            btn.addEventListener('click', () => {
                appendMessage(opt.label, 'user');
                const action = opt.id === 'sales' ? 'select_sales' : opt.id === 'service' ? 'select_service' : opt.id;
                sendTurn({ action });
            });
            optionsHost.appendChild(btn);
        });
    };

    const renderContactAndForm = (data) => {
        formHost.replaceChildren();
        if (data.contact && data.contact.href) {
            const linkWrap = document.createElement('p');
            const link = document.createElement('a');
            link.className = 'btn btn-outline';
            link.href = data.contact.href;
            link.textContent = `${data.contact.label}: ${data.contact.value}`;
            linkWrap.appendChild(link);
            formHost.appendChild(linkWrap);
        }

        if (!data.form) return;

        const isSales = data.form === 'sales';
        const form = document.createElement('form');
        form.className = 'chatbot-form';
        form.noValidate = false;

        const addField = (id, labelText, name, type, maxLength) => {
            const field = document.createElement('div');
            field.className = 'field';
            const label = document.createElement('label');
            label.htmlFor = id;
            label.textContent = labelText;
            const input = document.createElement('input');
            input.id = id;
            input.name = name;
            input.type = type;
            input.maxLength = maxLength;
            input.required = true;
            field.append(label, input);
            form.appendChild(field);
            return input;
        };

        const nameInput = addField(`chat-${data.form}-name`, 'Your name', 'name', 'text', 150);
        const mobileInput = addField(`chat-${data.form}-mobile`, 'Mobile number', 'wa_number', 'tel', 25);

        if (data.notice) {
            const notice = document.createElement('p');
            notice.className = 'consent-meta';
            notice.textContent = data.notice;
            form.appendChild(notice);
        }

        const checkLabel = document.createElement('label');
        checkLabel.className = 'checkbox-row';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.name = 'phone_contact_requested';
        checkbox.value = '1';
        checkbox.required = true;
        const checkText = document.createElement('span');
        checkText.textContent = isSales
            ? 'I would like Mahindra Sales to call me.'
            : 'I would like Mahindra Service to call me.';
        checkLabel.append(checkbox, checkText);
        form.appendChild(checkLabel);

        const actions = document.createElement('div');
        actions.className = 'actions';
        const submit = document.createElement('button');
        submit.type = 'submit';
        submit.className = 'btn';
        submit.textContent = isSales ? 'Request a sales call' : 'Request a service callback';
        actions.appendChild(submit);
        form.appendChild(actions);

        const submissionKey = newUuid();
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!form.reportValidity()) return;
            submit.disabled = true;
            const ok = await sendTurn({
                action: isSales ? 'submit_sales_enquiry' : 'submit_service_callback',
                name: nameInput.value.trim(),
                wa_number: mobileInput.value.trim(),
                submission_key: submissionKey,
                phone_contact_requested: checkbox.checked ? 1 : 0,
            });
            if (!ok) submit.disabled = false;
        });

        formHost.appendChild(form);
    };

    const setBusy = (busy) => {
        optionsHost.querySelectorAll('button').forEach((btn) => {
            btn.disabled = busy;
        });
    };

    const sendTurn = async (payload) => {
        clearError();
        setBusy(true);
        try {
            const res = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(payload),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok) {
                const firstErr = body.errors ? Object.values(body.errors).flat()[0] : null;
                showError(firstErr || body.message || 'Please check your details and try again.');
                return false;
            }
            const data = body.data || {};
            (data.messages || []).forEach((msg) => appendMessage(msg, 'bot'));
            renderOptions(data.options || []);
            renderContactAndForm(data);
            if (resetBtn) resetBtn.hidden = false;
            return true;
        } catch {
            showError('Network error. Please check your connection and try again.');
            return false;
        } finally {
            setBusy(false);
        }
    };

    optionsHost.querySelectorAll('[data-chat-option]').forEach((btn) => {
        btn.addEventListener('click', () => {
            appendMessage(btn.textContent, 'user');
            sendTurn({ action: btn.dataset.chatOption });
        });
    });

    if (resetBtn) {
        resetBtn.addEventListener('click', () => {
            log.replaceChildren();
            formHost.replaceChildren();
            sendTurn({ action: 'welcome' });
        });
    }
})();
