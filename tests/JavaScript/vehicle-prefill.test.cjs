const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

function fixture() {
    const context = vm.createContext({
        document: { querySelectorAll: () => [] },
        Event,
    });
    vm.runInContext(readFileSync(resolve(__dirname, '../../public/js/lead-intake.js'), 'utf8'), context);
    const form = new EventTarget();
    form.elements = {};
    const addField = (name, value = '') => {
        const field = new EventTarget();
        field.value = value;
        form.elements[`driver_vehicle_details[${name}]`] = field;
        return field;
    };
    const registration = addField('registration_number', 'TN99ZZ0001');
    const brand = addField('brand');
    const fuel = addField('fuel_type');
    const age = addField('vehicle_age');
    const usage = addField('usage', 'cargo');
    return { form, registration, brand, fuel, age, usage, addField, prefill: context.prefillVehicleFields, lookupMessage: context.vehicleLookupMessage };
}

test('vehicle prefill preserves manual input and removes stale untouched values when plate changes', () => {
    const f = fixture();
    f.prefill(f.form, { brand: 'Synthetic manufacturer', fuel_type: 'ev', vehicle_age: 0, usage: 'passenger' });
    assert.equal(f.brand.value, 'Synthetic manufacturer');
    assert.equal(f.fuel.value, 'ev');
    assert.equal(f.age.value, '0');
    assert.equal(f.usage.value, 'cargo');

    f.registration.value = 'tn99 zz-0001';
    f.registration.dispatchEvent(new Event('input'));
    assert.equal(f.brand.value, 'Synthetic manufacturer');

    f.fuel.value = 'diesel';
    f.registration.value = 'TN99ZZ0002';
    f.registration.dispatchEvent(new Event('change'));
    assert.equal(f.brand.value, '');
    assert.equal(f.age.value, '');
    assert.equal(f.fuel.value, 'diesel');
    assert.equal(f.usage.value, 'cargo');
    f.prefill(f.form, { brand: 'Different synthetic manufacturer', fuel_type: 'ev' });
    assert.equal(f.brand.value, 'Different synthetic manufacturer');
    assert.equal(f.fuel.value, 'diesel');
});

test('an unlisted manufacturer prefills the editable Other brand field', () => {
    const f = fixture();
    f.brand.tagName = 'SELECT';
    f.brand.options = [{ value: 'Mahindra' }, { value: '__other__' }];
    const other = f.addField('brand_other');
    f.prefill(f.form, { brand: 'Synthetic manufacturer' });
    assert.equal(f.brand.value, '__other__');
    assert.equal(other.value, 'Synthetic manufacturer');
    f.registration.value = 'TN99ZZ0002';
    f.registration.dispatchEvent(new Event('input'));
    assert.equal(f.brand.value, '');
    assert.equal(other.value, '');
});

test('plate scan translates each lookup outcome and restores English without rescanning', () => {
    const picker = new EventTarget();
    const status = { childNodes: [] };
    const hint = {};
    const document = {
        documentElement: {},
        getElementById: () => picker,
        querySelector: selector => selector === '[data-language-note]' ? hint : null,
        querySelectorAll: () => [status],
    };
    const { lookupMessage } = fixture();
    let observeChanges;
    vm.runInNewContext(readFileSync(resolve(__dirname, '../../public/js/driver-language.js'), 'utf8'), {
        document,
        window: new EventTarget(),
        Node: { TEXT_NODE: 3 },
        MutationObserver: class {
            constructor(callback) { observeChanges = callback; }
            observe() {}
        },
    });
    for (const outcome of ['sandbox_found', 'found', 'consent_required', 'not_found', 'rate_limited', 'invalid_plate', 'disabled', 'error']) {
        const english = lookupMessage({ vahan_status: outcome }, true);
        const node = { nodeType: 3, nodeValue: english, isConnected: true };
        status.childNodes = [node];
        for (const locale of ['ta', 'kn', 'hi']) {
            picker.value = locale;
            picker.dispatchEvent(new Event('change'));
            observeChanges([{ addedNodes: [node] }]);
            assert.ok(!node.nodeValue.includes('Plate read.'), locale);
            assert.ok(!node.nodeValue.includes(english.slice('Plate read. '.length)), `${locale}: ${outcome}`);
        }
        picker.value = 'en';
        picker.dispatchEvent(new Event('change'));
        assert.equal(node.nodeValue, english);
        node.isConnected = false;
    }
});
