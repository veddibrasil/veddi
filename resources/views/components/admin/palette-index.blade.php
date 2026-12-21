@props(['entries' => []])

{{-- Telas fora da sidebar que a busca (Ctrl+K) precisa achar. Fica escondido: a busca lê os links daqui. --}}
@if ($entries !== [])
    <div hidden aria-hidden="true" data-palette-index>
        @foreach ($entries as $entry)
            <a href="{{ $entry['url'] }}" tabindex="-1">{{ $entry['label'] }}</a>
        @endforeach
    </div>
@endif
