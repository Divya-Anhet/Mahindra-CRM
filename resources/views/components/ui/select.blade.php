@props(['name', 'label', 'help' => null, 'id' => null])

@php($id ??= $name)

<div class="field">
    <label for="{{ $id }}">{{ $label }}</label>
    @php($description = trim(($help ? $id.'-help ' : '').($errors->has($name) ? $id.'-error' : '')))
    <select id="{{ $id }}" name="{{ $name }}" {{ $attributes }}
        @error($name) aria-invalid="true" @enderror
        @if($description) aria-describedby="{{ $description }}" @endif>
        {{ $slot }}
    </select>
    @if($help)
        <small id="{{ $id }}-help">{{ $help }}</small>
    @endif
    <x-ui.field-error :name="$name" :id="$id" />
</div>
