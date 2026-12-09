<form method="GET" action="{{ request()->routeIs('admin.leads.index') ? route('admin.leads.index') : route('admin.analytics') }}" class="card filter-grid" style="margin-block-end: var(--s4);">
    @if(request()->routeIs('admin.leads.index'))
        <x-ui.input name="query" label="Search name or WhatsApp number" :value="request('query')" />
        <x-ui.select name="source" label="Source">
            <option value="">All sources</option>
            <option value="qr" @selected(request('source') === 'qr')>Visit QR</option>
            <option value="referral" @selected(request('source') === 'referral')>Referral</option>
        </x-ui.select>
        <x-ui.select name="status" label="Lead status">
            <option value="">All statuses</option>
            @foreach(\App\Enums\LeadStatus::cases() as $status)
                <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ ucfirst(str_replace('_', ' ', $status->value)) }}</option>
            @endforeach
        </x-ui.select>
    @endif
    <x-ui.select name="salesperson_id" label="Staff member">
        <option value="">All staff</option>
        @foreach($salespeople as $person)
            <option value="{{ $person->id }}" @selected((string) $person->id === request('salesperson_id'))>{{ $person->name }}</option>
        @endforeach
    </x-ui.select>
    <x-ui.select name="stand_id" label="Stand">
        <option value="">All stands</option>
        @foreach($stands as $stand)
            <option value="{{ $stand->id }}" @selected((string) $stand->id === request('stand_id'))>{{ $stand->name }}</option>
        @endforeach
    </x-ui.select>
    <x-ui.input name="from" label="From date (IST)" type="date" :value="request('from')" />
    <x-ui.input name="to" label="To date (IST)" type="date" :value="request('to')" />
    <div class="actions"><button class="btn" type="submit">Apply filters</button></div>
</form>
