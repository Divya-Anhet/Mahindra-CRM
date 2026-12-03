@props(['name', 'label', 'value' => null, 'type' => 'text', 'help' => null, 'span' => false])

<div @class(['field', 'span-all' => $span])>
    <label for="{{ $name }}">{{ $label }}</label>
    @php($description = trim(($help ? $name.'-help ' : '').($errors->has($name) ? $name.'-error' : '')))
    @if($type === 'textarea')
        <textarea id="{{ $name }}" name="{{ $name }}" {{ $attributes }}
            @error($name) aria-invalid="true" @enderror
            @if($description) aria-describedby="{{ $description }}" @endif>{{ old($name, $value) }}</textarea>
    @else
        <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}" {{ $attributes }}
            @if($type !== 'password') value="{{ old($name, $value) }}" @endif
            @error($name) aria-invalid="true" @enderror
            @if($description) aria-describedby="{{ $description }}" @endif>
    @endif
    @if($help)
        <small id="{{ $name }}-help">{{ $help }}</small>
    @endif
    <x-ui.field-error :name="$name" />
</div>
