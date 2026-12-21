<div class="space-y-6"
    x-data
    x-init="$watch(() => $wire.deletingId, val => val ? $flux.modal('confirm-delete-company').show() : $flux.modal('confirm-delete-company').close())"
>
    <x-admin.page-header title="Empresas" description="Todas as empresas da plataforma, com plano e situação.">
        <x-slot:actions>
            <x-admin.button icon="plus" :href="route('superadmin.companies.create')">Nova empresa</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    @if(session('status'))
        <div class="bg-green-50 border border-green-200 text-green-700 rounded-lg px-4 py-3 text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    <x-admin.filter-card :clearable="$activeFilter !== '' || $search !== '' || $planFilter !== '' || $missingModule !== ''" :count="$companies->total()" cols="sm:grid-cols-2 lg:grid-cols-4">
        <flux:input wire:model.live.debounce.300ms="search" label="Buscar empresa" placeholder="Nome da empresa" />
        <flux:select wire:model.live="planFilter" label="Plano">
            <option value="">Todos os planos</option>
            @foreach(\App\Enums\Plan::cases() as $plan)
                <option value="{{ $plan->value }}">{{ $plan->label() }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="missingModule" label="Oportunidade de módulo">
            <option value="">Todos os módulos</option>
            @foreach(\App\Services\Company\AddonModulePricing::MODULES as $key => $module)
                <option value="{{ $key }}">Sem {{ $module['label'] }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="activeFilter" label="Ativação">
            <option value="">Todas</option>
            <option value="active">Ativa</option>
            <option value="inactive">Inativa</option>
        </flux:select>
    </x-admin.filter-card>

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <table class="table-stack w-full text-sm">
            <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide dark:bg-zinc-700/50 dark:text-neutral-400">
                <tr>
                    <th class="px-4 py-3 text-left">Empresa</th>
                    <th class="px-4 py-3 text-left">Plano e mensalidade</th>
                    <th class="px-4 py-3 text-left">Módulos ativos</th>
                    <th class="px-4 py-3 text-center">Filiais</th>
                    <th class="px-4 py-3 text-center">Pedidos</th>
                    <th class="px-4 py-3 text-center">Status</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @forelse($companies as $company)
                    <tr class="hover:bg-neutral-50 transition dark:hover:bg-zinc-700/50">
                        <td data-label="Empresa" class="px-4 py-3 font-medium text-neutral-800 dark:text-neutral-100">
                            <a href="{{ route('superadmin.companies.show', $company) }}" class="tap flex items-center gap-2 hover:text-brand-600 dark:hover:text-brand-400">
                                @if($company->logo_path)
                                    <img src="{{ $company->logo_url }}" alt="" class="w-7 h-7 rounded-full object-cover">
                                @else
                                    <div aria-hidden="true" class="w-7 h-7 rounded-full flex items-center justify-center text-white text-xs font-bold"
                                         style="background: {{ $company->primary_color }}">
                                        {{ mb_substr($company->name, 0, 1) }}
                                    </div>
                                @endif
                                {{ $company->name }}
                            </a>
                        </td>
                        <td data-label="Plano e mensalidade" class="px-4 py-3 text-neutral-700 dark:text-neutral-300">
                            <p class="font-medium">{{ $company->plan?->label() ?? 'Sem plano' }}</p>
                            <p class="whitespace-nowrap text-xs text-neutral-500 dark:text-neutral-400">R$ {{ number_format(($company->plan?->monthlyPrice() ?? 0) + \App\Services\Company\AddonModulePricing::extraFor($company)['amount'], 2, ',', '.') }}/mês de referência</p>
                            @if($company->pending_plan)
                                <p class="text-xs text-amber-700 dark:text-amber-400">Troca pendente: {{ $company->pending_plan->label() }}</p>
                            @endif
                        </td>
                        <td data-label="Módulos ativos" class="px-4 py-3">
                            <div class="flex flex-wrap gap-1">
                                @forelse(collect(\App\Services\Company\AddonModulePricing::MODULES)->filter(fn ($module, $key) => \App\Services\Company\AddonModulePricing::hasAccess($key, $company)) as $key => $module)
                                    @php
                                        $includedByBundle = \App\Services\Company\AddonModulePricing::isIncludedByBundle($key, $company);
                                        $stockPending = $key === 'stock' && $includedByBundle && ! $company->stock_module_enabled;
                                    @endphp
                                    <span class="whitespace-nowrap rounded-full px-2 py-1 text-xs {{ $stockPending ? 'bg-yellow-50 text-yellow-900 dark:bg-yellow-900/30 dark:text-yellow-200' : 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-300' }}">
                                        {{ $module['label'] }}@if($stockPending) (Incluso · pendente)@elseif($includedByBundle) (Incluso · ativo)@endif
                                    </span>
                                @empty
                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">Nenhum módulo</span>
                                @endforelse
                            </div>
                        </td>
                        <td data-label="Filiais" class="px-4 py-3 text-center text-neutral-700 dark:text-neutral-300">{{ $company->branches_count }} / {{ $company->plan?->maxBranches() ?? '∞' }}</td>
                        <td data-label="Pedidos" class="px-4 py-3 text-center text-neutral-700 dark:text-neutral-300">
                            <p>{{ $company->orders_count }} no total</p>
                            <p class="whitespace-nowrap text-xs text-neutral-500 dark:text-neutral-400">{{ $company->confirmed_orders_this_month }} confirmados/mês</p>
                        </td>
                        <td data-label="Status" class="px-4 py-3 text-center">
                            <span
                                class="tap-icon px-2 py-0.5 rounded-full text-xs font-medium {{ $company->active ? 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400' : 'bg-red-100 text-red-700 dark:bg-red-900/50 dark:text-red-400' }}">
                                {{ $company->active ? 'Ativa' : 'Inativa' }}
                            </span>
                            @if($company->status !== 'ACTIVE')
                                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ $company->statusLabel() }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('superadmin.companies.show', $company) }}"
                                class="tap text-neutral-500 hover:text-neutral-700 text-xs font-medium mr-3 dark:text-neutral-400 dark:hover:text-neutral-200">Detalhes e oportunidades</a>
                            <x-admin.row-menu label="Mais ações de {{ $company->name }}">
                                <flux:menu.item icon="pencil" :href="route('superadmin.companies.edit', $company)">Editar</flux:menu.item>
                                <flux:menu.item wire:click="setActive({{ $company->id }}, {{ $company->active ? 'false' : 'true' }})"
                                    wire:confirm="{{ $company->active ? 'Inativar' : 'Ativar' }} a empresa {{ $company->name }}? A empresa ficará {{ $company->active ? 'inativa' : 'ativa' }} na plataforma."
                                    wire:loading.attr="disabled">{{ $company->active ? 'Inativar' : 'Ativar' }}</flux:menu.item>
                                <flux:menu.item icon="trash" variant="danger" wire:click="confirmDelete({{ $company->id }})">Excluir</flux:menu.item>
                            </x-admin.row-menu>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-neutral-500 dark:text-neutral-400">Nenhuma empresa encontrada.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $companies->links() }}

    <flux:modal name="confirm-delete-company" class="max-w-sm">
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                    </svg>
                </div>
                <div>
                    <flux:heading size="lg">Excluir empresa?</flux:heading>
                    <flux:subheading class="mt-1">Todos os dados relacionados serão apagados permanentemente. Esta ação não pode ser desfeita.</flux:subheading>
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-1">
                <flux:modal.close>
                    <flux:button wire:click="cancelDelete" variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:modal.close>
                    <flux:button wire:click="delete" variant="danger">Excluir</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>
</div>
