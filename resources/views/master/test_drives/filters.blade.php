<form aria-label="Test-drive filters" method="GET" action="{{ route('admin.test-drives.index') }}" class="card filter-grid" style="margin-block-end: var(--s4);">
        @foreach($listScope as $field => $value)
            @if($value !== null)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endif
        @endforeach
        <x-ui.select name="filter" label="Test-drive status">
            <option value="">All test drives</option>
            @foreach(['confirmed' => 'Test Drive Confirmed', 'scheduled' => 'Test Drive Scheduled', 'pending' => 'Pending', 'd1' => 'D+1 Follow-up', 'd2' => 'D+2 Escalation'] as $key => $label)
                <option value="{{ $key }}" @selected(request('filter') === $key)>{{ $label }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.input name="booked_date" label="Test Drive Booked Date (IST)" type="date" :value="request('booked_date')" />
        <div class="actions">
            <button class="btn" type="submit">{{ request()->routeIs('dashboard') ? 'View test drives' : 'Apply filters' }}</button>
            @if(request()->routeIs('admin.test-drives.index') && ($listScope || request()->filled('filter') || request()->filled('booked_date')))
                <a class="btn btn-outline" href="{{ route('admin.test-drives.index') }}">Clear filters</a>
            @endif
        </div>
    </form>
