@extends('layouts.contentNavbarLayout')

@section('title', 'Models & catalog')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Models &amp; catalog</h1>
            <p>Manage active vehicle models and private approved catalog assets for WhatsApp delivery.</p>
        </div>
        <a class="btn" href="{{ route('admin.models.create') }}"><x-ui.icon name="plus" /> Add model</a>
    </div>

    @forelse($models as $model)
        <section class="card" style="margin-block-end: var(--s5);" aria-labelledby="model-{{ $model->id }}">
            <div class="page-heading" style="margin-block-end: var(--s4);">
                <div>
                    <h2 id="model-{{ $model->id }}">{{ $model->display_name }} ({{ $model->code }})</h2>
                    <p>Sort order: {{ $model->sort_order }}</p>
                </div>
                <x-ui.badge :tone="$model->active ? 'positive' : 'neutral'">{{ $model->active ? 'Active' : 'Inactive' }}</x-ui.badge>
            </div>

            <div class="table-responsive">
                <table class="resource-table catalog-assets-table" role="table" aria-label="Catalog assets for {{ $model->display_name }}">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col">File</th>
                            <th scope="col">Type</th>
                            <th scope="col">Language</th>
                            <th scope="col">Version</th>
                            <th scope="col">Approval</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @forelse($model->catalogAssets as $asset)
                            <tr role="row">
                                <td data-label="File">{{ $asset->original_name }}</td>
                                <td data-label="Type">{{ strtoupper($asset->file_type) }}</td>
                                <td data-label="Language">{{ $asset->language }}</td>
                                <td data-label="Version">{{ $asset->version }}</td>
                                <td data-label="Approval">
                                    <x-ui.badge :tone="$asset->approved ? 'positive' : 'warm'">
                                        {{ $asset->approved ? 'Approved' : 'Pending approval' }}
                                    </x-ui.badge>
                                    @if($asset->approved_at)
                                        <br><small>{{ \App\Support\DisplayTime::format($asset->approved_at) }}</small>
                                    @endif
                                </td>
                                <td data-label="Action">
                                    <form method="POST" action="{{ route('admin.assets.update', $asset) }}" data-busy-label="Saving…">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="approved" value="{{ $asset->approved ? '0' : '1' }}">
                                        <button class="btn btn-outline" type="submit">
                                            {{ $asset->approved ? 'Unapprove' : 'Approve' }}
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr role="row">
                                <td colspan="6" class="empty-cell">
                                    <x-ui.empty-state>No catalog assets uploaded for {{ $model->display_name }}.</x-ui.empty-state>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <form method="POST" action="{{ route('admin.models.assets.store', $model) }}" enctype="multipart/form-data" style="margin-top: var(--s5);" data-busy-label="Uploading…">
                @csrf
                <h3>Upload private catalog asset</h3>
                <div class="form-grid" style="margin-top: var(--s3);">
                    <x-ui.select name="file_type" label="File type" required>
                        <option value="pdf">PDF</option>
                        <option value="image">Image (JPG/PNG/WebP)</option>
                    </x-ui.select>
                    <x-ui.input name="language" label="Language" value="en" maxlength="8" required />
                    <x-ui.input name="version" label="Version" placeholder="v1" maxlength="64" required />
                    <div class="field">
                        <label for="file-{{ $model->id }}">Catalog file (private disk, max 10 MB)</label>
                        <input id="file-{{ $model->id }}" name="file" type="file" required>
                        <x-ui.field-error name="file" />
                    </div>
                </div>
                <div class="actions">
                    <button class="btn btn-outline" type="submit">Upload asset</button>
                </div>
            </form>
        </section>
    @empty
        <section class="card">
            <x-ui.empty-state>No vehicle models configured yet.</x-ui.empty-state>
        </section>
    @endforelse
@endsection
