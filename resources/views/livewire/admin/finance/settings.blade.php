<div class="space-y-6">
    <x-admin.page-header title="Taxas e repasses" description="Com isso o Financeiro mostra o líquido e a data certos de cada recebível." />

    <x-admin.finance-nav current="settings" />

    <x-admin.flash-status />

    <section class="space-y-3" aria-labelledby="rules-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 id="rules-title" class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Taxas da maquininha</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Por forma, bandeira e parcelas. A regra da bandeira vale mais que a geral. Sem regra, o recebível fica sem taxa (crédito em 30 dias, débito em 1).</p>
            </div>
            @if ($acquirers->isNotEmpty())
                <x-admin.button icon="plus" wire:click="openRuleCreate">Nova taxa</x-admin.button>
            @endif
        </div>

        @if ($acquirers->isEmpty())
            <x-admin.empty-state icon="credit-card" title="Nenhuma maquininha ainda">
                A maquininha aparece aqui depois da primeira venda no cartão, ou crie uma conta do tipo Maquininha em Contas financeiras.
                <x-slot:action><x-admin.button variant="outline" size="sm" :href="route('admin.finance.accounts')" wire:navigate>Ir para Contas financeiras</x-admin.button></x-slot:action>
            </x-admin.empty-state>
        @else
            <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
                <table aria-label="Taxas da maquininha" class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                        <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                            <th scope="col" class="px-4 py-2.5 text-left">Maquininha</th>
                            <th scope="col" class="px-4 py-2.5 text-left">Forma</th>
                            <th scope="col" class="px-4 py-2.5 text-left">Bandeira</th>
                            <th scope="col" class="px-4 py-2.5 text-left">Parcelas</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Taxa</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Recebe em</th>
                            <th scope="col" class="px-4 py-2.5 text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @forelse ($rules as $rule)
                            <tr wire:key="rule-{{ $rule->id }}">
                                <td data-label="Maquininha" class="px-4 py-3 text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $rule->account?->name }}</td>
                                <td data-label="Forma" class="px-4 py-3 text-sm">{{ \App\Livewire\Admin\Finance\Settings::METHODS[$rule->method] ?? $rule->method }}</td>
                                <td data-label="Bandeira" class="px-4 py-3 text-sm">{{ $rule->brand ? ucfirst($rule->brand) : 'Todas' }}</td>
                                <td data-label="Parcelas" class="px-4 py-3 text-sm">{{ $rule->installments_from === $rule->installments_to ? $rule->installments_from.'x' : $rule->installments_from.'x a '.$rule->installments_to.'x' }}</td>
                                <td data-label="Taxa" class="px-4 py-3 text-sm text-right whitespace-nowrap">{{ rtrim(rtrim(number_format((float) $rule->fee_rate, 4, ',', '.'), '0'), ',') }}%{{ (float) $rule->fee_fixed > 0 ? ' + '.\App\Support\Money::format(\App\Support\Money::toCents($rule->fee_fixed)) : '' }}</td>
                                <td data-label="Recebe em" class="px-4 py-3 text-sm text-right whitespace-nowrap">{{ $rule->settlement_days }} {{ $rule->business_days ? 'dias úteis' : 'dias' }}{{ $rule->monthly_installments ? ' + 1 parcela/mês' : '' }}</td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1">
                                        <x-admin.row-action icon="pencil-square" tip="Editar" aria-label="Editar taxa" wire:click="editRule({{ $rule->id }})" />
                                        <x-admin.row-action icon="trash" tip="Remover" aria-label="Remover taxa" wire:click="deleteRule({{ $rule->id }})" wire:confirm="Remover esta taxa? Os recebíveis já lançados não mudam." />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-6 text-sm text-center text-neutral-500">Nenhuma taxa cadastrada.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="space-y-3" aria-labelledby="mkt-title">
        <div>
            <h2 id="mkt-title" class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Marketplaces</h2>
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Comissão e taxa de pagamento online do contrato com cada plataforma, e o dia da semana do repasse. Sem comissão, a venda entra sem desconto e o repasse em 7 dias.</p>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            @foreach (\App\Livewire\Admin\Finance\Settings::MARKETPLACES as $key => $label)
                <div wire:key="mkt-{{ $key }}" class="bg-white border rounded-xl shadow-sm p-4 space-y-3 dark:bg-zinc-800 dark:border-zinc-700">
                    <flux:heading size="sm">{{ $label }}</flux:heading>
                    <flux:input wire:model="marketplaces.{{ $key }}.commission_pct" label="Comissão (%)" inputmode="decimal" placeholder="12" />
                    <flux:input wire:model="marketplaces.{{ $key }}.payment_fee_pct" label="Taxa de pagamento online (%)" inputmode="decimal" placeholder="3,5" />
                    <flux:select wire:model="marketplaces.{{ $key }}.payout_weekday" label="Dia do repasse">
                        <flux:select.option value="">Não definido (7 dias)</flux:select.option>
                        @foreach (\App\Livewire\Admin\Finance\Settings::WEEKDAYS as $day => $name)
                            <flux:select.option value="{{ $day }}">{{ $name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="marketplaces.{{ $key }}.payout_delay_days" label="Carência antes do repasse (dias)" inputmode="numeric" placeholder="0" />
                    @error("marketplaces.{$key}.*") <p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        <div class="flex justify-end">
            <x-admin.button wire:click="saveMarketplaces" wire:loading.attr="disabled" wire:target="saveMarketplaces">Salvar termos</x-admin.button>
        </div>
    </section>

    <flux:modal name="rule-form" class="w-full max-w-lg">
        <div x-enter-next="$wire.saveRule()" class="space-y-5">
            <flux:heading size="lg">{{ $editingId ? 'Editar taxa' : 'Nova taxa' }}</flux:heading>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="sm:col-span-2">
                    <flux:select wire:model="rule_account_id" label="Maquininha *">
                        @foreach ($acquirers as $account)
                            <flux:select.option value="{{ $account->id }}">{{ $account->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <flux:select wire:model.live="rule_method" label="Forma *">
                    @foreach (\App\Livewire\Admin\Finance\Settings::METHODS as $value => $name)
                        <flux:select.option value="{{ $value }}">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="rule_brand" label="Bandeira" placeholder="Todas" description="Visa, Mastercard, Elo..." />
                <flux:input wire:model="rule_installments_from" type="number" min="1" max="24" label="Parcelas de *" />
                <flux:input wire:model.live.debounce.250ms="rule_installments_to" type="number" min="1" max="24" label="Parcelas até *" />
                <flux:input wire:model="rule_fee_rate" label="Taxa (%) *" inputmode="decimal" placeholder="3,19" />
                <flux:input wire:model="rule_fee_fixed" label="Tarifa fixa (R$)" inputmode="decimal" placeholder="0,00" />
                <flux:input wire:model="rule_settlement_days" type="number" min="0" label="Recebe em (dias) *" />
                <flux:input wire:model="rule_valid_from" type="date" label="Vale a partir de" />
                <div class="sm:col-span-2"><flux:checkbox wire:model="rule_business_days" label="Contar só dias úteis" /></div>
                @if ($rule_method === 'credit' && (int) $rule_installments_to > 1)
                    <div class="sm:col-span-2"><flux:checkbox wire:model="rule_monthly_installments" label="Recebo uma parcela por mês" description="A 1ª cai no prazo acima e as outras a cada mês. Desligado: recebe tudo de uma vez." /></div>
                @endif
            </div>
            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <x-admin.button wire:click="saveRule" wire:loading.attr="disabled" wire:target="saveRule">Salvar taxa</x-admin.button>
            </div>
        </div>
    </flux:modal>
</div>
