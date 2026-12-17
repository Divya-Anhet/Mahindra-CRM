<form aria-label="Test-drive filters" method="GET" action="{{ route('admin.test-drives.index') }}" class="card filter-grid" style="margin-block-end: var(--s4);">
        <x-ui.select name="filter" label="Test-drive status">
            <option value="">All test drives</option>
            @foreach(['confirmed' => 'Test Drive Confirmed', 'scheduled' => 'Test Drive Scheduled', 'pending' => 'Pending', 'd1' => 'D+1 Follow-up', 'd2' => 'D+2 Escalation'] as $key => $label)
                <option value="{{ $key }}" @selected(request('filter') === $key)>{{ $label }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.input name="booked_date" label="Test Drive Booked Date (IST)" type="date" :value="request('booked_date')" />
        <div class="actions"><button class="btn" type="submit">Apply filters</button></div>
    </form>