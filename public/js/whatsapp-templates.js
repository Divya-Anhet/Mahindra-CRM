(function (global) {
    'use strict';

    /**
     * Render a live WhatsApp message preview by substituting placeholders with
     * realistic sample values from the selected journey step spec.
     */
    function renderWhatsAppPreview(body, placeholders) {
        const text = typeof body === 'string' ? body.trim() : '';
        if (!text) {
            return 'Your WhatsApp message preview will appear here as you type…';
        }
        const examples = {};
        if (Array.isArray(placeholders)) {
            for (const item of placeholders) {
                if (item && typeof item.token === 'string' && typeof item.example === 'string') {
                    examples[item.token] = item.example;
                }
            }
        }
        return text.replace(/\{\{[^{}]+\}\}/g, function (match) {
            return examples[match] || match;
        });
    }

    /**
     * Filter template metadata cards by search text, locale, and approval status.
     */
    function matchesTemplateFilter(item, query, locale, status) {
        const needle = (query || '').trim().toLowerCase();
        if (needle && !(item.search || '').includes(needle)) {
            return false;
        }
        if (locale && locale !== 'all' && item.locale !== locale) {
            return false;
        }
        if (status && status !== 'all' && item.status !== status) {
            return false;
        }
        return true;
    }

    function insertAtCursor(textarea, token) {
        if (!textarea) return;
        const start = textarea.selectionStart ?? textarea.value.length;
        const end = textarea.selectionEnd ?? textarea.value.length;
        const value = textarea.value;
        textarea.value = value.slice(0, start) + token + value.slice(end);
        const pos = start + token.length;
        textarea.focus();
        if (typeof textarea.setSelectionRange === 'function') {
            textarea.setSelectionRange(pos, pos);
        }
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function initPage() {
        const studio = document.querySelector('[data-wa-studio]');
        let specs = {};
        if (studio) {
            try {
                specs = JSON.parse(studio.getAttribute('data-purpose-specs') || '{}');
            } catch {
                specs = {};
            }
        }

        const openBtns = document.querySelectorAll('[data-wa-open-create]');
        const closeBtns = document.querySelectorAll('[data-wa-close-create]');
        const purposeSelect = document.querySelector('[data-wa-purpose]');
        const titleInput = document.querySelector('[data-wa-title]');
        const languageSelect = document.querySelector('[data-wa-language]');
        const categorySelect = document.querySelector('[data-wa-category]');
        const headerTypeSelect = document.querySelector('[data-wa-header-type]');
        const headerTextWrap = document.querySelector('[data-wa-header-text-wrap]');
        const headerTextInput = document.querySelector('[data-wa-header-text]');
        const bodyInput = document.querySelector('[data-wa-body]');
        const footerInput = document.querySelector('[data-wa-footer]');
        const buttonsInput = document.querySelector('[data-wa-buttons]');
        const purposeHelp = document.querySelector('[data-wa-purpose-help]');
        const buttonsHelp = document.querySelector('[data-wa-buttons-help]');
        const chipsContainer = document.querySelector('[data-wa-chips]');

        const previewHeader = document.querySelector('[data-wa-preview-header]');
        const previewBody = document.querySelector('[data-wa-preview-body]');
        const previewFooter = document.querySelector('[data-wa-preview-footer]');
        const previewButtons = document.querySelector('[data-wa-preview-buttons]');

        function currentPlaceholders() {
            const key = purposeSelect ? purposeSelect.value : 'custom';
            if (key && key !== 'custom' && specs[key] && Array.isArray(specs[key].placeholders)) {
                return specs[key].placeholders;
            }
            return [{ token: '{{1}}', label: 'Customer name', example: 'Raju' }];
        }

        function updatePreview() {
            if (!previewBody) return;
            const headerType = headerTypeSelect ? headerTypeSelect.value : 'none';
            if (previewHeader) {
                if (headerType === 'document') {
                    previewHeader.textContent = 'PDF Brochure · Mahindra-UDO.pdf';
                    previewHeader.hidden = false;
                } else if (headerType === 'text' && headerTextInput && headerTextInput.value.trim() !== '') {
                    previewHeader.textContent = headerTextInput.value.trim();
                    previewHeader.hidden = false;
                } else {
                    previewHeader.textContent = '';
                    previewHeader.hidden = true;
                }
            }

            previewBody.textContent = renderWhatsAppPreview(bodyInput ? bodyInput.value : '', currentPlaceholders());

            if (previewFooter) {
                const footer = footerInput ? footerInput.value.trim() : '';
                previewFooter.textContent = footer;
                previewFooter.hidden = footer === '';
            }

            if (previewButtons) {
                previewButtons.replaceChildren();
                const rawBtns = buttonsInput ? buttonsInput.value : '';
                const labels = rawBtns.split(',').map((s) => s.trim()).filter(Boolean).slice(0, 3);
                if (labels.length === 0) {
                    previewButtons.hidden = true;
                } else {
                    for (const label of labels) {
                        const chip = document.createElement('div');
                        chip.className = 'wa-tpl-preview-btn';
                        chip.textContent = label;
                        previewButtons.appendChild(chip);
                    }
                    previewButtons.hidden = false;
                }
            }
        }

        function syncPurposeUi(applyDefaults) {
            if (!purposeSelect || !chipsContainer) return;
            const key = purposeSelect.value;
            const spec = key !== 'custom' ? specs[key] : null;
            const locale = (languageSelect ? languageSelect.value : 'en_US').split('_')[0];

            chipsContainer.replaceChildren();
            const placeholders = currentPlaceholders();
            for (const item of placeholders) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'wa-tpl-chip';
                btn.textContent = '+ ' + item.label + ' (' + item.token + ')';
                btn.addEventListener('click', function () {
                    insertAtCursor(bodyInput, item.token);
                });
                chipsContainer.appendChild(btn);
            }

            if (purposeHelp) {
                purposeHelp.textContent = spec
                    ? spec.description
                    : 'Pick a journey step to automatically apply required placeholders and buttons, or choose Custom.';
            }

            if (applyDefaults && spec) {
                if (categorySelect && spec.category) {
                    categorySelect.value = spec.category;
                }
                if (headerTypeSelect) {
                    headerTypeSelect.value = spec.header === 'DOCUMENT' ? 'document' : 'none';
                    syncHeaderVisibility();
                }
                if (buttonsInput) {
                    const reqButtons = (spec.buttons && spec.buttons[locale]) || [];
                    buttonsInput.value = reqButtons.join(', ');
                    if (buttonsHelp) {
                        buttonsHelp.textContent = reqButtons.length > 0
                            ? 'Required buttons for this step: ' + reqButtons.join(', ')
                            : 'Optional quick-reply buttons (comma-separated, up to 3).';
                    }
                }
            }
            updatePreview();
        }

        function syncHeaderVisibility() {
            if (!headerTextWrap || !headerTypeSelect) return;
            headerTextWrap.hidden = headerTypeSelect.value !== 'text';
            updatePreview();
        }

        function openStudio(purpose, lang) {
            if (!studio) return;
            studio.hidden = false;
            if (purpose && purposeSelect) {
                purposeSelect.value = purpose;
                if (lang && languageSelect) {
                    languageSelect.value = lang;
                }
                const spec = specs[purpose];
                if (titleInput && spec && !titleInput.value.trim()) {
                    titleInput.value = spec.label;
                }
                syncPurposeUi(true);
            } else {
                syncPurposeUi(false);
            }
            studio.scrollIntoView({ behavior: 'smooth', block: 'start' });
            if (titleInput) titleInput.focus();
        }

        openBtns.forEach((btn) => btn.addEventListener('click', () => openStudio(null, null)));
        closeBtns.forEach((btn) => btn.addEventListener('click', () => {
            if (studio) studio.hidden = true;
        }));

        document.querySelectorAll('[data-wa-create-for-purpose]').forEach((btn) => {
            btn.addEventListener('click', function () {
                const purpose = btn.getAttribute('data-wa-create-for-purpose');
                const lang = btn.getAttribute('data-wa-create-lang');
                if (titleInput) titleInput.value = '';
                openStudio(purpose, lang);
            });
        });

        if (purposeSelect) purposeSelect.addEventListener('change', () => syncPurposeUi(true));
        if (languageSelect) languageSelect.addEventListener('change', () => syncPurposeUi(true));
        if (headerTypeSelect) headerTypeSelect.addEventListener('change', syncHeaderVisibility);
        [headerTextInput, bodyInput, footerInput, buttonsInput].forEach((el) => {
            if (el) el.addEventListener('input', updatePreview);
        });

        // Keep hidden language code synced when changing smart mapping dropdowns
        document.querySelectorAll('[data-wa-map-select]').forEach((select) => {
            select.addEventListener('change', function () {
                const targetId = select.getAttribute('data-lang-target');
                const target = targetId ? document.getElementById(targetId) : null;
                const opt = select.options[select.selectedIndex];
                if (target && opt) {
                    target.value = opt.getAttribute('data-lang') || 'en_US';
                }
            });
        });

        // Filter Meta template library cards
        const filterSearch = document.querySelector('[data-wa-filter-search]');
        const filterLang = document.querySelector('[data-wa-filter-lang]');
        const filterStatus = document.querySelector('[data-wa-filter-status]');
        const cards = Array.from(document.querySelectorAll('[data-wa-card]'));
        const emptyNotice = document.querySelector('[data-wa-empty-filter]');

        function applyFilters() {
            let visible = 0;
            const q = filterSearch ? filterSearch.value : '';
            const l = filterLang ? filterLang.value : 'all';
            const s = filterStatus ? filterStatus.value : 'all';

            for (const card of cards) {
                const show = matchesTemplateFilter({
                    search: card.getAttribute('data-search') || '',
                    locale: card.getAttribute('data-locale') || '',
                    status: card.getAttribute('data-status') || '',
                }, q, l, s);
                card.hidden = !show;
                if (show) visible++;
            }
            if (emptyNotice) {
                emptyNotice.hidden = visible > 0 || cards.length === 0;
            }
        }

        [filterSearch, filterLang, filterStatus].forEach((el) => {
            if (el) el.addEventListener('input', applyFilters);
            if (el) el.addEventListener('change', applyFilters);
        });

        // Confirm destructive template delete
        document.querySelectorAll('form[data-confirm]').forEach((form) => {
            form.addEventListener('submit', function (event) {
                const message = form.getAttribute('data-confirm');
                if (message && !global.confirm(message)) {
                    event.preventDefault();
                }
            });
        });

        syncPurposeUi(false);
        syncHeaderVisibility();
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { renderWhatsAppPreview, matchesTemplateFilter };
    } else if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initPage);
        } else {
            initPage();
        }
    }
})(typeof window !== 'undefined' ? window : globalThis);
