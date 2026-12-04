@extends('layouts.contentNavbarLayout')

@section('title', 'Add vehicle model')

@section('content')
    <a class="back-link" href="{{ route('admin.models.index') }}"><x-ui.icon name="left" /> Back to models</a>
    <div class="page-heading">
        <div>
            <h1>Add vehicle model</h1>
            <p>Register a selectable vehicle model for WhatsApp catalog delivery.</p>
        </div>
    </div>
    <section class="card narrow">
        <form method="POST" action="{{ route('admin.models.store') }}" class="form-grid" data-busy-label="Saving…">
            @csrf
            <x-ui.input name="code" label="Model code" placeholder="UDO" maxlength="64" required />
            <x-ui.input name="display_name" label="Display name" placeholder="Mahindra UDO" maxlength="150" required />
            <x-ui.input name="sort_order" label="Sort order" type="number" min="0" :value="$model->sort_order" />
            <x-ui.select name="active" label="Status" required>
                <option value="1" selected>Active</option>
                <option value="0">Inactive</option>
            </x-ui.select>
            <div class="actions span-all">
                <button class="btn" type="submit">Save model</button>
                <a href="{{ route('admin.models.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
