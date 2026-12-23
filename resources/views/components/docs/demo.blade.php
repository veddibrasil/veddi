@props(['name', 'alt', 'guide'])

<div class="doc-media">
    <img src="{{ asset("images/docs/{$name}.png") }}" alt="{{ $alt }}" width="1366" height="820"
         loading="lazy" class="doc-img h-auto">
    <details class="mt-2" data-docs-demo>
        <summary class="cursor-pointer py-3 text-sm font-semibold text-purple-700">
            Assistir ao vídeo — {{ $guide }}
        </summary>
        <video src="{{ asset("images/docs/{$name}.mp4") }}" aria-label="{{ $guide }}"
               poster="{{ asset("images/docs/{$name}.png") }}" controls playsinline muted preload="none" width="1366" height="820"
               class="h-auto w-full rounded-xl border border-zinc-200"></video>
    </details>
</div>
