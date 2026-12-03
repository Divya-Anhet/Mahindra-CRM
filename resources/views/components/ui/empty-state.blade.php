@props(['icon' => 'search'])

<div class="empty-state">
    <x-ui.icon :name="$icon" />
    <p>{{ $slot }}</p>
</div>
