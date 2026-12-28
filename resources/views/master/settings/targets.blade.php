@extends('layouts.contentNavbarLayout')

@section('title', 'Targets & rules')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Targets &amp; rules</h1>
            <p>Limits, targets and counting rules start on the first of a month. Past months keep the rules they had.</p>
        </div>
        @can('manage-master-data')
            <a class="btn btn-outline" href="{{ route('admin.settings.show') }}"><x-ui.icon name="left" /> Settings</a>
        @endcan
    </div>

    <form method="GET" action="{{ route('admin.settings.targets.show') }}" class="filters">
        <x-ui.select name="salesperson_id" label="Show values for">
            <option value="">Everyone</option>
            @foreach($salespeople as $person)
                <option value="{{ $person->id }}" @selected($salesperson?->id === $person->id)>{{ $person->name }}</option>
            @endforeach
        </x-ui.select>
        <button class="btn btn-outline" type="submit">Show</button>
    </form>

    @if($salesperson)
        <p class="muted">A value saved here replaces the value for everyone, for {{ $salesperson->name }} only. Leave a field blank to use the value for everyone.</p>
    @endif

    @foreach($groups as $entry)
        @php
            $group = $entry['group'];
            $submitted = old('group') === $group->value;
        @endphp
        <section class="card module-section" id="{{ $group->value }}" aria-labelledby="{{ $group->value }}-title">
            <h2 id="{{ $group->value }}-title">{{ $group->title() }}</h2>
            <p class="muted">{{ $group->summary() }}</p>

            @if($group === \App\Enums\TargetRuleGroup::Distances && isset($geofenceReadiness) && $geofenceReadiness !== null)
                <div class="geofence-readiness" aria-label="Showroom geofence setup status">
                    <div class="geofence-readiness__title">Showroom attendance geofence checklist</div>
                    <ul class="geofence-readiness__list">
                        <li class="geofence-readiness__item">
                            <x-ui.badge :tone="$geofenceReadiness['attendance_radius_metres'] !== null ? 'positive' : 'warning'">
                                {{ $geofenceReadiness['attendance_radius_metres'] !== null ? 'Radius: '.number_format($geofenceReadiness['attendance_radius_metres']).' m' : '1. Set radius below' }}
                            </x-ui.badge>
                        </li>
                        <li class="geofence-readiness__item">
                            <x-ui.badge :tone="$geofenceReadiness['showrooms_with_coords'] > 0 ? 'positive' : 'warning'">
                                Showrooms pinned: {{ $geofenceReadiness['showrooms_with_coords'] }} / {{ $geofenceReadiness['active_showrooms'] }}
                            </x-ui.badge>
                            @can('manage-master-data')
                                <a href="{{ route('admin.showrooms.index') }}">Set showroom map pin</a>
                            @endcan
                        </li>
                        <li class="geofence-readiness__item">
                            <x-ui.badge :tone="$geofenceReadiness['salespeople_ready'] > 0 && $geofenceReadiness['salespeople_ready'] === $geofenceReadiness['active_salespeople'] ? 'positive' : 'warning'">
                                {{ $geofenceReadiness['team_scoped'] ? 'Team salespeople' : 'Salespeople' }} assigned to a pinned showroom: {{ $geofenceReadiness['salespeople_ready'] }} / {{ $geofenceReadiness['active_salespeople'] }}
                            </x-ui.badge>
                            @can('manage-master-data')
                                <a href="{{ route('admin.users.index') }}">Assign showrooms</a>
                            @endcan
                        </li>
                    </ul>
                </div>
            @endif

            <div class="table-responsive">
                <table class="resource-table">
                    <thead><tr><th scope="col">Setting</th><th scope="col">Now</th><th scope="col">Scheduled</th></tr></thead>
                    <tbody>
                        @foreach($entry['fields'] as $key => $field)
                            <tr>
                                <td data-label="Setting">{{ $field['label'] }}</td>
                                <td data-label="Now"><div>
                                    {{ $group->display($key, $field['value']) }}
                                    @if($salesperson) <span class="muted">({{ $field['overridden'] ? 'own value' : 'same as everyone' }})</span> @endif
                                </div></td>
                                <td data-label="Scheduled"><div>
                                    @forelse($field['scheduled'] as $change)
                                        <div>{{ $change->effective_from->format('d M Y') }}:
                                            {{ $salesperson && $change->value === null ? 'Same as everyone' : $group->display($key, $change->value) }}</div>
                                    @empty
                                        <span class="muted">No change</span>
                                    @endforelse
                                </div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @can('manage-master-data')
                <details class="settings-language" @if($submitted && $errors->any()) open @endif>
                    <summary>Change {{ $group->title() }}</summary>
                    <form method="POST" action="{{ route('admin.settings.targets.update', $group) }}" data-busy-label="Saving…">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="group" value="{{ $group->value }}">
                        @if($salesperson)
                            <input type="hidden" name="salesperson_id" value="{{ $salesperson->id }}">
                        @endif
                        <div class="form-grid">
                            @foreach($entry['fields'] as $key => $field)
                                @php
                                    $blank = $salesperson ? 'Same as everyone' : $field['blank'];
                                    $saved = $field['form_value'];
                                    $selected = match (true) {
                                        $submitted => old($key),
                                        is_bool($saved) => (string) (int) $saved,
                                        default => $saved,
                                    };
                                @endphp
                                @switch($field['type'])
                                    @case('integer')
                                    @case('decimal')
                                        <x-ui.input :name="$key" :label="$field['label']" :value="$saved" type="number"
                                            :min="$field['type'] === 'integer' ? 1 : 0.01" :step="$field['type'] === 'integer' ? 1 : 0.01"
                                            :help="isset($field['help']) ? $field['help'].' Blank: '.$blank : 'Blank: '.$blank" />
                                        @break
                                    @case('boolean')
                                        <x-ui.select :name="$key" :label="$field['label']">
                                            <option value="">{{ $blank }}{{ $salesperson ? '' : ' (default)' }}</option>
                                            <option value="1" @selected($selected === '1')>Yes</option>
                                            <option value="0" @selected($selected === '0')>No</option>
                                        </x-ui.select>
                                        @break
                                    @case('choice')
                                        <x-ui.select :name="$key" :label="$field['label']">
                                            <option value="">{{ $blank }}{{ $salesperson ? '' : ' (default)' }}</option>
                                            @foreach($field['options'] as $option => $label)
                                                <option value="{{ $option }}" @selected($selected === $option)>{{ $label }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        @break
                                    @case('choices')
                                        <fieldset class="settings-fields">
                                            <legend>{{ $field['label'] }}</legend>
                                            <input type="hidden" name="{{ $key }}" value="">
                                            @foreach($field['options'] as $option => $label)
                                                <label class="checkbox-row">
                                                    <input type="checkbox" name="{{ $key }}[]" value="{{ $option }}" @checked(in_array($option, (array) $selected, true))>
                                                    <span>{{ $label }}</span>
                                                </label>
                                            @endforeach
                                            <small class="muted">None selected: {{ $blank }}</small>
                                            <x-ui.field-error :name="$key" />
                                        </fieldset>
                                        @break
                                    @case('list')
                                        <div class="field">
                                            <label for="{{ $key }}">{{ $field['label'] }}</label>
                                            <input id="{{ $key }}" name="{{ $key }}" type="text" value="{{ is_array($selected) ? implode(', ', $selected) : $selected }}"
                                                aria-describedby="{{ $key }}-help" @error($key) aria-invalid="true" @enderror>
                                            <small id="{{ $key }}-help">{{ $field['help'] }}</small>
                                            <x-ui.field-error :name="$key" />
                                        </div>
                                        @break
                                @endswitch
                            @endforeach

                            @if($group->startsMonthly())
                                <div class="field">
                                    <label for="{{ $group->value }}-starts-on">Starts from</label>
                                    <input id="{{ $group->value }}-starts-on" name="starts_on" type="month" required
                                        min="{{ $entry['earliest']->format('Y-m') }}"
                                        value="{{ $submitted ? old('starts_on') : $entry['earliest']->format('Y-m') }}"
                                        aria-describedby="{{ $group->value }}-starts-on-help">
                                    <small id="{{ $group->value }}-starts-on-help">Starts on the first of the month.</small>
                                    @if($submitted) <x-ui.field-error name="starts_on" :id="$group->value.'-starts-on'" /> @endif
                                </div>
                            @elseif($group->startsOnDate())
                                <div class="field">
                                    <label for="{{ $group->value }}-starts-on">Starts from</label>
                                    <input id="{{ $group->value }}-starts-on" name="starts_on" type="date" required
                                        min="{{ $entry['earliest']->toDateString() }}"
                                        value="{{ $submitted ? old('starts_on') : $entry['earliest']->toDateString() }}"
                                        aria-describedby="{{ $group->value }}-starts-on-help">
                                    <small id="{{ $group->value }}-starts-on-help">Defaults to today (applies immediately), or pick a future date. Past trips keep their trip-date rate.</small>
                                    @if($submitted) <x-ui.field-error name="starts_on" :id="$group->value.'-starts-on'" /> @endif
                                </div>
                            @endif
                        </div>
                        @if(! $group->startsMonthly() && ! $group->startsOnDate())
                            <p class="muted">This change applies as soon as you save it.</p>
                        @endif
                        <div class="actions"><button class="btn" type="submit">Save</button></div>
                    </form>
                </details>
            @endcan
        </section>
    @endforeach

    <section class="card module-section" aria-labelledby="history-title">
        <h2 id="history-title">Change history</h2>
        @if($history->isEmpty())
            <p class="muted">No values have been changed yet.</p>
        @else
            <div class="table-responsive">
                <table class="resource-table">
                    <thead><tr><th scope="col">Changed</th><th scope="col">By</th><th scope="col">Setting</th><th scope="col">From</th><th scope="col">To</th><th scope="col">Starts</th></tr></thead>
                    <tbody>
                        @foreach($history as $change)
                            @php
                                $key = $change->after_json['key'];
                                $group = \App\Enums\TargetRuleGroup::forKey($key);
                                $show = fn ($value) => $salesperson && $value === null ? 'Same as everyone' : $group->display($key, $value);
                            @endphp
                            <tr>
                                <td data-label="Changed">{{ \App\Support\DisplayTime::format($change->created_at) }}</td>
                                <td data-label="By">{{ $change->actor?->name ?? 'System' }}</td>
                                <td data-label="Setting">{{ $group->fields()[$key]['label'] }}</td>
                                <td data-label="From">{{ $show($change->before_json['value'] ?? null) }}</td>
                                <td data-label="To">{{ $show($change->after_json['value'] ?? null) }}</td>
                                <td data-label="Starts">{{ \Carbon\CarbonImmutable::parse($change->after_json['effective_from'])->format('d M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $history->links() }}
        @endif
    </section>
@endsection
