@extends('layouts.contentNavbarLayout')

@section('title', 'Import customers')

@section('content')
    <div class="page-heading">
        <div><h1>Import customers</h1><p>You review every row before anything is saved.</p></div>
        <a class="btn btn-outline" href="{{ route('admin.customers.index') }}"><x-ui.icon name="left" /> Customers</a>
    </div>
    <section class="card narrow" aria-labelledby="upload-title">
        <h2 id="upload-title">Upload a file</h2>
        <form method="POST" action="{{ route('admin.customer-imports.store') }}" enctype="multipart/form-data" class="settings-form" data-busy-label="Checking the file…">
            @csrf
            <x-ui.input name="file" label="Customer file (CSV)" type="file" accept=".csv,text/csv" required
                help="The first row needs Name and Mobile columns. Address, Stand, Latitude and Longitude are optional. In Excel, save the sheet as CSV UTF-8." />
            <div class="actions"><button class="btn" type="submit">Upload and review</button></div>
        </form>
    </section>
    <section class="card module-section" aria-labelledby="imports-title">
        <h2 id="imports-title">Previous files</h2>
        <div class="table-responsive">
            <table class="resource-table">
                <thead><tr><th scope="col">File</th><th scope="col">Uploaded (IST)</th><th scope="col">Status</th><th scope="col">Result</th></tr></thead>
                <tbody>
                    @forelse($imports as $import)
                        <tr>
                            <td data-label="File">@if($import->status === 'review')<a href="{{ route('admin.customer-imports.show', $import) }}">{{ $import->file_name }}</a>@else{{ $import->file_name }}@endif</td>
                            <td data-label="Uploaded (IST)">{{ \App\Support\DisplayTime::format($import->created_at) }}<br>{{ $import->uploadedBy->name }}</td>
                            <td data-label="Status">{{ ['review' => 'Waiting for review', 'saved' => 'Saved', 'discarded' => 'Discarded'][$import->status] }}</td>
                            <td data-label="Result">@if($import->summary){{ $import->summary['created'] }} added, {{ $import->summary['linked'] }} linked, {{ $import->summary['existing'] }} present, {{ $import->summary['skipped'] }} skipped @else — @endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>No files uploaded yet.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    {{ $imports->links() }}
@endsection
