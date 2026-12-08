{{-- Ação de linha: botão só com ícone, dica no hover e nome acessível (aria-label). --}}
@props(['icon', 'tip'])

<flux:button size="sm" variant="ghost" :icon="$icon" :tooltip="$tip" {{ $attributes->merge(['aria-label' => $tip])->class('max-sm:!size-11') }} />
