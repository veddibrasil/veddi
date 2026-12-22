<div class="space-y-4">
    <x-admin.page-header title="Conciliação bancária" description="Importe o extrato do banco e confira cada lançamento com o que o sistema já sabe." />

    <x-admin.finance-nav current="reconciliation" />

    <x-admin.flash-status />
    <x-admin.flash-error />

    @if ($accounts->isEmpty())
        <x-admin.form-card padding="p-0">
            <x-admin.empty-state icon="building-library" title="Cadastre uma conta bancária">
                Para importar o extrato, a conta do banco precisa existir em Contas financeiras.
                <x-slot:action><x-admin.button size="sm" :href="route('admin.finance.accounts')" wire:navigate>Ir para Contas financeiras</x-admin.button></x-slot:action>
            </x-admin.empty-state>
        </x-admin.form-card>
    @else
        <x-admin.form-card padding="p-4 space-y-3" aria-label="Importar extrato">
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select wire:model.live="accountId" label="Conta">
                    @foreach ($accounts as $item)
                        <flux:select.option value="{{ $item->id }}">{{ $item->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <div class="min-w-0">
                    <flux:input type="file" class="w-full min-w-0 max-w-full" wire:model="upload" accept=".ofx,.csv,.txt" label="Extrato (OFX ou CSV, até 5 MB)" />
                    @error('upload') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            @if ($mismatch)
                <x-admin.alert variant="warning">
                    <p>O banco, a agência ou a conta deste arquivo não batem com o cadastro de <strong>{{ $account?->name }}</strong>. Importe só se tiver certeza de que é o extrato certo.</p>
                    <div class="flex gap-2">
                        <flux:button size="sm" variant="primary" wire:click="confirmMismatch" wire:loading.attr="disabled">Importar mesmo assim</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('upload', null)">Cancelar</flux:button>
                    </div>
                </x-admin.alert>
            @endif

            @if ($needsCsvMap)
                <div class="rounded-lg border border-zinc-200 p-3 space-y-3 dark:border-zinc-700">
                    <p class="text-sm font-medium">Confira as colunas. O banco usará este modelo para o mesmo cabeçalho.</p>
                    <div class="grid gap-3 sm:grid-cols-3">
                        @foreach (['date' => 'Data *', 'description' => 'Descrição *', 'amount' => 'Valor (com sinal)', 'credit' => 'Crédito', 'debit' => 'Débito', 'document' => 'Documento'] as $key => $label)
                            <flux:select wire:model.live="csvMap.{{ $key }}" :label="$label">
                                <flux:select.option value="">-</flux:select.option>
                                @foreach ($csvHeader as $i => $header)
                                    <flux:select.option value="{{ $i + 1 }}">{{ $header }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endforeach
                        <flux:select wire:model.live="csvMap.date_format" label="Formato da data">
                            <flux:select.option value="d/m/Y">31/12/2026</flux:select.option>
                            <flux:select.option value="Y-m-d">2026-12-31</flux:select.option>
                            <flux:select.option value="d-m-Y">31-12-2026</flux:select.option>
                            <flux:select.option value="d/m/y">31/12/26</flux:select.option>
                        </flux:select>
                        <flux:select wire:model.live="csvMap.has_header" label="Primeira linha">
                            <flux:select.option value="1">É cabeçalho</flux:select.option>
                            <flux:select.option value="0">Já é lançamento</flux:select.option>
                        </flux:select>
                    </div>
                    <x-admin.finance-csv-preview :rows="$this->previewRows" />
                    <p class="text-xs text-zinc-600 dark:text-zinc-300">Use "Valor" quando o extrato tem uma coluna só, ou "Crédito" e "Débito" quando tem duas.</p>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-3">
                <x-admin.button icon="arrow-up-tray" wire:click="import" wire:loading.attr="disabled" wire:target="import" :disabled="! $upload">{{ $needsCsvMap ? 'Confirmar importação' : 'Importar extrato' }}</x-admin.button>
                <flux:button icon="sparkles" wire:click="autoMatch" wire:loading.attr="disabled" wire:target="autoMatch">Conciliar sozinho</flux:button>
                @if ($lastImport)
                    <span class="text-xs text-zinc-600 dark:text-zinc-300">Último arquivo: {{ $lastImport->file_name ?? '-' }} ({{ $lastImport->period_start?->format('d/m/Y') }} a {{ $lastImport->period_end?->format('d/m/Y') }})</span>
                @endif
            </div>
        </x-admin.form-card>

    @if (isset($openFinanceConnection) && $openFinanceConnection)
        @php
            $ofLabels = [
                'active' => ['Conectada', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200'],
                'login_error' => ['Precisa de atenção', 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200'],
                'expired' => ['Consentimento vencido', 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200'],
                'revoked' => ['Encerrada', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
            ];
            [$ofLabel, $ofClass] = $ofLabels[$openFinanceConnection->status] ?? [$openFinanceConnection->status, 'bg-zinc-100 text-zinc-700'];
        @endphp
        <section class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-700 dark:bg-zinc-900" aria-label="Extrato automático do banco">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <strong>Extrato automático do banco</strong>
                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $ofClass }}">{{ $ofLabel }}</span>
                </div>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                    @if ($openFinanceConnection->last_synced_at)
                        Última busca em {{ $openFinanceConnection->last_synced_at->format('d/m H:i') }}. O sistema busca sozinho duas vezes ao dia.
                    @else
                        Ainda não buscou nenhum extrato. O sistema busca sozinho duas vezes ao dia.
                    @endif
                    @if ($openFinanceConnection->consent_expires_at && $openFinanceConnection->status === 'active')
                        Consentimento vale até {{ $openFinanceConnection->consent_expires_at->format('d/m/Y') }}.
                    @endif
                </p>
                @if (in_array($openFinanceConnection->status, ['login_error', 'expired'], true))
                    <p class="text-xs text-amber-800 dark:text-amber-300">A última busca falhou. Importe o arquivo OFX/CSV para não ficar sem conciliar e fale com o suporte para renovar a conexão.</p>
                @endif
            </div>
            <div class="flex gap-2">
                @if ($openFinanceConnection->status === 'active')
                    <flux:button size="sm" variant="primary" class="max-sm:min-h-11" wire:click="syncOpenFinance" wire:loading.attr="disabled" wire:target="syncOpenFinance">
                        <span wire:loading.remove wire:target="syncOpenFinance">Buscar extrato agora</span>
                        <span wire:loading wire:target="syncOpenFinance">Buscando...</span>
                    </flux:button>
                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="revokeOpenFinance({{ $openFinanceConnection->id }})" wire:confirm="Encerrar a conexão com o banco desta conta? Os lançamentos já importados continuam aqui.">Encerrar conexão</flux:button>
                @endif
            </div>
        </section>
    @endif

        <x-admin.section-tabs
            label="Situação dos lançamentos"
            :current="$tab"
            :tabs="[
                'unmatched' => ['label' => 'Não identificados', 'badge' => $counts['unmatched'] ?? 0],
                'matched' => ['label' => 'Conciliados', 'badge' => $counts['matched'] ?? 0],
                'ignored' => ['label' => 'Ignorados', 'badge' => $counts['ignored'] ?? 0],
            ]"
        />

        <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
            @if (! $transactions || $transactions->isEmpty())
                <x-admin.empty-state :icon="$tab === 'unmatched' ? 'check-circle' : 'inbox'" :title="$tab === 'unmatched' ? 'Nada pendente' : 'Nenhum lançamento aqui'">
                    {{ $tab === 'unmatched' ? 'Importe o extrato do banco para conferir cada lançamento com o que o sistema já sabe.' : 'Os lançamentos aparecem aqui quando você conciliar ou ignorar linhas do extrato.' }}
                </x-admin.empty-state>
            @else
                <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                    <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                        <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                            <th class="px-4 py-2.5 text-left">Data</th>
                            <th class="px-4 py-2.5 text-left">Descrição</th>
                            <th class="px-4 py-2.5 text-right">Valor</th>
                            <th class="px-4 py-2.5 text-left">{{ $tab === 'unmatched' ? 'Sugestões' : 'Situação' }}</th>
                            <th class="px-4 py-2.5 text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($transactions as $tx)
                            <tr wire:key="tx-{{ $tx->id }}" class="align-top">
                                <td data-label="Data" class="px-4 py-3 text-sm whitespace-nowrap">{{ $tx->posted_at->format('d/m/Y') }}</td>
                                <td data-label="Descrição" class="px-4 py-3 text-sm">{{ $tx->memo ?: $tx->payee ?: '-' }}@if ($tx->memo && $tx->payee)<span class="block text-xs text-neutral-500">{{ $tx->payee }}</span>@endif</td>
                                <td data-label="Valor" class="px-4 py-3 text-sm text-right whitespace-nowrap font-medium {{ $tx->amountCents() < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-400' }}">{{ $money($tx->amountCents()) }}</td>
                                <td data-label="{{ $tab === 'unmatched' ? 'Sugestões' : 'Situação' }}" class="px-4 py-3 text-sm space-y-1">
                                    @if ($tab === 'unmatched')
                                        @forelse ($suggestions[$tx->id] ?? [] as $i => $s)
                                            <div class="flex flex-wrap items-center gap-2" wire:key="sug-{{ $tx->id }}-{{ $i }}">
                                                <span class="text-xs rounded px-1.5 py-0.5 {{ $s['confidence'] === 'exact' || $s['confidence'] === 'rule' ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' }}">
                                                    {{ ['exact' => 'Bate certo', 'near' => 'Parecido', 'ambiguous' => 'Mais de um', 'rule' => 'Regra'][$s['confidence']] ?? $s['confidence'] }}
                                                </span>
                                                <span class="text-sm">{{ $s['label'] }}</span>
                                                <flux:button size="xs" variant="primary" wire:click="accept({{ $tx->id }}, {{ $i }})" wire:loading.attr="disabled">Aceitar</flux:button>
                                            </div>
                                        @empty
                                            <span class="text-xs text-neutral-500">Sem sugestão. Lance direto ou ignore.</span>
                                        @endforelse
                                    @else
                                        {{ $tab === 'matched' ? 'Conciliado' : 'Ignorado' }}@if ($tx->matched_at) em {{ $tx->matched_at->format('d/m/Y') }}@endif
                                    @endif
                                </td>
                                <td data-label="Ações" class="px-4 py-3 text-sm text-right whitespace-nowrap space-x-1">
                                    @if ($tab === 'unmatched')
                                        <flux:button size="xs" wire:click="openQuick({{ $tx->id }})">Lançar</flux:button>
                                        @if ($canCreateRule)<flux:button size="xs" variant="ghost" wire:click="openRule({{ $tx->id }})">Criar regra</flux:button>@endif
                                        <flux:button size="xs" variant="ghost" wire:click="ignore({{ $tx->id }})" wire:confirm="Ignorar este lançamento? Ele não entra em nenhum relatório.">Ignorar</flux:button>
                                    @else
                                        <flux:button size="xs" variant="ghost" wire:click="unmatch({{ $tx->id }})" wire:confirm="Desfazer? As baixas criadas por esta conciliação serão estornadas.">Desfazer</flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="px-4 py-3">{{ $transactions->links() }}</div>
            @endif
        </div>
    @endif

    <flux:modal name="quick-form" class="w-full max-w-lg">
        <div class="space-y-4">
            <flux:heading size="lg">Lançar e conciliar</flux:heading>
            <flux:input wire:model="quick_description" label="Descrição *" />
            @error('quick_description') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <flux:select wire:model="quick_category_id" label="Categoria">
                <flux:select.option value="">Sem categoria</flux:select.option>
                @foreach ($categories->when($quickDirection, fn ($c) => $c->where('direction', $quickDirection)) as $category)
                    <flux:select.option value="{{ $category->id }}">{{ $category->name }}</flux:select.option>
                @endforeach
            </flux:select>
            @error('quick_category_id') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <x-admin.button wire:click="saveQuick" wire:loading.attr="disabled" wire:target="saveQuick">Lançar</x-admin.button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="rule-form" class="w-full max-w-lg">
        <div class="space-y-4">
            <flux:heading size="lg">Criar regra</flux:heading>
            <flux:input wire:model="rule_text" label="Quando a descrição contiver *" description="Sem diferença de maiúscula ou acento." />
            @error('rule_text') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <flux:select wire:model="rule_category_id" label="Categoria">
                <flux:select.option value="">Escolher depois</flux:select.option>
                @foreach ($categories as $category)
                    <flux:select.option value="{{ $category->id }}">{{ $category->name }} ({{ $category->direction === 'in' ? 'entrada' : 'saída' }})</flux:select.option>
                @endforeach
            </flux:select>
            <flux:checkbox wire:model="rule_auto" label="Lançar e baixar sozinho" description="Só funciona com categoria escolhida. Sem isso, a regra só sugere." />
            <div class="flex justify-end gap-3 pt-2 border-t dark:border-zinc-700">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <x-admin.button wire:click="saveRule" wire:loading.attr="disabled" wire:target="saveRule">Salvar regra</x-admin.button>
            </div>
        </div>
    </flux:modal>
</div>
