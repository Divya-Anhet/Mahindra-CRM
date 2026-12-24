@extends('layouts.contentNavbarLayout')

@section('title', 'Auto stands')

@section('content')
    <div class="page-heading">
        <div><h1>Auto stands</h1><p>Find stands by name, locality or classification.</p></div>
        <a class="btn" href="{{ route('admin.stands.create') }}"><x-ui.icon name="plus" /> Add auto stand</a>
    </div>
    <section class="card" aria-label="Auto stand records">
        <form class="filters" method="GET" action="{{ route('admin.stands.index') }}" data-busy-label="Filtering…">
            <x-ui.input name="query" label="Name or locality" :value="$search" maxlength="150" />
            <x-ui.select name="category" label="Classification">
                <option value="">All classifications</option>
                <option value="weak" @selected($category === 'weak')>Weak</option>
                @if(config('udo.warm_category_enabled') && $thresholds?->warm_max !== null)
                    <option value="warm" @selected($category === 'warm')>Warm</option>
                @endif
                <option value="hot" @selected($category === 'hot')>Hot</option>
            </x-ui.select>
            <button class="btn btn-outline" type="submit"><x-ui.icon name="search" /> Filter</button>
            @if($search || $category)
                <a class="btn btn-outline" href="{{ route('admin.stands.index') }}">Clear filters</a>
            @endif
        </form>
        <div class="table-responsive">
            <table class="resource-table" role="table" aria-label="Auto stands">
                <thead role="rowgroup"><tr role="row"><th scope="col">Name</th><th scope="col">Locality</th><th scope="col">Auto count</th><th scope="col">Customers</th><th scope="col">Classification</th><th scope="col">Last visit (IST)</th><th scope="col">Leads</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                <tbody role="rowgroup">
                    @forelse($stands as $stand)
                        @php($classification = $stand->category($thresholds))
                        <tr role="row">
                            <td data-label="Name">{{ $stand->name }}</td>
                            <td data-label="Locality">{{ $stand->locality }}
                                @if($stand->lat !== null && $stand->lng !== null)
                                    <br><a href="https://www.openstreetmap.org/?mlat={{ $stand->lat }}&amp;mlon={{ $stand->lng }}#map=17/{{ $stand->lat }}/{{ $stand->lng }}" rel="noreferrer">View on map</a>
                                @endif
                            </td>
                            <td data-label="Auto count">{{ $stand->auto_count }}</td>
                            <td data-label="Customers"><a href="{{ route('admin.customers.index', ['stand_id' => $stand->id]) }}">{{ $stand->customers_count }}</a></td>
                            <td data-label="Classification"><x-ui.badge :tone="$classification ?? 'neutral'">{{ ucfirst($classification ?? 'unclassified') }}</x-ui.badge></td>
                            <td data-label="Last visit (IST)">{{ \App\Support\DisplayTime::format($stand->last_visit_at) ?? '—' }}</td>
                            <td data-label="Leads"><a href="{{ route('admin.leads.index', ['stand_id' => $stand->id]) }}">{{ $stand->leads_count }}</a></td>
                            <td data-label="Status"><x-ui.badge :tone="$stand->active ? 'positive' : 'neutral'">{{ $stand->active ? 'Active' : 'Inactive' }}</x-ui.badge></td>
                            <td data-label="Action"><a href="{{ route('admin.stands.edit', $stand) }}" aria-label="Edit {{ $stand->name }}">Edit <x-ui.icon name="right" /></a></td>
                        </tr>
                    @empty
                        <tr role="row"><td colspan="9" class="empty-cell"><x-ui.empty-state>{{ $search || $category ? 'No auto stands match these filters.' : 'No auto stands found.' }}</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $stands->links('pagination::simple-bootstrap-5') }}
    </section>
@endsection
