{{-- Tecla de atalho do PDV. Some em tela de toque, onde não há teclado. --}}
<kbd {{ $attributes->class('ml-1 inline-block rounded border border-current/30 px-1 font-mono text-[10px] font-semibold leading-4 opacity-70 [@media(pointer:coarse)]:hidden') }}>{{ $slot }}</kbd>
