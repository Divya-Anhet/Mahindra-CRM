@extends('layouts.contentNavbarLayout')

@section('title', 'Message template mapping')

@section('content')
    <a class="back-link" href="{{ route('admin.settings.show') }}">Back to workspace settings</a>
    <div class="page-heading">
        <div>
            <h1>Message template mapping</h1>
            <p>Create, edit, preview, assign, and safely delete WhatsApp message templates directly from the CRM — no developer needed.</p>
        </div>
        @if($metaConfigured)
            <div class="wa-tpl-top-actions">
                <button class="btn" type="button" data-wa-open-create>+ Create new template</button>
                <form method="POST" action="{{ route('admin.settings.message-templates.sync') }}" data-busy-label="Syncing…">
                    @csrf
                    <button class="btn btn-outline" type="submit">Sync from Meta</button>
                </form>
            </div>
        @endif
    </div>

    @if($metaError)
        <x-ui.feedback type="error">
            <strong>Meta template sync issue:</strong> {{ $metaError }}
        </x-ui.feedback>
    @endif

    @if($metaConfigured)
        <div class="wa-tpl-stats" aria-label="Meta template summary">
            <div class="wa-tpl-stat">
                <span class="wa-tpl-stat__label">Total in Meta</span>
                <strong class="wa-tpl-stat__value">{{ $counts['total'] }}</strong>
            </div>
            <div class="wa-tpl-stat wa-tpl-stat--ok">
                <span class="wa-tpl-stat__label">Approved &amp; ready</span>
                <strong class="wa-tpl-stat__value">{{ $counts['approved'] }}</strong>
            </div>
            <div class="wa-tpl-stat wa-tpl-stat--warn">
                <span class="wa-tpl-stat__label">Pending Meta review</span>
                <strong class="wa-tpl-stat__value">{{ $counts['pending'] }}</strong>
            </div>
            <div class="wa-tpl-stat wa-tpl-stat--bad">
                <span class="wa-tpl-stat__label">Rejected / paused</span>
                <strong class="wa-tpl-stat__value">{{ $counts['rejected'] }}</strong>
            </div>
        </div>

        {{-- 1. Guided Create New Template Studio --}}
        @php
            $createSubmitted = old('_form') === 'create_template';
        @endphp
        <section class="card module-section wa-tpl-studio" id="create-template-section"
            data-wa-studio
            data-purpose-specs="{{ json_encode($purposeSpecs, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) }}"
            @unless($createSubmitted && $errors->any()) hidden @endunless>
            <div class="wa-tpl-section-head">
                <div>
                    <h2>Create new WhatsApp template</h2>
                    <p class="muted">Write your message in plain language. The CRM generates the Meta code name automatically and submits it to Meta for review.</p>
                </div>
                <button class="btn btn-outline" type="button" data-wa-close-create>Close</button>
            </div>

            <div class="wa-tpl-studio-grid">
                <form method="POST" action="{{ route('admin.settings.message-templates.store') }}" class="wa-tpl-form" data-busy-label="Submitting to Meta…" data-wa-create-form>
                    @csrf
                    <input type="hidden" name="_form" value="create_template">

                    <div class="form-grid">
                        <div class="field">
                            <label for="wa-create-purpose">What is this template for?</label>
                            <select id="wa-create-purpose" name="purpose" data-wa-purpose>
                                <option value="custom" @selected(old('purpose', 'custom') === 'custom')>Custom / Promotional message</option>
                                @foreach($purposeSpecs as $specKey => $spec)
                                    <option value="{{ $specKey }}" @selected(old('purpose') === $specKey)>{{ $spec['label'] }}</option>
                                @endforeach
                            </select>
                            <small id="wa-purpose-help" data-wa-purpose-help>Pick a journey step to automatically apply required placeholders and buttons, or choose Custom.</small>
                        </div>

                        <div class="field">
                            <label for="wa-create-title">Template title</label>
                            <input id="wa-create-title" name="title" type="text" required maxlength="80"
                                placeholder="e.g. Diwali UDO Offer or Welcome Message"
                                value="{{ $createSubmitted ? old('title') : '' }}" data-wa-title>
                            <small>Friendly name — converted automatically into a Meta-safe versioned name.</small>
                            @if($createSubmitted) <x-ui.field-error name="title" /> @endif
                        </div>

                        <div class="field">
                            <label for="wa-create-language">Language</label>
                            <select id="wa-create-language" name="language" required data-wa-language>
                                @foreach($metaLanguages as $langCode => $langLabel)
                                    <option value="{{ $langCode }}" @selected(($createSubmitted ? old('language') : 'en_US') === $langCode)>{{ $langLabel }}</option>
                                @endforeach
                            </select>
                            @if($createSubmitted) <x-ui.field-error name="language" /> @endif
                        </div>

                        <div class="field">
                            <label for="wa-create-category">Meta category</label>
                            <select id="wa-create-category" name="category" required data-wa-category>
                                <option value="MARKETING" @selected(($createSubmitted ? old('category') : 'MARKETING') === 'MARKETING')>Marketing (welcomes, offers, follow-ups)</option>
                                <option value="UTILITY" @selected(($createSubmitted ? old('category') : '') === 'UTILITY')>Utility (confirmations, receipts, updates)</option>
                            </select>
                            @if($createSubmitted) <x-ui.field-error name="category" /> @endif
                        </div>

                        <div class="field">
                            <label for="wa-create-header-type">Header (optional)</label>
                            <select id="wa-create-header-type" name="header_type" data-wa-header-type>
                                <option value="none" @selected(($createSubmitted ? old('header_type', 'none') : 'none') === 'none')>None</option>
                                <option value="text" @selected(($createSubmitted ? old('header_type') : '') === 'text')>Short heading text</option>
                                <option value="document" @selected(($createSubmitted ? old('header_type') : '') === 'document')>Approved PDF brochure (for PDF catalogue)</option>
                                <option value="image" @selected(($createSubmitted ? old('header_type') : '') === 'image')>Approved image brochure (for image catalogue)</option>
                            </select>
                            @if($createSubmitted) <x-ui.field-error name="header_type" /> @endif
                        </div>

                        <div class="field" data-wa-header-text-wrap @if(($createSubmitted ? old('header_type') : 'none') !== 'text') hidden @endif>
                            <label for="wa-create-header-text">Heading text</label>
                            <input id="wa-create-header-text" name="header_text" type="text" maxlength="60"
                                placeholder="e.g. CAI Mahindra UDO"
                                value="{{ $createSubmitted ? old('header_text') : '' }}" data-wa-header-text>
                            @if($createSubmitted) <x-ui.field-error name="header_text" /> @endif
                        </div>
                    </div>

                    <div class="wa-tpl-chips-bar" data-wa-chips-wrap>
                        <span class="wa-tpl-chips-label">Insert variable:</span>
                        <div class="wa-tpl-chips" data-wa-chips>
                            <button class="wa-tpl-chip" type="button" data-wa-insert="@{{1}}" data-wa-example="Raju">+ Customer name (@{{1}})</button>
                        </div>
                    </div>

                    <div class="field">
                        <label for="wa-create-body">Message text</label>
                        <textarea id="wa-create-body" name="body" rows="5" required maxlength="1024"
                            placeholder="Write the WhatsApp message customers will receive..."
                            data-wa-body>{{ $createSubmitted ? old('body') : '' }}</textarea>
                        <small>Up to 1,024 characters. Click any variable chip above to insert dynamic details safely.</small>
                        @if($createSubmitted) <x-ui.field-error name="body" /> @endif
                    </div>

                    <div class="form-grid">
                        <div class="field">
                            <label for="wa-create-footer">Footer note (optional)</label>
                            <input id="wa-create-footer" name="footer" type="text" maxlength="60"
                                placeholder="e.g. CAI Mahindra"
                                value="{{ $createSubmitted ? old('footer') : '' }}" data-wa-footer>
                            @if($createSubmitted) <x-ui.field-error name="footer" /> @endif
                        </div>

                        <div class="field">
                            <label for="wa-create-buttons">Quick-reply buttons (optional, comma-separated)</label>
                            <input id="wa-create-buttons" name="buttons" type="text" maxlength="80"
                                placeholder="e.g. Yes, No"
                                value="{{ $createSubmitted ? (is_array(old('buttons')) ? implode(', ', old('buttons')) : old('buttons')) : '' }}" data-wa-buttons>
                            <small data-wa-buttons-help>Up to 3 short buttons (max 25 chars each). Auto-filled for journey steps that require buttons.</small>
                            @if($createSubmitted) <x-ui.field-error name="buttons" /> @endif
                        </div>
                    </div>

                    <p class="muted wa-tpl-safe-note">Zero-downtime guarantee: if this step already has an active approved template, it keeps sending while Meta reviews your new template.</p>

                    <div class="actions">
                        <button class="btn" type="submit">Submit template to Meta</button>
                        <button class="btn btn-outline" type="button" data-wa-close-create>Cancel</button>
                    </div>
                </form>

                <aside class="wa-tpl-preview-pane" aria-label="Live WhatsApp preview">
                    <div class="wa-tpl-preview-title">Live WhatsApp preview</div>
                    <div class="wa-tpl-phone">
                        <div class="wa-tpl-phone-head">CAI Mahindra</div>
                        <div class="wa-tpl-phone-canvas">
                            <div class="wa-tpl-bubble">
                                <div class="wa-tpl-bubble-header" data-wa-preview-header hidden></div>
                                <div class="wa-tpl-bubble-body" data-wa-preview-body>Your WhatsApp message preview will appear here as you type…</div>
                                <div class="wa-tpl-bubble-footer" data-wa-preview-footer hidden></div>
                                <div class="wa-tpl-bubble-time">10:30 AM</div>
                            </div>
                            <div class="wa-tpl-bubble-buttons" data-wa-preview-buttons hidden></div>
                        </div>
                    </div>
                </aside>
            </div>
        </section>

        {{-- 2. Live Meta Template Library (Full CRUD) --}}
        <section class="card module-section" aria-labelledby="meta-library-title">
            <div class="wa-tpl-section-head">
                <div>
                    <h2 id="meta-library-title">Your WhatsApp templates in Meta</h2>
                    <p class="muted">View live approval status, preview messages, assign templates to CRM steps, edit wording, or safely delete unused templates.</p>
                </div>
            </div>

            <div class="wa-tpl-filters" data-wa-filters>
                <div class="field">
                    <label for="wa-filter-search">Search templates</label>
                    <input id="wa-filter-search" type="search" placeholder="Search by name or message text…" data-wa-filter-search>
                </div>
                <div class="field">
                    <label for="wa-filter-lang">Language</label>
                    <select id="wa-filter-lang" data-wa-filter-lang>
                        <option value="all">All languages</option>
                        <option value="en">English</option>
                        <option value="ta">தமிழ் (Tamil)</option>
                    </select>
                </div>
                <div class="field">
                    <label for="wa-filter-status">Approval status</label>
                    <select id="wa-filter-status" data-wa-filter-status>
                        <option value="all">All statuses</option>
                        <option value="APPROVED">Approved</option>
                        <option value="PENDING">Pending review</option>
                        <option value="REJECTED">Rejected / Paused</option>
                    </select>
                </div>
            </div>

            @if($metaTemplates === [])
                <p class="muted">No WhatsApp templates found in Meta yet. Click <strong>+ Create new template</strong> above to create your first one.</p>
            @else
                <div class="wa-tpl-list" data-wa-list>
                    @foreach($metaTemplates as $tpl)
                        @php
                            $usedFor = \App\Services\MetaTemplateManager::activeMappingsFor($mappedByTemplate, $tpl['name'], $tpl['language']);
                            $isActiveMapped = $usedFor !== [];
                            $statusTone = match ($tpl['status']) {
                                'APPROVED' => 'positive',
                                'PENDING' => 'warning',
                                default => 'negative',
                            };
                            $langLabel = $tpl['locale'] === 'ta' ? 'தமிழ் (ta)' : ($tpl['locale'] === 'en' ? 'English ('.$tpl['language'].')' : $tpl['language']);
                            $isEditingThis = old('_form') === 'edit_template_'.$tpl['id'];
                            $firstMappedPurpose = $usedFor[0]['purpose'] ?? 'custom';
                            $canInPlaceEdit = in_array($tpl['status'], ['APPROVED', 'REJECTED', 'PAUSED'], true);
                            $unsupportedHeader = in_array($tpl['header_format'] ?? null, ['VIDEO', 'LOCATION'], true);
                        @endphp
                        <article class="wa-tpl-card"
                            data-wa-card
                            data-search="{{ mb_strtolower($tpl['name'].' '.$tpl['body'].' '.implode(' ', array_column($usedFor, 'label'))) }}"
                            data-locale="{{ $tpl['locale'] }}"
                            data-status="{{ in_array($tpl['status'], ['APPROVED', 'PENDING'], true) ? $tpl['status'] : 'REJECTED' }}">
                            <div class="wa-tpl-card__top">
                                <div class="wa-tpl-card__identity">
                                    <h3 class="wa-tpl-card__name">{{ $tpl['name'] }}</h3>
                                    <div class="wa-tpl-card__badges">
                                        <x-ui.badge :tone="$statusTone">{{ ucfirst(strtolower($tpl['status'])) }}</x-ui.badge>
                                        <span class="wa-tpl-pill">{{ $langLabel }}</span>
                                        <span class="wa-tpl-pill">{{ ucfirst(strtolower($tpl['category'])) }}</span>
                                        @if($tpl['header_format'])
                                            <span class="wa-tpl-pill">Header: {{ ucfirst(strtolower($tpl['header_format'])) }}</span>
                                        @endif
                                    </div>
                                </div>
                                @if($isActiveMapped)
                                    <div class="wa-tpl-used-for">
                                        @foreach($usedFor as $slot)
                                            <span class="wa-tpl-used-badge">Active: {{ $slot['label'] }}</span>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="muted wa-tpl-unused">Not assigned</span>
                                @endif
                            </div>

                            @if($tpl['rejected_reason'])
                                <p class="wa-tpl-rejected-reason"><strong>Meta rejection reason:</strong> {{ $tpl['rejected_reason'] }}</p>
                            @endif

                            <div class="wa-tpl-card__body">
                                @if($tpl['header_text'])
                                    <div class="wa-tpl-card__header-text">{{ $tpl['header_text'] }}</div>
                                @endif
                                <p class="wa-tpl-card__message">{{ $tpl['body'] }}</p>
                                @if($tpl['footer'])
                                    <p class="wa-tpl-card__footer">{{ $tpl['footer'] }}</p>
                                @endif
                                @if($tpl['buttons'] !== [])
                                    <div class="wa-tpl-card__buttons">
                                        @foreach($tpl['buttons'] as $btnLabel)
                                            <span class="wa-tpl-btn-chip">{{ $btnLabel }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>

                            <div class="wa-tpl-card__actions">
                                {{-- Quick Assign only for APPROVED templates so live flows cannot be broken --}}
                                @if(isset($languages[$tpl['locale']]) && $tpl['status'] === 'APPROVED')
                                    <form method="POST" action="{{ route('admin.settings.message-templates.assign') }}" class="wa-tpl-inline-assign" data-busy-label="Assigning…">
                                        @csrf
                                        <input type="hidden" name="locale" value="{{ $tpl['locale'] }}">
                                        <input type="hidden" name="template_name" value="{{ $tpl['name'] }}">
                                        <input type="hidden" name="meta_language" value="{{ $tpl['language'] }}">
                                        <label class="sr-only" for="assign-{{ $tpl['id'] }}">Assign {{ $tpl['name'] }} to step</label>
                                        <select id="assign-{{ $tpl['id'] }}" name="purpose" required>
                                            <option value="">Assign to step…</option>
                                            @foreach($purposeSpecs as $specKey => $spec)
                                                <option value="{{ $specKey }}">{{ $spec['label'] }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-outline" type="submit">Use this</button>
                                    </form>
                                @endif

                                {{-- Edit (Zero-downtime new version OR in-place when Meta status permits) --}}
                                @if(isset($languages[$tpl['locale']]) && ! $unsupportedHeader)
                                    <details class="wa-tpl-edit-details" @if($isEditingThis && $errors->any()) open @endif>
                                        <summary class="btn btn-outline">Edit</summary>
                                        <form method="POST" action="{{ route('admin.settings.message-templates.update', $tpl['id']) }}" class="wa-tpl-edit-form" data-busy-label="Saving…">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="_form" value="edit_template_{{ $tpl['id'] }}">
                                            <input type="hidden" name="purpose" value="{{ $firstMappedPurpose }}">
                                            <input type="hidden" name="category" value="{{ $tpl['category'] }}">
                                            @if($tpl['header_format'] === 'DOCUMENT')
                                                <input type="hidden" name="header_type" value="document">
                                            @elseif($tpl['header_format'] === 'IMAGE')
                                                <input type="hidden" name="header_type" value="image">
                                            @elseif($tpl['header_format'] === 'TEXT')
                                                <input type="hidden" name="header_type" value="text">
                                                <div class="field">
                                                    <label for="edit-header-{{ $tpl['id'] }}">Heading text</label>
                                                    <input id="edit-header-{{ $tpl['id'] }}" name="header_text" type="text" maxlength="60" value="{{ $isEditingThis ? old('header_text') : $tpl['header_text'] }}">
                                                </div>
                                            @else
                                                <input type="hidden" name="header_type" value="none">
                                            @endif

                                            <div class="field">
                                                <label for="edit-mode-{{ $tpl['id'] }}">How should this update be saved?</label>
                                                <select id="edit-mode-{{ $tpl['id'] }}" name="edit_mode" required>
                                                    <option value="new_version" @selected(($isEditingThis ? old('edit_mode') : 'new_version') === 'new_version')>
                                                        Save as new version (Recommended — keeps current template live until approved)
                                                    </option>
                                                    @if($canInPlaceEdit)
                                                        <option value="in_place" @selected(($isEditingThis ? old('edit_mode') : '') === 'in_place')>
                                                            Edit this template in Meta (pauses until Meta re-approves)
                                                        </option>
                                                    @endif
                                                </select>
                                            </div>

                                            <div class="field">
                                                <label for="edit-body-{{ $tpl['id'] }}">Message text</label>
                                                <textarea id="edit-body-{{ $tpl['id'] }}" name="body" rows="4" required maxlength="1024">{{ $isEditingThis ? old('body') : $tpl['body'] }}</textarea>
                                                @if($tpl['placeholders'] !== [])
                                                    <small>Keep placeholders intact: {{ implode(', ', $tpl['placeholders']) }}</small>
                                                @endif
                                            </div>

                                            <div class="form-grid">
                                                <div class="field">
                                                    <label for="edit-footer-{{ $tpl['id'] }}">Footer (optional)</label>
                                                    <input id="edit-footer-{{ $tpl['id'] }}" name="footer" type="text" maxlength="60" value="{{ $isEditingThis ? old('footer') : $tpl['footer'] }}">
                                                </div>
                                                <div class="field">
                                                    <label for="edit-buttons-{{ $tpl['id'] }}">Quick-reply buttons (comma-separated)</label>
                                                    <input id="edit-buttons-{{ $tpl['id'] }}" name="buttons" type="text" maxlength="80" value="{{ $isEditingThis ? (is_array(old('buttons')) ? implode(', ', old('buttons')) : old('buttons')) : implode(', ', $tpl['buttons']) }}">
                                                </div>
                                            </div>

                                            <div class="actions">
                                                <button class="btn" type="submit">Save &amp; submit to Meta</button>
                                            </div>
                                        </form>
                                    </details>
                                @endif

                                {{-- Safe Delete (blocked when active on any step) --}}
                                @if($isActiveMapped)
                                    <button class="btn btn-outline wa-tpl-delete-disabled" type="button" disabled
                                        title="Switch the active step to another template first before deleting.">Delete (In use)</button>
                                @else
                                    <form method="POST" action="{{ route('admin.settings.message-templates.destroy', $tpl['id']) }}"
                                        data-confirm="Delete {{ $tpl['name'] }} ({{ $tpl['language'] }}) from Meta? Meta locks deleted template names for 30 days."
                                        data-busy-label="Deleting…">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-outline wa-tpl-delete-btn" type="submit">Delete</button>
                                    </form>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
                <p class="muted" data-wa-empty-filter hidden>No templates match your current filter.</p>
            @endif
        </section>
    @endif

    {{-- 3. Journey Step Assignments (Smart Dropdowns when Meta connected + Manual Fallback) --}}
    <section class="card module-section" aria-label="WhatsApp message templates">
        <div class="wa-tpl-section-head">
            <div>
                <h2>Journey step assignments</h2>
                <p class="muted">
                    @if($metaConfigured && $metaTemplates !== [])
                        Choose which approved Meta template is used for each automated CRM message, or click <strong>+ Create</strong> to author a new one for that step.
                    @else
                        Use the template name and language shown in WhatsApp Manager.
                    @endif
                </p>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.settings.update') }}" data-busy-label="Saving…">
            @csrf
            @method('PATCH')

            @php
                $submittedTemplates = (array) old('templates', []);
                $metaByLocale = [];
                foreach ($metaTemplates as $tpl) {
                    $metaByLocale[$tpl['locale']][] = $tpl;
                }
            @endphp

            @foreach($languages as $code => $language)
                @php
                    $localeTemplates = $metaByLocale[$code] ?? [];
                    $useSmartDropdown = $metaConfigured && $localeTemplates !== [];
                @endphp
                <details class="settings-language" @if(($errors->any() && $submittedTemplates !== []) || ($code === 'en' && ! $metaConfigured)) open @endif>
                    <summary>{{ $language }} templates</summary>
                    @foreach($logicalTemplates as $logicalName)
                        @php
                            $key = $code === 'en' ? $logicalName : $logicalName.':'.$code;
                            $mapped = array_replace($templateMap[$key] ?? [], (array) ($submittedTemplates[$key] ?? []));
                            $spec = $purposeSpecs[$logicalName] ?? null;
                            $label = $spec['label'] ?? \Illuminate\Support\Str::headline($logicalName);
                            $currentName = is_string($mapped['name'] ?? null) ? $mapped['name'] : '';
                            $currentLang = is_string($mapped['language'] ?? null) ? $mapped['language'] : ($code === 'en' ? 'en_US' : $code);
                            $selectedOptionId = null;
                            if ($currentName !== '') {
                                $exactMatch = collect($localeTemplates)->first(fn (array $t): bool => $t['name'] === $currentName && $t['language'] === $currentLang);
                                if ($exactMatch !== null) {
                                    $selectedOptionId = $exactMatch['id'];
                                } elseif ($currentLang === $code) {
                                    $legacyMatch = collect($localeTemplates)
                                        ->filter(fn (array $t): bool => $t['name'] === $currentName && $t['locale'] === $code)
                                        ->sortByDesc(fn (array $t): int => $t['status'] === 'APPROVED' ? 1 : 0)
                                        ->first();
                                    $selectedOptionId = $legacyMatch['id'] ?? null;
                                }
                            }
                            $hasCurrentInMeta = $selectedOptionId !== null;
                        @endphp

                        @if($useSmartDropdown)
                            <div class="wa-tpl-map-row">
                                <div class="field">
                                    <label for="map-{{ $key }}">{{ $label }}</label>
                                    <select id="map-{{ $key }}" name="templates[{{ $key }}][name]" data-wa-map-select data-lang-target="map-lang-{{ $key }}">
                                        <option value="" data-lang="{{ $code === 'en' ? 'en_US' : $code }}">Not assigned</option>
                                        @if($currentName !== '' && ! $hasCurrentInMeta)
                                            <option value="{{ $currentName }}" data-lang="{{ $currentLang }}" selected>{{ $currentName }} ({{ $currentLang }} · Not in Meta yet)</option>
                                        @endif
                                        @foreach($localeTemplates as $option)
                                            @php
                                                $isCurrent = $selectedOptionId !== null && $option['id'] === $selectedOptionId;
                                            @endphp
                                            @if($option['status'] === 'APPROVED' || $isCurrent)
                                                <option value="{{ $option['name'] }}"
                                                    data-lang="{{ $option['language'] }}"
                                                    @selected($isCurrent)>
                                                    {{ $option['name'] }} ({{ $option['language'] }}) — [{{ ucfirst(strtolower($option['status'])) }}]
                                                </option>
                                            @endif
                                        @endforeach
                                    </select>
                                    <input type="hidden" id="map-lang-{{ $key }}" name="templates[{{ $key }}][language]" value="{{ $currentLang }}">
                                    @if($spec && $spec['description'] !== '')
                                        <small>{{ $spec['description'] }}</small>
                                    @endif
                                </div>
                                <div class="wa-tpl-map-row__action">
                                    <button class="btn btn-outline" type="button"
                                        data-wa-create-for-purpose="{{ $logicalName }}"
                                        data-wa-create-lang="{{ $code === 'en' ? 'en_US' : $code }}">
                                        + Create
                                    </button>
                                </div>
                            </div>
                        @else
                            <div @class(['form-grid' => $code === 'en'])>
                                <x-ui.input :name="'templates['.$key.'][name]'" :label="$label"
                                    :value="$currentName" maxlength="120" />
                                @if($code === 'en')
                                    <x-ui.input :name="'templates['.$key.'][language]'" :label="$label.' language code'"
                                        :value="is_string($mapped['language'] ?? null) ? $mapped['language'] : 'en'" maxlength="16" />
                                @else
                                    <input type="hidden" name="templates[{{ $key }}][language]" value="{{ $code }}">
                                @endif
                            </div>
                        @endif
                    @endforeach
                </details>
            @endforeach
            <div class="actions">
                <button class="btn" type="submit">Save template mapping</button>
            </div>
        </form>
    </section>

    <script src="{{ asset('js/whatsapp-templates.js') }}" defer></script>
@endsection
