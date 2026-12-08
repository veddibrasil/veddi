@props(['variant' => 'primary'])

{{--
    Botão do painel: primário (roxo) por padrão, um por área, na mesma altura dos campos (40 px).
    Para ação secundária use variant="outline"; texto no formato "verbo + objeto".
--}}
<flux:button :variant="$variant" {{ $attributes }}>{{ $slot }}</flux:button>
