@php
    $selectedLanguage = old('language', request()->input('language', 'en'));
@endphp
<div class="field">
    <label for="driver-language">Language</label>
    <select name="language" id="driver-language" aria-describedby="language-note">
        @foreach(\App\Support\UdoLanguage::SELECTABLE as $code => $nativeName)
            <option lang="{{ $code }}" value="{{ $code }}" @selected($code !== 'en' && $selectedLanguage === $code)>{{ $nativeName }}</option>
        @endforeach
    </select>
    <small id="language-note" data-language-note hidden>WhatsApp updates depend on approved content in your language. Review the original consent notice below.</small>
</div>
<script src="{{ asset('js/driver-language.js') }}?v={{ filemtime(public_path('js/driver-language.js')) }}" defer></script>
