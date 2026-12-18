@php($isLeads = request()->routeIs('admin.leads.index'))
<form method="GET" action="{{ $isLeads ? route('admin.leads.index') : route('admin.analytics') }}" class="card filter-grid filter-grid--5" style="margin-block-end: var(--s4);">
    @if(request()->routeIs('admin.leads.index'))
        @if(request()->boolean('drive_period'))
            <input type="hidden" name="drive_period" value="1">
        @endif
        <x-ui.select name="dashboard_metric" label="Dashboard metric">
            <option value="">All leads</option>
            @foreach(['vehicle_bookings' => 'Total Bookings', 'retail_conversions' => 'Retail Conversions', 'referral_leads' => 'Referral Leads', 'referral_conversions' => 'Successful Referral Conversions'] as $metric => $label)
                <option value="{{ $metric }}" @selected(request('dashboard_metric') === $metric)>{{ $label }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.input name="query" label="Search name or WhatsApp number" :value="request('query')" />
        <x-ui.select name="purchase_interest" label="Purchase interest">
            <option value="">All responses</option>
            <option value="yes" @selected(request('purchase_interest') === 'yes')>Interested</option>
            <option value="no" @selected(request('purchase_interest') === 'no')>Declined</option>
        </x-ui.select>
        <x-ui.select name="test_drive_stage" label="Test-drive stage">
            <option value="">All test-drive stages</option>
            @foreach(['requested' => 'Requested', 'confirmed' => 'Customer said yes', 'scheduled' => 'Scheduled', 'pending' => 'Attendance pending', 'attended' => 'Attended'] as $stage => $label)
                <option value="{{ $stage }}" @selected(request('test_drive_stage') === $stage)>{{ $label }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="source" label="Source">
            <option value="">All sources</option>
            <option value="qr" @selected(request('source') === 'qr')>Visit QR</option>
            <option value="general_qr" @selected(request('source') === 'general_qr')>General QR</option>
            <option value="manual" @selected(request('source') === 'manual')>Manual entry</option>
            <option value="website" @selected(request('source') === 'website')>Website sales enquiry</option>
            <option value="whatsapp" @selected(request('source') === 'whatsapp')>WhatsApp chatbot</option>
            <option value="referral" @selected(request('source') === 'referral')>Referral</option>
        </x-ui.select>
        <x-ui.select name="referral" label="Referral">
            <option value="">All leads</option>
            <option value="yes" @selected(request('referral') === 'yes')>Referral leads</option>
            <option value="no" @selected(request('referral') === 'no')>Non-referral leads</option>
        </x-ui.select>
        @php($stageField = request()->filled('reached_status') ? 'reached_status' : 'status')
        <x-ui.select :name="$stageField" :label="$stageField === 'reached_status' ? 'Stage reached' : 'Lead status'">
            <option value="">All statuses</option>
            @foreach(\App\Enums\LeadStatus::cases() as $status)
                <option value="{{ $status->value }}" @selected(request($stageField) === $status->value)>{{ $status->label() }}</option>
            @endforeach
        </x-ui.select>
    @endif
    <x-ui.select name="classification" label="Classification">
        <option value="">All classifications</option>
        @foreach(\App\Enums\LeadClassification::cases() as $classification)
            <option value="{{ $classification->value }}" @selected(request('classification') === $classification->value)>{{ $classification->label() }}</option>
        @endforeach
    </x-ui.select>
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
    @if($isLeads && request()->boolean('drive_period'))
        <input type="hidden" name="drive_period" value="1">
    @endif
    <x-ui.input name="from" :label="$isLeads && request()->boolean('drive_period') ? 'From test-drive date (IST)' : 'From date (IST)'" type="date" :value="request('from')" />
    <x-ui.input name="to" label="To date (IST)" type="date" :value="request('to')" />
    <div class="filter-actions">
        <a class="btn btn-outline" href="{{ $isLeads ? route('admin.leads.index') : route('admin.analytics') }}">Reset</a>
        @can('manage-data-rights')
            <button class="btn btn-outline" type="submit"
                formaction="{{ $isLeads ? route('admin.reports.leads.export') : route('admin.reports.performance.export') }}">
                Download CSV
            </button>
        @endcan
        <button class="btn" type="submit">Apply filters</button>
    </div>
</form>
