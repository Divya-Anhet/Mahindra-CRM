@props(['id', 'title'])

<dialog id="{{ $id }}" class="dialog" aria-labelledby="{{ $id }}-title">
    <h2 id="{{ $id }}-title">{{ $title }}</h2>
    <div>{{ $slot }}</div>
    <form method="dialog"><button class="btn btn-outline">Close</button></form>
</dialog>
