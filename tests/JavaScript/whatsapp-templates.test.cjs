'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { renderWhatsAppPreview, matchesTemplateFilter } = require('../../public/js/whatsapp-templates.js');

test('renderWhatsAppPreview substitutes positional and named placeholders with samples', () => {
    const out = renderWhatsAppPreview(
        'Hello {{1}}, welcome to {{2}}!',
        [
            { token: '{{1}}', label: 'Driver name', example: 'Raju' },
            { token: '{{2}}', label: 'Stand', example: 'Demo Auto Stand' },
        ],
    );
    assert.equal(out, 'Hello Raju, welcome to Demo Auto Stand!');

    const named = renderWhatsAppPreview(
        'Confirmed for {{driver_name}} on {{date}}.',
        [
            { token: '{{driver_name}}', label: 'Driver name', example: 'Asha' },
            { token: '{{date}}', label: 'Date', example: '2026-12-30' },
        ],
    );
    assert.equal(named, 'Confirmed for Asha on 2026-12-30.');
    assert.match(renderWhatsAppPreview('', []), /preview will appear/i);
});

test('matchesTemplateFilter filters accurately by search, locale, and status', () => {
    const item = {
        search: 'mahindra_udo_welcome_v1 hello raju welcome after qr',
        locale: 'en',
        status: 'APPROVED',
    };

    assert.equal(matchesTemplateFilter(item, '', 'all', 'all'), true);
    assert.equal(matchesTemplateFilter(item, 'welcome', 'en', 'APPROVED'), true);
    assert.equal(matchesTemplateFilter(item, 'diwali', 'en', 'APPROVED'), false);
    assert.equal(matchesTemplateFilter(item, '', 'ta', 'APPROVED'), false);
    assert.equal(matchesTemplateFilter(item, '', 'en', 'PENDING'), false);
});
