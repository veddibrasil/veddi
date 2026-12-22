@php
    $isOut = $direction === 'out';
    $noun = $isOut ? 'conta a pagar' : 'conta a receber';
    $statusLabels = \App\Models\FinanceEntry::STATUSES;
@endphp
<div class="space-y-4">
    <x-admin.page-header :title="$isOut ? 'Contas a pagar' : 'Contas a receber'" :description="$isOut ? 'Aluguel, fornecedores, salários e tudo que a empresa precisa pagar.' : 'O que a empresa tem a receber além das vendas automáticas.'">
        <x-slot:actions>
            @if ($canManage)
                <x-admin.button icon="plus" wire:click="openCreate">Novo lançamento</x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.finance-nav :current="$isOut ? 'payables' : 'receivables'" />

    <x-admin.flash-status />
    <x-admin.flash-error />

    <x-admin.filter-card cols="sm:grid-cols-2 lg:grid-cols-5" :count="$entries->total()">
        <flux:select wire:model.live="statusFilter" label="Situação">
            <flux:select.option value="open">Em aberto</flux:select.option>
            <flux:select.option value="overdue">Vencidos</flux:select.option>
            <flux:select.option value="settled">Quitados</flux:select.option>
            <flux:select.option value="cancelled">Cancelados</flux:select.option>
            <flux:select.option value="all">Todos</flux:select.option>
        </flux:select>
        <flux:input wire:model.live.debounce.300ms="search" label="Buscar" placeholder="Descrição, nome, documento" icon="magnifying-glass" clearable />
        <flux:input wire:model.live="dueFrom" type="date" label="Vence de" />
        <flux:input wire:model.live="dueTo" type="date" label="Vence até" />
        @if ($branches->count() > 1)
            <flux:select wire:model.live="branchFilter" label="Filial">
                <flux:select.option value="">Todas</flux:select.option>
                @foreach ($branches as $branch)
                    <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
        <div class="col-span-full flex flex-wrap gap-2">
            <flux:button wire:click="dueToday">Em aberto hoje</flux:button>
            @if ($search !== '' || $dueFrom || $dueTo || $statusFilter !== 'open')
                <flux:button wire:click="resetFilters" variant="ghost" icon="x-mark">Limpar filtros</flux:button>
            @endif
        </div>
    </x-admin.filter-card>
    <p class="text-sm text-neutral-600 dark:text-neutral-300" aria-live="polite">Em aberto no filtro: <strong>{{ $openTotal }}</strong>
        · {{ $lockedBranchId ? 'Sua filial' : ($branches->firstWhere('id', $branchFilter)?->name ?? 'Todas as filiais') }}
        @if ($dueFrom) · De {{ implode('/', array_reverse(explode('-', $dueFrom))) }} @endif
        @if ($dueTo) · Até {{ implode('/', array_reverse(explode('-', $dueTo))) }} @endif
    </p>

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        @if ($entries->isEmpty())
            <x-admin.empty-state :icon="$isOut ? 'arrow-up-tray' : 'arrow-down-tray'" title="Nenhum lançamento neste filtro">
                {{ $isOut ? 'Lance aluguel, fornecedores, salários e outras contas para saber o que vence e quanto sobra no caixa.' : 'Lance o que a empresa tem a receber além das vendas, que entram sozinhas.' }}
                @if ($canManage)
                    <x-slot:action><x-admin.button size="sm" icon="plus" wire:click="openCreate">Novo lançamento</x-admin.button></x-slot:action>
                @endif
            </x-admin.empty-state>
        @else
            <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                    <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                        <th class="px-4 py-2.5 text-left">Vencimento</th>
                        <th class="px-4 py-2.5 text-left">Descrição</th>
                        <th class="px-4 py-2.5 text-left">Categoria</th>
                        <th class="px-4 py-2.5 text-right">Valor</th>
                        <th class="px-4 py-2.5 text-right">Em aberto</th>
                        <th class="px-4 py-2.5 text-left">Situação</th>
                        <th class="px-4 py-2.5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($entries as $entry)
                        @php $overdue = $entry->isOverdue(); @endphp
                        <tr wire:key="entry-{{ $entry->id }}" class="hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                            <td data-label="Vencimento" class="px-4 py-3 text-sm whitespace-nowrap {{ $overdue ? 'text-red-600 font-medium dark:text-red-400' : 'text-neutral-700 dark:text-neutral-200' }}">
                                {{ $entry->due_date->format('d/m/Y') }}
                            </td>
                            <td data-label="Descrição" class="px-4 py-3 text-sm text-neutral-800 dark:text-neutral-100">
                                <div class="font-medium">{{ $entry->description }}@if ($entry->installments_total) <span class="text-xs text-neutral-500">({{ $entry->installment }}/{{ $entry->installments_total }})</span>@endif @if ($entry->recurrence_id) <flux:icon name="arrow-path" class="inline size-3.5 text-neutral-400" title="Recorrente" /> @endif</div>
                                <div class="text-xs text-neutral-500 dark:text-neutral-400">{{ $entry->supplier?->name ?? $entry->counterparty_name }}@if ($entry->branch) · {{ $entry->branch->name }}@endif</div>
                            </td>
                            <td data-label="Categoria" class="px-4 py-3 text-sm text-neutral-500 dark:text-neutral-400">{{ $entry->category?->name ?? '—' }}</td>
                            <td data-label="Valor" class="px-4 py-3 text-sm text-right whitespace-nowrap">{{ \App\Support\Money::format($entry->amountCents()) }}</td>
                            <td data-label="Em aberto" class="px-4 py-3 text-sm text-right whitespace-nowrap">{{ in_array($entry->status, ['open', 'partial']) ? \App\Support\Money::format($entry->openCents()) : '—' }}</td>
                            <td data-label="Situação" class="px-4 py-3 text-sm">
                                <flux:badge size="sm" :color="match (true) { $entry->status === 'settled' => 'green', $entry->status === 'cancelled' => 'zinc', $overdue => 'red', $entry->status === 'partial' => 'amber', default => 'blue' }">
                                    {{ $overdue ? 'Vencido' : $statusLabels[$entry->status] }}
                                </flux:badge>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <div class="flex items-center justify-end gap-1">
                                    @if ($canSettle && in_array($entry->status, ['open', 'partial']))
                                        <x-admin.row-action icon="check-circle" :tip="$isOut ? 'Pagar' : 'Receber'" aria-label="Baixar {{ $entry->description }}" wire:click="openSettle({{ $entry->id }})" />
                                    @elseif ($canSettle && $entry->status === 'settled')
                                        <x-admin.row-action icon="arrow-uturn-left" tip="Ver baixas" aria-label="Ver baixas de {{ $entry->description }}" wire:click="openSettle({{ $entry->id }})" />
                                    @endif
                                    @php
                                        $canEditEntry = $entry->status === 'open' && $entry->source_type === 'manual';
                                        $canCancelEntry = $entry->status === 'open';
                                    @endphp
                                    @if ($canManage && ($canEditEntry || $entry->recurrence_id || $canCancelEntry))
                                        <x-admin.row-menu label="Mais ações de {{ $entry->description }}">
                                            @if ($canEditEntry)
                                                <flux:menu.item icon="pencil-square" wire:click="edit({{ $entry->id }})">Editar</flux:menu.item>
                                            @endif
                                            @if ($entry->recurrence_id)
                                                <flux:menu.item icon="stop" wire:click="stopRecurrence({{ $entry->id }})" wire:confirm="Encerrar a recorrência? Os títulos já criados continuam.">Encerrar recorrência</flux:menu.item>
                                            @endif
                                            @if ($canCancelEntry)
                                                <flux:menu.item icon="x-circle" variant="danger" wire:click="cancelEntry({{ $entry->id }})" wire:confirm="Cancelar “{{ $entry->description }}”?"
                                                    data-confirm-title="Cancelar lançamento?" data-confirm-action="Cancelar lançamento" data-confirm-variant="danger">Cancelar lançamento</flux:menu.item>
                                            @endif
                                        </x-admin.row-menu>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($entries->hasPages())
                <div class="px-4 py-3 border-t dark:border-zinc-700">{{ $entries->links() }}</div>
            @endif
        @endif
    </div>

    @if ($canManage)
        <flux:modal name="entry-form" class="w-full max-w-2xl">
            <div x-enter-next="$wire.save()" class="space-y-5">
                <flux:heading size="lg">{{ $editingId ? 'Editar lançamento' : 'Novo lançamento' }}</flux:heading>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2"><flux:input wire:model="form_description" label="Descrição *" placeholder="{{ $isOut ? 'Ex: Aluguel da loja' : 'Ex: Evento da empresa X' }}" /></div>
                    <flux:input wire:model="form_amount" label="Valor *" inputmode="decimal" placeholder="0,00" />
                    <flux:input wire:model="form_due_date" type="date" label="Vencimento *" />
                    <flux:select wire:model="form_category_id" label="Categoria">
                        <flux:select.option value="">Sem categoria</flux:select.option>
                        @foreach ($categories as $category)
                            <flux:select.option value="{{ $category->id }}">{{ $category->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @if ($isOut)
                        <flux:select wire:model="form_supplier_id" label="Fornecedor">
                            <flux:select.option value="">Nenhum</flux:select.option>
                            @foreach ($suppliers as $supplier)
                                <flux:select.option value="{{ $supplier->id }}">{{ $supplier->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:input wire:model="form_counterparty" label="{{ $isOut ? 'Pagar a' : 'Receber de' }}" placeholder="Nome, se não for fornecedor" />
                    @if ($branches->isNotEmpty())
                        <flux:select wire:model="form_branch_id" label="Filial">
                            <flux:select.option value="">Empresa toda</flux:select.option>
                            @foreach ($branches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:select wire:model="form_account_id" label="Conta prevista">
                        <flux:select.option value="">Definir na baixa</flux:select.option>
                        @foreach ($accounts as $account)
                            <flux:select.option value="{{ $account->id }}">{{ $account->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="form_document" label="Documento" placeholder="Nº da nota ou boleto" />
                    <flux:input wire:model="form_competence_date" type="date" label="Competência" description="Vazio = igual ao vencimento." />
                    @unless ($editingId)
                        <flux:input wire:model="form_installments" type="number" min="1" max="60" label="Parcelas" description="Mensais, com o valor dividido." />
                        <flux:select wire:model="form_recurrence" label="Repetir">
                            <flux:select.option value="">Não repete</flux:select.option>
                            <flux:select.option value="monthly">Todo mês</flux:select.option>
                            <flux:select.option value="weekly">Toda semana</flux:select.option>
                            <flux:select.option value="yearly">Todo ano</flux:select.option>
                        </flux:select>
                        @if ($form_recurrence)
                            <flux:input wire:model="form_ends_on" type="date" label="Repetir até" description="Vazio = sem fim." />
                        @endif
                    @endunless
                    <div class="sm:col-span-2"><flux:textarea wire:model="form_notes" label="Observações" rows="2" /></div>
                </div>
                <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                    <x-admin.button wire:click="save" wire:loading.attr="disabled" wire:target="save">Salvar lançamento</x-admin.button>
                </div>
            </div>
        </flux:modal>
    @endif

    @if ($canSettle)
        <flux:modal name="entry-settle" class="w-full max-w-xl">
            @if ($settling)
                <div x-enter-next="$wire.settle()" class="space-y-5">
                    <div>
                        <flux:heading size="lg">{{ $settling->status === 'settled' ? 'Histórico de baixas' : ($isOut ? 'Pagar' : 'Receber') }} · {{ $settling->description }}</flux:heading>
                        <flux:subheading>Valor {{ \App\Support\Money::format($settling->amountCents()) }} · em aberto {{ \App\Support\Money::format($settling->openCents()) }}</flux:subheading>
                    </div>

                    @if (in_array($settling->status, ['open', 'partial']))
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <flux:select wire:model="settle_account_id" label="Conta *">
                                <flux:select.option value="">Escolha a conta</flux:select.option>
                                @foreach ($accounts as $account)
                                    <flux:select.option value="{{ $account->id }}">{{ $account->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:input wire:model="settle_date" type="date" label="Data *" />
                            <flux:input wire:model="settle_amount" label="Valor da baixa *" inputmode="decimal" />
                            <flux:input wire:model="settle_interest" label="Juros" inputmode="decimal" placeholder="0,00" />
                            <flux:input wire:model="settle_fine" label="Multa" inputmode="decimal" placeholder="0,00" />
                            <flux:input wire:model="settle_discount" label="Desconto" inputmode="decimal" placeholder="0,00" />
                            @unless ($isOut)
                                <flux:input wire:model="settle_fee" label="Taxa descontada" inputmode="decimal" placeholder="0,00" />
                            @endunless
                            <div class="sm:col-span-2"><flux:input wire:model="settle_notes" label="Observação" /></div>
                        </div>
                        @error('settle_amount') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        @error('settle_account_id') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                            <flux:modal.close><flux:button variant="ghost">Fechar</flux:button></flux:modal.close>
                            <x-admin.button wire:click="settle" wire:loading.attr="disabled" wire:target="settle">Registrar baixa</x-admin.button>
                        </div>
                    @endif

                    @if ($settling->settlements->isNotEmpty())
                        <div class="space-y-2">
                            <h3 class="text-sm font-semibold">Baixas registradas</h3>
                            @error('reversal') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            @foreach ($settling->settlements as $s)
                                <div wire:key="settlement-{{ $s->id }}" class="flex items-center justify-between gap-2 text-sm border rounded-lg px-3 py-2 dark:border-zinc-700">
                                    <div>
                                        {{ $s->settled_at->format('d/m/Y') }} · {{ $s->account?->name ?? 'Conta indisponível' }} · {{ \App\Support\Money::format(\App\Support\Money::toCents($s->amount)) }}
                                        @if ($s->reverses_id) <span class="text-xs text-neutral-500">(estorno)</span> @endif
                                    </div>
                                    @if (! $s->reverses_id && ! $settling->settlements->contains('reverses_id', $s->id))
                                        @if ($matchedIds->contains($s->id))
                                            <span class="text-xs">Conciliada · desfaça na conciliação bancária</span>
                                        @elseif ($s->account)
                                            <flux:button size="xs" variant="ghost" wire:click="reverseSettlement({{ $s->id }})" wire:confirm="Estornar esta baixa?" aria-label="Estornar baixa de {{ \App\Support\Money::format(\App\Support\Money::toCents($s->amount)) }} em {{ $s->settled_at->format('d/m/Y') }}">Estornar</flux:button>
                                        @endif
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif
        </flux:modal>
    @endif
</div>
