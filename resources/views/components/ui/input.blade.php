@props(['name', 'label', 'value' => null, 'type' => 'text', 'help' => null, 'span' => false, 'id' => null])

@php($id ??= $name)

<div @class(['field', 'span-all' => $span])>
    <label for="{{ $id }}">{{ $label }}</label>
    @php($description = trim(($help ? $id.'-help ' : '').($errors->has($name) ? $id.'-error' : '')))
    @if($type === 'textarea')
        <textarea id="{{ $id }}" name="{{ $name }}" {{ $attributes }}
            @error($name) aria-invalid="true" @enderror
            @if($description) aria-describedby="{{ $description }}" @endif>{{ old($name, $value) }}</textarea>
    @else
        <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" {{ $attributes }}
            @if($type !== 'password') value="{{ old($name, $value) }}" @endif
            @error($name) aria-invalid="true" @enderror
            @if($description) aria-describedby="{{ $description }}" @endif>
    @endif
    @if($help)
        <small id="{{ $id }}-help">{{ $help }}</small>
    @endif
    <x-ui.field-error :name="$name" :id="$id" />
</div>
