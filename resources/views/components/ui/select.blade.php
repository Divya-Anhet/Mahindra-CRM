@props(['name', 'label', 'help' => null])

<div class="field">
    <label for="{{ $name }}">{{ $label }}</label>
    @php($description = trim(($help ? $name.'-help ' : '').($errors->has($name) ? $name.'-error' : '')))
    <select id="{{ $name }}" name="{{ $name }}" {{ $attributes }}
        @error($name) aria-invalid="true" @enderror
        @if($description) aria-describedby="{{ $description }}" @endif>
        {{ $slot }}
    </select>
    @if($help)
        <small id="{{ $name }}-help">{{ $help }}</small>
    @endif
    <x-ui.field-error :name="$name" />
</div>
