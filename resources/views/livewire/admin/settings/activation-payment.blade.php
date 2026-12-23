<div class="rounded-xl border bg-white p-6 shadow-sm space-y-6 dark:bg-zinc-800 dark:border-zinc-700">
    <div class="space-y-1">
        <h2 class="text-lg font-bold text-neutral-800 dark:text-neutral-100">
            @if ($delayDays > 0)
                {{ $trialDaysLeft > 0 ? 'Ative sua conta e escolha seus módulos' : 'Ative sua conta agora' }}
            @else
                {{ $trialDaysLeft > 0 ? 'Assine quando quiser' : 'Pague para ativar sua conta' }}
            @endif
        </h2>
        <p class="text-sm text-neutral-600 dark:text-neutral-300">
            @if ($trialDaysLeft > 0)
                Seu teste grátis termina em {{ $trialDaysLeft }} {{ $trialDaysLeft === 1 ? 'dia' : 'dias' }}.
            @endif
            @if ($delayDays > 0)
                <strong>R$ 0,00 hoje</strong> — seu cartão é validado agora, o sistema e os módulos selecionados são liberados na hora e a 1ª cobrança acontece em <strong>{{ $delayDays }} dias ({{ $billingDate }})</strong>.
            @else
                R$ {{ number_format($total, 2, ',', '.') }} agora
                ({{ $setupFee > 0 ? 'taxa de ativação + 1º mês' : '1º mês' }}).
                Depois, R$ {{ number_format($monthly, 2, ',', '.') }}/mês no mesmo cartão.
                @unless ($trialDaysLeft > 0)
                    O painel é liberado assim que o pagamento for aprovado.
                @endunless
            @endif
        </p>
    </div>

    {{-- Filiais, módulos e maquininhas --}}
    @if ($branchCards !== [] && ($availableModules !== [] || $maxAdditionalBranches > 0))
        <div class="space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-0.5">
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-700 dark:text-neutral-200">
                        Filiais, módulos e maquininhas (opcional)
                    </h3>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        @if ($maxAdditionalBranches > 0 && $extraBranchPrice !== null)
                            Seu plano inclui {{ $includedBranches }} {{ $includedBranches === 1 ? 'filial' : 'filiais' }}.
                            Você pode adicionar mais filiais uma de cada vez (+ R$ {{ number_format($extraBranchPrice, 2, ',', '.') }}/mês cada) e marcar os módulos de cada loja — tudo entra pronto nos Primeiros Passos.
                        @else
                            Marque vários módulos de uma vez. Eles já entram configuráveis e com aulas nos seus Primeiros Passos.
                        @endif
                    </p>
                </div>

                @if ($canAddMoreBranches && ! $addingBranch)
                    <flux:button
                        type="button"
                        size="sm"
                        variant="outline"
                        icon="plus"
                        wire:click="openAddBranch"
                        class="min-h-11 sm:min-h-10 shrink-0"
                    >
                        Adicionar outra filial
                    </flux:button>
                @endif
            </div>

            {{-- Formulário rápido inline para adicionar 1 filial por vez --}}
            @if ($addingBranch)
                <form wire:key="activation-new-branch-form"
                    wire:submit="addPlannedBranch"
                    x-data
                    x-init="$nextTick(() => $el.querySelector('input')?.focus())"
                    @keydown.escape.prevent="$wire.cancelAddBranch()"
                    class="rounded-xl border-2 border-dashed border-[#7A00A3]/50 bg-purple-50/40 p-4 space-y-4 dark:border-purple-500/60 dark:bg-purple-950/20"
                    novalidate>
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h4 class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">Cadastrar mais uma filial</h4>
                            <p class="text-xs text-neutral-600 dark:text-neutral-400">
                                Informe nome e telefone agora. Endereço, entrega e cardápio (inclusive copiar da Matriz) você conclui rapidinho nos Primeiros Passos logo após ativar.
                            </p>
                        </div>
                        @if ($extraBranchPrice !== null)
                            <span class="shrink-0 rounded-full bg-purple-100 px-2.5 py-1 text-xs font-semibold text-[#7A00A3] dark:bg-purple-900/50 dark:text-purple-200">
                                + R$ {{ number_format($extraBranchPrice, 2, ',', '.') }}/mês
                            </span>
                        @endif
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <flux:input
                            wire:model="newBranchName"
                            label="Nome da filial"
                            placeholder="Ex: Loja Shopping"
                            autofocus
                            required
                        />
                        <flux:input
                            wire:model="newBranchPhone"
                            mask-dynamic="$input.replace(/\D/g,'').length <= 10 ? '(99) 9999-9999' : '(99) 99999-9999'"
                            label="Telefone (opcional)"
                            placeholder="(11) 99999-9999"
                        />
                    </div>

                    @if ($primaryHasModules)
                        <flux:checkbox
                            wire:model="newBranchCopyModules"
                            :label="'Copiar os módulos selecionados de '.$primaryBranchName"
                            description="Você pode ajustar cada módulo individualmente depois de adicionar."
                        />
                    @endif

                    <div class="flex flex-wrap items-center gap-2">
                        <flux:button type="submit" size="sm" variant="primary" icon="plus" wire:loading.attr="disabled" class="min-h-11 sm:min-h-10">
                            Adicionar filial
                        </flux:button>
                        <flux:button type="button" size="sm" variant="ghost" wire:click="cancelAddBranch" class="min-h-11 sm:min-h-10">
                            Cancelar
                        </flux:button>
                    </div>
                </form>
            @endif

            @foreach ($branchCards as $card)
                @php
                    $branchKey = $card['key'];
                    $branchStates = $card['states'];
                    $hasPdv = ($branchStates['pdv'] ?? 'off') !== 'off';
                    $hasComboStock = $hasPdv && (($branchStates['fiscal'] ?? 'off') !== 'off');
                    $branchTerminals = $card['terminals'];
                @endphp
                <div wire:key="activation-branch-{{ $branchKey }}"
                    class="rounded-xl border p-4 space-y-3 transition-colors {{ $card['is_planned'] ? 'border-[#7A00A3]/50 bg-purple-50/20 dark:border-purple-500/50 dark:bg-purple-950/15' : 'border-neutral-200 dark:border-zinc-700' }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2 min-w-0">
                            <p class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $card['name'] }}</p>
                            @if ($card['is_planned'])
                                <span class="rounded-full bg-purple-100 px-2 py-0.5 text-[11px] font-semibold text-[#7A00A3] dark:bg-purple-900/50 dark:text-purple-200">
                                    Nova filial
                                    @if (! $card['included_in_plan'] && $extraBranchPrice !== null)
                                        · + R$ {{ number_format($extraBranchPrice, 2, ',', '.') }}/mês
                                    @endif
                                </span>
                            @elseif (count($branchCards) > 1)
                                <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-[11px] font-medium text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">
                                    {{ $card['included_in_plan'] ? 'Inclusa no plano' : 'Filial extra' }}
                                </span>
                            @endif
                            @if ($card['phone'] !== '' && $card['is_planned'])
                                <span class="text-xs text-neutral-500 dark:text-neutral-400">{{ $card['phone'] }}</span>
                            @endif
                        </div>

                        @if ($card['is_planned'])
                            <button
                                type="button"
                                wire:click="removePlannedBranch('{{ $branchKey }}')"
                                aria-label="Remover filial {{ $card['name'] }}"
                                class="inline-flex min-h-11 sm:min-h-9 items-center gap-1 rounded-lg px-2.5 py-1 text-xs font-medium text-red-600 transition-colors hover:bg-red-50 active:scale-95 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-600 dark:text-red-400 dark:hover:bg-red-950/40"
                            >
                                <flux:icon.trash class="size-3.5" aria-hidden="true" />
                                Remover
                            </button>
                        @endif
                    </div>

                    @if ($availableModules !== [])
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2.5">
                            @foreach ($availableModules as $modKey => $mod)
                                @php
                                    $needsPdv = $mod['requires'] === 'pdv' && ! $hasPdv;
                                    $isComboStock = $modKey === 'stock' && $hasComboStock;
                                    $isChecked = ($branchStates[$modKey] ?? 'off') !== 'off';
                                @endphp
                                <label wire:key="activation-mod-{{ $branchKey }}-{{ $modKey }}"
                                    class="flex items-start gap-3 rounded-lg border p-3 transition-colors {{ $needsPdv ? 'cursor-not-allowed border-neutral-100 bg-neutral-50/70 opacity-60 dark:border-zinc-700 dark:bg-zinc-900/30' : ($isChecked ? 'cursor-pointer border-[#7A00A3] bg-purple-50/40 dark:border-purple-500 dark:bg-purple-950/30' : 'cursor-pointer border-neutral-200 bg-white hover:border-neutral-300 dark:border-zinc-700 dark:bg-zinc-800/80') }}">
                                    @if ($isComboStock)
                                        <input
                                            wire:key="activation-mod-cb-{{ $branchKey }}-{{ $modKey }}-combo"
                                            type="checkbox"
                                            checked
                                            disabled
                                            class="mt-0.5 accent-[#7A00A3] shrink-0"
                                        />
                                    @else
                                        <input
                                            wire:key="activation-mod-cb-{{ $branchKey }}-{{ $modKey }}-select"
                                            type="checkbox"
                                            wire:model.live="moduleGrid.{{ $branchKey }}.{{ $modKey }}"
                                            @if ($needsPdv) disabled @endif
                                            class="mt-0.5 accent-[#7A00A3] shrink-0"
                                        />
                                    @endif
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                                            <span class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $mod['label'] }}</span>
                                            <span class="text-xs font-semibold {{ $isComboStock ? 'text-green-700 dark:text-green-400' : 'text-neutral-600 dark:text-neutral-300' }}">
                                                @if ($isComboStock)
                                                    Grátis (PDV + Fiscal)
                                                @else
                                                    + R$ {{ number_format($mod['price'], 2, ',', '.') }}/mês
                                                @endif
                                            </span>
                                        </div>
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">{{ $mod['description'] }}</p>
                                    </div>
                                </label>
                            @endforeach
                        </div>

                        {{-- Maquininhas integradas por filial (requer PDV na filial) --}}
                        <div wire:key="activation-terminals-{{ $branchKey }}"
                            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 transition-colors {{ $hasPdv ? ($branchTerminals > 0 ? 'border-[#7A00A3] bg-purple-50/40 dark:border-purple-500 dark:bg-purple-950/30' : 'border-neutral-200 bg-white dark:border-zinc-700 dark:bg-zinc-800/80') : 'border-neutral-100 bg-neutral-50/70 opacity-60 dark:border-zinc-700 dark:bg-zinc-900/30' }}">
                            <div class="min-w-0 flex-1 basis-56">
                                <div class="flex flex-wrap items-center justify-between gap-1.5">
                                    <span class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Maquininhas integradas (ConnectTEF)</span>
                                    <span class="text-xs font-semibold text-neutral-600 dark:text-neutral-300">
                                        + R$ {{ number_format($terminalPrice, 2, ',', '.') }}/mês cada
                                    </span>
                                </div>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                                    {{ $hasPdv ? 'Já entra na mesma assinatura. Depois basta gerar o QR nos Primeiros Passos sem pagar de novo.' : 'Ative o módulo PDV nesta filial para incluir maquininhas.' }}
                                </p>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <button
                                    type="button"
                                    wire:click="decrementBranchTerminals('{{ $branchKey }}')"
                                    @if (! $hasPdv || $branchTerminals <= 0) disabled @endif
                                    aria-label="Diminuir maquininhas de {{ $card['name'] }}"
                                    class="flex h-11 w-11 sm:h-9 sm:w-9 items-center justify-center rounded-lg border border-neutral-300 bg-white text-sm font-bold text-neutral-700 transition-transform duration-100 hover:bg-neutral-50 active:scale-95 disabled:cursor-not-allowed disabled:opacity-40 dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100"
                                >−</button>
                                <span class="w-6 text-center text-sm font-bold text-neutral-900 dark:text-neutral-100" data-branch-terminal-count="{{ $branchKey }}">{{ $branchTerminals }}</span>
                                <button
                                    type="button"
                                    wire:click="incrementBranchTerminals('{{ $branchKey }}')"
                                    @if (! $hasPdv || $branchTerminals >= \App\Services\Company\ActivationPaymentService::MAX_TERMINALS_PER_BRANCH) disabled @endif
                                    aria-label="Aumentar maquininhas de {{ $card['name'] }}"
                                    class="flex h-11 w-11 sm:h-9 sm:w-9 items-center justify-center rounded-lg border border-neutral-300 bg-white text-sm font-bold text-neutral-700 transition-transform duration-100 hover:bg-neutral-50 active:scale-95 disabled:cursor-not-allowed disabled:opacity-40 dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100"
                                >+</button>
                            </div>
                        </div>
                    @endif
                </div>
            @endforeach

            @if ($canAddMoreBranches && ! $addingBranch && count($branchCards) > 1)
                <div>
                    <button
                        type="button"
                        wire:click="openAddBranch"
                        class="flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-dashed border-neutral-300 px-4 py-2.5 text-sm font-medium text-neutral-700 transition-colors hover:border-[#7A00A3] hover:bg-purple-50/40 hover:text-[#7A00A3] focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-600 dark:border-zinc-600 dark:text-neutral-300 dark:hover:border-purple-400 dark:hover:bg-purple-950/20 dark:hover:text-purple-200"
                    >
                        <flux:icon.plus class="size-4" aria-hidden="true" />
                        Adicionar mais uma filial
                    </button>
                </div>
            @endif
        </div>
    @endif

    {{-- Resumo transparente da cobrança --}}
    @if ($delayDays > 0 || $extraBranchesCount > 0)
        <div aria-live="polite" class="rounded-xl border border-purple-200 bg-purple-50/60 p-4 text-sm space-y-1.5 dark:border-purple-800/60 dark:bg-purple-950/30">
            @if ($extraBranchesCount > 0 && $extraBranchPrice !== null)
                <div class="flex items-center justify-between gap-3 text-xs text-neutral-700 dark:text-neutral-300">
                    <span>Plano base ({{ $includedBranches }} {{ $includedBranches === 1 ? 'filial inclusa' : 'filiais inclusas' }})</span>
                    <span class="shrink-0 whitespace-nowrap">R$ {{ number_format($planMonthly, 2, ',', '.') }}/mês</span>
                </div>
                <div class="flex items-center justify-between gap-3 text-xs text-neutral-700 dark:text-neutral-300">
                    <span>Filiais extras ({{ $extraBranchesCount }} × R$ {{ number_format($extraBranchPrice, 2, ',', '.') }})</span>
                    <span class="shrink-0 whitespace-nowrap">+ R$ {{ number_format($extraBranchesCount * $extraBranchPrice, 2, ',', '.') }}/mês</span>
                </div>
                <div class="border-t border-purple-200/70 pt-1.5 dark:border-purple-800/50"></div>
            @endif

            @if ($delayDays > 0)
                <div class="flex items-center justify-between gap-3 font-bold text-neutral-900 dark:text-neutral-100">
                    <span>Cobrança hoje</span>
                    <span class="shrink-0 whitespace-nowrap text-green-700 dark:text-green-400">R$ 0,00</span>
                </div>
                <div class="flex items-center justify-between gap-3 text-neutral-700 dark:text-neutral-300">
                    <span>Em {{ $delayDays }} dias ({{ $billingDate }}) — {{ $setupFee > 0 ? 'taxa de ativação + 1º mês' : '1º mês' }}</span>
                    <span class="shrink-0 whitespace-nowrap font-semibold">R$ {{ number_format($total, 2, ',', '.') }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 text-neutral-600 dark:text-neutral-400 text-xs">
                    <span>Meses seguintes (no mesmo cartão)</span>
                    <span class="shrink-0 whitespace-nowrap">R$ {{ number_format($monthly, 2, ',', '.') }}/mês</span>
                </div>
                <p class="pt-1 text-xs text-neutral-500 dark:text-neutral-400">
                    Se cancelar antes de {{ $billingDate }} na tela de Assinatura, nada será cobrado.
                </p>
            @else
                <div class="flex items-center justify-between gap-3 font-bold text-neutral-900 dark:text-neutral-100">
                    <span>Cobrança agora ({{ $setupFee > 0 ? 'taxa de ativação + 1º mês' : '1º mês' }})</span>
                    <span class="shrink-0 whitespace-nowrap">R$ {{ number_format($total, 2, ',', '.') }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 text-neutral-600 dark:text-neutral-400 text-xs">
                    <span>Meses seguintes (no mesmo cartão)</span>
                    <span class="shrink-0 whitespace-nowrap">R$ {{ number_format($monthly, 2, ',', '.') }}/mês</span>
                </div>
            @endif
        </div>
    @endif

    <x-onboarding.card-fields
        class="max-w-lg"
        :total="$total"
        :monthly="$monthly"
        :delay-days="$delayDays"
        :billing-date="$billingDate"
        :card-success="$cardSuccess"
        :card-error="$cardError"
        :card-processing="$cardProcessing"
    />
</div>
