@props(['type' => 'notice'])

<div {{ $attributes->class(['feedback', 'feedback--'.$type]) }} role="{{ $type === 'error' ? 'alert' : 'status' }}">
    <x-ui.icon :name="$type === 'success' ? 'check' : 'info'" />
    <div>{{ $slot }}</div>
</div>
