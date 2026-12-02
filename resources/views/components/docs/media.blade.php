@props(['file', 'alt'])

{{-- Foto ou vídeo de public/images/docs; some enquanto o arquivo não existir. --}}
@if (file_exists(public_path("images/docs/{$file}")))
    <div class="doc-media">
        @if (\Illuminate\Support\Str::endsWith($file, ['.mp4', '.mov', '.webm']))
            <video src="{{ asset("images/docs/{$file}") }}" aria-label="{{ $alt }}" controls playsinline muted preload="metadata" class="doc-img"></video>
        @else
            <img src="{{ asset("images/docs/{$file}") }}" alt="{{ $alt }}" loading="lazy" class="doc-img">
        @endif
    </div>
@endif
