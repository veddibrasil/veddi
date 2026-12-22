<div class="space-y-4" @if ($polling) wire:poll.5s @endif>
    <x-admin.page-header title="Contador" description="Fechamento do mês, pacote para o escritório e de-para contábil." />

    <x-admin.finance-nav current="accountant" />

    <x-admin.flash-status />

    <x-admin.alert variant="warning">DRE, vendas e imposto do pacote são estimativas gerenciais. A apuração e as declarações continuam com o contador.</x-admin.alert>

    <x-admin.form-card padding="p-4 space-y-4">
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-48">
                <flux:input wire:model.live="month" type="month" label="Mês" />
                @error('month') <p class="text-sm text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
            <x-admin.button icon="archive-box-arrow-down" wire:click="generatePackage" :disabled="! $status" wire:loading.attr="disabled" wire:target="month,generatePackage">Gerar pacote do mês</x-admin.button>
            <div>
                @if (! $status)
                    <p role="alert" class="text-sm text-red-700 dark:text-red-300">Selecione um mês válido para ver o fechamento.</p>
                @elseif ($status['closed'])
                    <flux:badge color="green">Mês fechado</flux:badge>
                @else
                    <flux:badge color="zinc">Mês aberto</flux:badge>
                @endif
            </div>
        </div>

        @if ($status)
            <ul class="space-y-2">
                @foreach ($status['items'] as $item)
                    <li class="flex items-start gap-2 text-sm" wire:key="check-{{ $item['key'] }}">
                        @if ($item['ok'])
                            <flux:icon name="check-circle" class="size-5 text-green-600 shrink-0" />
                        @else
                            <flux:icon name="exclamation-circle" class="size-5 {{ $item['blocking'] ? 'text-red-600' : 'text-brand-600' }} shrink-0" />
                        @endif
                        <span>
                            <span class="sr-only">{{ $item['ok'] ? 'Concluído.' : ($item['blocking'] ? 'Bloqueia o fechamento.' : 'Pendente.') }}</span>
                            {{ $item['label'] }}
                            @if ($item['detail'])<span class="block text-xs text-zinc-600 dark:text-zinc-300">{{ $item['detail'] }}</span>@endif
                        </span>
                    </li>
                @endforeach
            </ul>

            @if ($canSettings)
                @if ($status['closed'])
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                        <div class="sm:col-span-2">
                            <flux:input wire:model="reopenReason" label="Motivo da reabertura" maxlength="255" />
                            @error('reopenReason') <p class="text-sm text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <flux:button wire:click="reopenMonth" wire:confirm="Reabrir o mês libera lançamentos e baixas nele. Continuar?">Reabrir mês</flux:button>
                    </div>
                @else
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($status['pending'] !== [] && $status['ended'])
                            <flux:checkbox wire:model="acceptPending" label="Fechar mesmo com as pendências acima" />
                        @endif
                        <flux:button variant="primary" wire:click="closeMonth" wire:confirm="Fechar o mês bloqueia lançamentos e baixas nele até ser reaberto. Continuar?">Fechar mês e gerar pacote</flux:button>
                    </div>
                @endif
            @endif
        @endif
    </x-admin.form-card>

    <x-admin.form-card title="Pacotes gerados" padding="p-4 space-y-3">
        @if ($packages->isEmpty())
            <p class="text-sm text-zinc-600 dark:text-zinc-300">Nenhum pacote ainda.</p>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                        <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                            <th class="px-3 py-2 text-left">Mês</th>
                            <th class="px-3 py-2 text-left">Situação</th>
                            <th class="px-3 py-2 text-left">Pedido por</th>
                            <th class="px-3 py-2 text-left">Avisos</th>
                            <th class="px-3 py-2 text-right"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($packages as $package)
                            <tr wire:key="pkg-{{ $package->id }}" class="align-top">
                                <td data-label="Mês" class="px-3 py-2 text-sm whitespace-nowrap">{{ $package->month->format('m/Y') }}</td>
                                <td data-label="Situação" class="px-3 py-2 text-sm whitespace-nowrap">
                                    {{ ['pending' => 'Na fila', 'building' => 'Gerando', 'ready' => 'Pronto', 'failed' => 'Falhou'][$package->status] ?? $package->status }}
                                    @if ($package->error)<span class="block text-xs text-red-600">{{ $package->error }}</span>@endif
                                </td>
                                <td data-label="Pedido por" class="px-3 py-2 text-sm">{{ $package->requester?->name ?? '-' }} <span class="text-xs text-zinc-600 dark:text-zinc-300">{{ $package->created_at->format('d/m H:i') }}</span></td>
                                <td data-label="Avisos" class="px-3 py-2 text-xs text-amber-700 dark:text-amber-400">
                                    @foreach ((array) $package->warnings as $warning)<span class="block">{{ $warning }}</span>@endforeach
                                </td>
                                <td data-label="" class="px-3 py-2 text-right">
                                    @if ($package->isReady())
                                        <flux:button size="sm" :href="route('admin.finance.accountant.download', $package->id)" icon="arrow-down-tray">Baixar ({{ number_format($package->size_bytes / 1048576, 1, ',', '.') }} MB)</flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-admin.form-card>

    <x-admin.form-card title="De-para contábil" padding="p-4 space-y-3">
        <p class="text-sm text-zinc-600 dark:text-zinc-300">Código de cada categoria e de cada conta no plano de contas do escritório. Sem isso o pacote não leva o arquivo de lançamentos contábeis.</p>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="space-y-2">
                <h3 class="text-sm font-medium">Categorias</h3>
                @foreach ($categories as $category)
                    <div class="flex items-center gap-2" wire:key="cat-{{ $category->id }}">
                        <span class="flex-1 text-sm">{{ $category->name }} <span class="text-xs text-zinc-600 dark:text-zinc-300">{{ $category->direction === 'in' ? 'receita' : 'despesa' }}</span></span>
                        <div class="w-32">
                            <flux:input size="sm" wire:model="categoryCodes.{{ $category->id }}" maxlength="40" :disabled="! $canSettings" aria-label="Código de {{ $category->name }}" />
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="space-y-2">
                <h3 class="text-sm font-medium">Contas financeiras</h3>
                @foreach ($accounts as $account)
                    <div class="flex items-center gap-2" wire:key="acc-{{ $account->id }}">
                        <span class="flex-1 text-sm">{{ $account->name }}</span>
                        <div class="w-32">
                            <flux:input size="sm" wire:model="accountCodes.{{ $account->id }}" maxlength="40" :disabled="! $canSettings" aria-label="Código de {{ $account->name }}" />
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        @error('categoryCodes.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
        @error('accountCodes.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

        @if ($canSettings)
            <flux:button size="sm" wire:click="saveCodes">Salvar de-para</flux:button>
        @endif
    </x-admin.form-card>

    <x-admin.form-card title="Acesso do contador" padding="p-4 space-y-3">
        <p class="text-sm text-zinc-600 dark:text-zinc-300">O contador entra só no Financeiro e nas notas fiscais, sem acesso a pedidos, clientes ou PDV, e recebe o aviso por e-mail quando o pacote do mês fica pronto. Tipos de usuário criados pela empresa com a permissão "Exportar pacote do contador" também aparecem aqui.</p>
        <x-admin.flash-error />
        @if ($accountants->isEmpty())
            <p class="text-sm text-zinc-600 dark:text-zinc-300">Nenhum contador cadastrado.</p>
        @else
            <ul class="text-sm divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($accountants as $a)
                    <li wire:key="acct-{{ $a->id }}" class="flex items-center justify-between gap-2 py-1.5">
                        <span class="min-w-0 truncate">{{ $a->name }} <span class="text-xs text-zinc-600 dark:text-zinc-300">{{ $a->email }}</span></span>
                        @if ($canManageAccess)
                            <span class="flex shrink-0 items-center gap-1">
                                <x-admin.row-action icon="envelope" tip="Reenviar convite" wire:click="resendInvite({{ $a->id }})" />
                                <x-admin.row-action icon="user-minus" tip="Remover acesso" wire:click="revokeAccountant({{ $a->id }})" wire:confirm="Remover o acesso de {{ $a->name }} ao financeiro desta empresa?" />
                            </span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($canManageAccess)
            <form wire:submit="inviteAccountant" class="grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] items-end gap-3 pt-2">
                <flux:input wire:model="inviteName" label="Nome do contador" maxlength="255" />
                <flux:input wire:model="inviteEmail" type="email" label="E-mail" maxlength="255" />
                <flux:button type="submit" variant="primary" icon="paper-airplane">Convidar</flux:button>
            </form>
            <p class="text-xs text-zinc-600 dark:text-zinc-300">O e-mail leva um link para o contador definir a senha (vale 7 dias). Cada login acessa uma empresa só: o escritório usa um e-mail por cliente.</p>
        @endif
    </x-admin.form-card>

    @if ($logs->isNotEmpty())
        <x-admin.form-card title="Fechamentos e reaberturas" padding="p-4 space-y-2">
            <ul class="text-sm space-y-1">
                @foreach ($logs as $log)
                    <li wire:key="log-{{ $log->id }}">
                        {{ $log->created_at?->format('d/m/Y H:i') }} · {{ $log->action === 'close' ? 'Fechou' : 'Reabriu' }} {{ $log->month->format('m/Y') }} · {{ $log->user?->name ?? '-' }}
                        @if ($log->reason)<span class="text-zinc-600 dark:text-zinc-300">— {{ $log->reason }}</span>@endif
                    </li>
                @endforeach
            </ul>
        </x-admin.form-card>
    @endif
</div>
