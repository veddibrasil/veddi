@props(['branch'])

@php
    $routeBranch = request()->route('branch');
    $isCurrentBranch = (string) ($routeBranch instanceof \App\Models\Branch ? $routeBranch->id : $routeBranch) === (string) $branch->id;
    $items = [
        'edit' => ['Dados e horários', 'pencil-square'],
        'delivery' => ['Entrega', 'truck'],
        'payments' => ['Pagamentos', 'credit-card'],
        'pauses' => ['Pausas e feriados', 'calendar-days'],
        'printer' => ['Impressoras', 'printer'],
    ];

    if ($branch->hasModule('pdv')) {
        if (auth()->user()?->isCompanyAdmin($branch->company)) {
            $items['card-terminals'] = ['Maquininhas', 'credit-card'];
        }
        $items['service-charges'] = ['Taxa de serviço e couvert', 'currency-dollar'];
        $items['tables'] = ['Mesas e comandas', 'table-cells'];
    }
@endphp

<flux:sidebar.group :heading="$branch->name" icon="building-storefront" expandable :expanded="false" data-sidebar-branch="{{ $branch->id }}">
    @foreach($items as $section => [$label, $icon])
        <flux:sidebar.item :icon="$icon" :href="route('admin.branches.'.$section, $branch)" :current="$isCurrentBranch && request()->routeIs('admin.branches.'.$section)" wire:navigate>
            {{ $label }}
        </flux:sidebar.item>
    @endforeach
</flux:sidebar.group>
