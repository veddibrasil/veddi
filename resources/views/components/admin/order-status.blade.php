@props(['order'])

{{-- Selo de status do pedido: o texto vem de Order::status_label e a cor, de Order::statusTone(). --}}
@php
    $tone = $order->statusTone();
    $colors = [
        'red' => 'bg-red-100 text-red-700 dark:bg-red-900/50 dark:text-red-400',
        'green' => 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400',
        'blue' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/50 dark:text-blue-400',
        'purple' => 'bg-purple-100 text-purple-700 dark:bg-purple-900/50 dark:text-purple-400',
        'yellow' => 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/50 dark:text-yellow-400',
        'amber' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300',
        'neutral' => 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300',
    ];
@endphp

<span data-order-status="{{ $tone }}" {{ $attributes->class(['inline-block rounded-full px-2 py-1 text-center text-xs font-medium', $colors[$tone]]) }}>{{ $order->status_label }}</span>
