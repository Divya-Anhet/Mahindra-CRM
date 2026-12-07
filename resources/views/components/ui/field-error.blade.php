@props(['name', 'id' => null])

@error($name)
    <p class="field-error" id="{{ $id ?? $name }}-error">{{ $message }}</p>
@enderror
