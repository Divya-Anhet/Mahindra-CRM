const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

test('referral preflight shows the localized field error and ignores a reply in the previous language', async () => {
    let focusedField;
    const name = { focus: () => { focusedField = 'name'; } };
    const language = new EventTarget();
    language.value = 'ta';
    const fields = { name, language, wa_number: { value: '9876543210' } };
    const error = {};
    const button = {};
    let submit;
    let resolveResponse;
    const form = {
        querySelector: selector => selector === '[data-referral-error]' ? error : button,
        elements: { namedItem: field => fields[field] },
        addEventListener: (event, listener) => { submit = listener; },
        setAttribute() {},
        removeAttribute() {},
    };
    vm.runInNewContext(readFileSync(resolve(__dirname, '../../public/js/ui.js'), 'utf8'), {
        document: {
            getElementById: () => null,
            querySelectorAll: selector => selector === 'form[data-referral-check]' ? [form] : [],
        },
        window: new EventTarget(),
        FormData: class {
            language = language.value;
            get() { return this.language; }
        },
        fetch: () => new Promise(resolve => { resolveResponse = resolve; }),
    });

    const localized = 'உங்கள் முழுப் பெயரை உள்ளிடவும்.';
    const response = {
        ok: false,
        status: 422,
        json: async () => ({
            errors: { name: [localized], consent: ['Another field error'] },
            message: localized + ' (and 1 more error)',
        }),
    };
    const event = { preventDefault() {} };
    const first = submit(event);
    resolveResponse(response);
    await first;
    assert.equal(error.textContent, localized);
    assert.equal(error.hidden, false);
    assert.equal(focusedField, 'name');

    const second = submit(event);
    language.value = 'kn';
    language.dispatchEvent(new Event('change'));
    resolveResponse(response);
    await second;
    assert.equal(error.hidden, true);
    assert.equal(button.disabled, false);
});
