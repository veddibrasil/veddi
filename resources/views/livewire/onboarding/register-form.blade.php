<div class="flex flex-col gap-8" x-data="{ showTerms: false, termsAccepted: @entangle('termsAccepted') }">

    {{-- ── Header ── --}}
    <div>
        <p class="text-xs font-semibold uppercase tracking-widest text-[#7A00A3] mb-2">{{ config('plans.trial_days') }} dias grátis, sem cartão</p>
        <h1 class="text-2xl lg:text-3xl font-extrabold text-zinc-900 leading-tight" style="font-family: 'Montserrat', sans-serif;">
            @if($currentStep === 1) Dados da empresa
            @elseif($currentStep === 2) Suas filiais
            @elseif($currentStep === 3) Sua conta de acesso
            @else Seu plano
            @endif
        </h1>
        <p class="mt-1 text-sm text-zinc-500">
            @if($currentStep === 1) Como sua empresa será identificada na plataforma.
            @elseif($currentStep === 2) Inclua aqui todas as lojas que quer testar. Depois, configure cada uma nos Primeiros Passos.
            @elseif($currentStep === 3) Esses são os dados para acessar o painel.
            @else Teste grátis, sem cartão. Um plano só, para qualquer número de filiais.
            @endif
        </p>
    </div>

    {{-- ── Step progress ── --}}
    <div class="flex items-center gap-2">
        @foreach(['Empresa', 'Filiais', 'Usuário', 'Plano'] as $i => $label)
            @php $s = $i + 1; @endphp
            <div class="flex items-center {{ $s < 4 ? 'flex-1' : '' }}">
                <div class="flex flex-col items-center gap-1">
                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-bold transition-all duration-200
                        {{ $currentStep > $s ? 'bg-[#5c0079] text-white' : ($currentStep === $s ? 'bg-[#7A00A3] text-white ring-4 ring-purple-100' : 'bg-zinc-100 text-zinc-400') }}">
                        @if($currentStep > $s)
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                            </svg>
                        @else
                            {{ $s }}
                        @endif
                    </div>
                    <span class="text-[10px] font-medium {{ $currentStep === $s ? 'text-[#5c0079]' : 'text-zinc-500' }}">{{ $label }}</span>
                </div>
                @if($s < 4)
                    <div class="flex-1 h-0.5 mx-2 mb-4 rounded-full transition-all duration-300
                        {{ $currentStep > $s ? 'bg-[#5c0079]' : 'bg-zinc-200' }}"></div>
                @endif
            </div>
        @endforeach
    </div>

    {{-- ── Error ── --}}
    @if($errorMessage)
        <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
            <svg class="h-5 w-5 shrink-0 mt-0.5 text-red-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
            </svg>
            <span>{{ $errorMessage }}</span>
        </div>
    @endif

    {{-- ════════════════════════════════════
         STEP 1 — Company
    ════════════════════════════════════ --}}
    @if($currentStep === 1)
        <form wire:submit="nextStep" class="flex flex-col gap-5" novalidate>
            <div>
                <flux:input
                    wire:model.live.debounce.400ms="companyName"
                    label="Nome da empresa"
                    placeholder="Ex: Hamburgueria do João"
                    required
                    autofocus
                />
            </div>

            <div>
                <flux:input
                    wire:model.blur="slug"
                    label="Link da sua loja"
                    placeholder="hamburgueria-do-joao"
                    required
                />
                @if($slug)
                    <p class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-zinc-500">
                        <svg class="h-3.5 w-3.5 text-[#7A00A3]" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244" />
                        </svg>
                        Seus clientes vão pedir em:
                        <code class="font-mono font-medium text-[#5c0079] bg-purple-50 px-1.5 py-0.5 rounded break-all">{{ request()->getHost() }}/{{ $slug }}</code>
                    </p>
                @endif
            </div>

            <flux:button type="submit" variant="primary" class="w-full bg-[#7A00A3]! hover:bg-[#5c0079]! text-white! mt-2">
               Continuar →
            </flux:button>
        </form>
    @endif

    {{-- ════════════════════════════════════
         STEP 2 — Branches
    ════════════════════════════════════ --}}
    @if($currentStep === 2)
        <form wire:submit="nextStep" class="flex flex-col gap-5" novalidate>
            <div class="space-y-4 {{ $extraBranches !== [] ? 'rounded-2xl border border-zinc-200 bg-white p-4' : '' }}">
                @if($extraBranches !== [])
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-bold uppercase tracking-wide text-zinc-700">Filial 1 · Principal</span>
                        <span class="rounded-full bg-green-50 px-2.5 py-0.5 text-[11px] font-semibold text-green-700">Inclusa no plano</span>
                    </div>
                @endif

                <flux:input
                    wire:model="branchName"
                    x-init="$nextTick(() => $el.focus())"
                    label="Nome da filial principal"
                    placeholder="Ex: Loja Centro"
                    required
                    autofocus
                />

                <div>
                    <flux:input
                        wire:model.live="branchPhone"
                        label="Telefone da filial"
                        placeholder="(11) 99999-9999"
                        required
                        maxlength="15"
                    />
                    @if($branchPhoneValid)
                        <p class="mt-1.5 flex items-center gap-1.5 text-xs text-green-600">
                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                            </svg>
                            Telefone válido
                        </p>
                    @elseif($branchPhoneError)
                        <p class="mt-1.5 flex items-center gap-1.5 text-xs text-red-600">
                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                            </svg>
                            {{ $branchPhoneError }}
                        </p>
                    @endif
                </div>
            </div>

            {{-- Filiais extras adicionadas já no cadastro --}}
            @if($extraBranches !== [])
                <div class="space-y-3" aria-label="Filiais adicionais">
                    @foreach($extraBranches as $index => $extra)
                        <div
                            wire:key="register-extra-branch-{{ $extra['key'] }}"
                            @if($loop->last && $extra['name'] === '')
                                x-init="$nextTick(() => $el.querySelector('input')?.focus())"
                            @endif
                            x-data
                            x-init="$nextTick(() => $el.querySelector('input')?.focus())"
                            class="rounded-2xl border border-[#7A00A3]/30 bg-purple-50/25 p-4 space-y-3.5 transition-all duration-150"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-xs font-bold uppercase tracking-wide text-[#5c0079]">Filial {{ $index + 2 }}</span>
                                    @if($this->extraBranchUnitPrice > 0)
                                        <span class="rounded-full bg-purple-100 px-2.5 py-0.5 text-[11px] font-semibold text-[#7A00A3]">
                                            + R$ {{ number_format($this->extraBranchUnitPrice, 2, ',', '.') }}/mês após o teste
                                        </span>
                                    @endif
                                </div>
                                <button
                                    type="button"
                                    wire:click="removeExtraBranch('{{ $extra['key'] }}')"
                                    aria-label="Remover filial {{ $index + 2 }}"
                                    class="inline-flex min-h-11 sm:min-h-8 items-center gap-1 rounded-lg px-2.5 py-1 text-xs font-medium text-red-600 transition-transform duration-100 hover:bg-red-50 active:scale-95 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-600"
                                >
                                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                    </svg>
                                    Remover
                                </button>
                            </div>

                            <flux:input
                                wire:model="extraBranches.{{ $index }}.name"
                                label="Nome da filial {{ $index + 2 }}"
                                placeholder="Ex: Loja Shopping"
                                required
                            />

                            <flux:input
                                wire:model.live.debounce.300ms="extraBranches.{{ $index }}.phone"
                                label="Telefone (opcional)"
                                placeholder="(11) 99999-9999"
                                maxlength="15"
                            />
                        </div>
                    @endforeach
                </div>
            @endif

            @error('extraBranches')
                <p class="text-xs text-red-600" role="alert">{{ $message }}</p>
            @enderror

            @if(count($extraBranches) < \App\Livewire\Onboarding\RegisterForm::MAX_EXTRA_BRANCHES)
                <div class="space-y-1.5">
                    <button
                        type="button"
                        wire:click="addExtraBranch"
                        wire:loading.attr="disabled"
                        wire:target="addExtraBranch"
                        class="flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-dashed border-purple-300 bg-purple-50/30 px-4 py-2.5 text-sm font-semibold text-[#7A00A3] transition-all duration-150 hover:border-[#7A00A3] hover:bg-purple-50 active:scale-[0.99] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#7A00A3]"
                    >
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        <span>Adicionar outra filial</span>
                    </button>
                    @if($extraBranches === [] && $this->extraBranchUnitPrice > 0)
                        <p class="text-xs text-zinc-600">
                            Opcional. Após os {{ config('plans.trial_days') }} dias grátis, cada filial extra custa R$ {{ number_format($this->extraBranchUnitPrice, 2, ',', '.') }}/mês.
                        </p>
                    @endif
                </div>
            @endif

            <div role="status" aria-atomic="true" @if($extraBranches === []) hidden @endif>
                @if($extraBranches !== [])
                    <p class="text-sm font-medium text-zinc-700">
                        {{ $this->totalBranchCount }} filiais no cadastro
                        @if($this->extraBranchesPrice > 0)
                            <span class="block text-xs font-normal text-zinc-600">
                                Após o teste grátis, as filiais extras somam R$ {{ number_format($this->extraBranchesPrice, 2, ',', '.') }}/mês.
                            </span>
                        @endif
                    </p>
                @endif
            </div>

            <div class="flex gap-3 mt-2">
                <button type="button" wire:click="prevStep"
                    class="flex-1 flex items-center justify-center gap-1.5 rounded-xl border border-zinc-200 bg-white px-4 py-2.5 text-sm font-medium text-zinc-600 hover:bg-zinc-50 transition-colors">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
                    </svg>
                    Voltar
                </button>
                <flux:button type="submit" variant="primary" class="flex-1 bg-[#7A00A3]! hover:bg-[#5c0079]! text-white!">
                    Continuar →
                </flux:button>
            </div>
        </form>
    @endif

    {{-- ════════════════════════════════════
         STEP 3 — User
    ════════════════════════════════════ --}}
    @if($currentStep === 3)
        <form wire:submit="nextStep" class="flex flex-col gap-5" novalidate>
            <flux:input
                wire:model="userName"
                x-init="$nextTick(() => $el.focus())"
                label="Seu nome completo"
                placeholder="João Silva"
                required
                autofocus
            />

            <flux:input
                wire:model="userEmail"
                label="E-mail"
                type="email"
                placeholder="joao@empresa.com.br"
                required
                autocomplete="email"
            />

            {{-- Medidor de força calculado no navegador: a senha só vai ao servidor no "Continuar". --}}
            <div x-data="{
                get pw() { return $wire.userPassword || '' },
                get remaining() { return Math.max(0, 8 - Array.from(this.pw).length) },
                get hasMin() { return this.remaining === 0 },
                get hasLetter() { return /\p{L}/u.test(this.pw) },
                get hasNumber() { return /\p{N}/u.test(this.pw) },
                get hasSpecial() { return /[\p{P}\p{S}]/u.test(this.pw) },
                get strength() {
                    if (this.pw.length === 0) return 0
                    if (!this.hasMin || !this.hasLetter || !this.hasNumber) return 1
                    return this.hasSpecial ? 3 : 2
                },
                get feedback() {
                    if (this.remaining > 1) return 'Faltam ' + this.remaining + ' caracteres'
                    if (this.remaining === 1) return 'Falta 1 caractere'
                    if (!this.hasLetter) return 'Inclua uma letra'
                    if (!this.hasNumber) return 'Inclua um número'
                    return this.hasSpecial ? 'Senha forte' : 'Senha média'
                },
            }">
                <flux:input
                    wire:model="userPassword"
                    label="Senha"
                    type="password"
                    placeholder="Mínimo 8 caracteres"
                    required
                    viewable
                />

                <div x-show="strength > 0" style="display: none">
                    {{-- Strength bar --}}
                    <div class="mt-2.5 flex gap-1">
                        <template x-for="i in 3" :key="i">
                            <div class="h-1 flex-1 rounded-full transition-all duration-300"
                                :class="strength >= i
                                    ? (strength === 1 ? 'bg-red-400' : (strength === 2 ? 'bg-amber-400' : 'bg-green-500'))
                                    : 'bg-zinc-200'"></div>
                        </template>
                    </div>
                    <p class="mt-1 text-xs font-medium"
                        :class="strength === 1 ? 'text-red-500' : (strength === 2 ? 'text-amber-500' : 'text-green-600')"
                        role="status" x-text="feedback"></p>

                    {{-- Checklist --}}
                    <ul class="mt-2.5 space-y-1">
                        @foreach([
                            ['hasMin',     '8 caracteres no mínimo'],
                            ['hasLetter',  'Contém letras'],
                            ['hasNumber',  'Contém números'],
                            ['hasSpecial', 'Caractere especial (opcional)'],
                        ] as [$check, $label])
                            <li class="flex items-center gap-2 text-xs" :class="{{ $check }} ? 'text-green-600' : 'text-zinc-400'">
                                <svg x-show="{{ $check }}" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                </svg>
                                <svg x-show="! {{ $check }}" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                </svg>
                                {{ $label }}
                            </li>
                        @endforeach
                    </ul>
                </div>

            </div>

            {{-- LGPD: consentimento opcional e desmarcado; gravado com data em users.marketing_opt_in_at. --}}
            <flux:checkbox wire:model="marketingOptIn" label="Quero receber novidades, dicas e lançamentos da Veddi por e-mail" description="Opcional. Você pode sair a qualquer momento pelo link no e-mail." />

            <div class="flex gap-3 mt-2">
                <button type="button" wire:click="prevStep"
                    class="flex-1 flex items-center justify-center gap-1.5 rounded-xl border border-zinc-200 bg-white px-4 py-2.5 text-sm font-medium text-zinc-600 hover:bg-zinc-50 transition-colors">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
                    </svg>
                    Voltar
                </button>
                <flux:button type="submit" variant="primary" class="flex-1 bg-[#7A00A3]! hover:bg-[#5c0079]! text-white!">
                   Continuar →
                </flux:button>
            </div>
        </form>
    @endif

    {{-- ════════════════════════════════════
         STEP 4 — Plan Selection
    ════════════════════════════════════ --}}
    @if($currentStep === 4)
        <div class="flex flex-col gap-6">

            {{-- Plan cards --}}
            <div class="grid grid-cols-1 gap-3 pt-3">
                @foreach (App\Enums\Plan::sellable() as $option)
                    @php $selected = $plan === $option->value; @endphp
                    <label class="relative flex flex-col cursor-pointer rounded-2xl border-2 p-4 transition-all duration-200 select-none
                        {{ $selected ? 'border-[#7A00A3] shadow-md shadow-purple-100' : 'border-zinc-200 bg-white hover:border-zinc-300 hover:shadow-sm' }}">
                        <input type="radio" wire:model.live="plan" value="{{ $option->value }}" class="sr-only" />

                        <div class="absolute top-3.5 right-3.5 h-5 w-5 rounded-full border-2 transition-all flex items-center justify-center
                            {{ $selected ? 'border-[#7A00A3] bg-[#7A00A3]' : 'border-zinc-300 bg-white' }}">
                            @if($selected)
                                <svg class="h-2.5 w-2.5 text-white" fill="currentColor" viewBox="0 0 8 8"><circle cx="4" cy="4" r="3"/></svg>
                            @endif
                        </div>

                        <span class="text-2xl mb-3" aria-hidden="true">🚀</span>
                        <p class="font-bold text-zinc-900 text-base">{{ $option->label() }}</p>
                        <p class="mt-0.5 text-2xl font-extrabold text-zinc-900" style="font-family: 'Montserrat', sans-serif;">
                            R$ {{ number_format($option->monthlyPrice(), 0, ',', '.') }}<span class="text-sm font-normal text-zinc-400">/mês</span>
                        </p>
                        <p class="mt-1 text-xs text-green-600 font-medium">{{ config('plans.trial_days') }} dias grátis</p>
                        <div class="mt-4 space-y-2 text-sm text-zinc-600">
                            @foreach ([
                                'Pedidos ilimitados',
                                'Zero taxas por pedido',
                                $option->branchesLabel(),
                                ...array_filter([$option->extraBranchLabel()]),
                                'Pedidos do '.\App\Support\Marketplaces::label().' no painel',
                            ] as $feature)
                                <div class="flex items-center gap-2">
                                    <svg class="h-4 w-4 text-green-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                                    {{ $feature }}
                                </div>
                            @endforeach
                        </div>
                    </label>
                @endforeach
            </div>

            @error('plan')
                <p class="text-sm text-red-600 -mt-2">{{ $message }}</p>
            @enderror

            {{-- Módulos opcionais: cliente já pode escolher vários de uma vez no teste grátis --}}
            @if ($this->availableModules !== [])
                @php
                    $hasMultipleBranches = $this->totalBranchCount > 1;
                    $editingPerBranch = $hasMultipleBranches && ! $sameModulesForAllBranches;
                    $currentBranchKey = $editingPerBranch ? $activeModuleBranchKey : 'primary';
                    $activeModules = $this->modulesForBranch($currentBranchKey);
                    $activeHasPdv = in_array('pdv', $activeModules, true);
                    $activeComboStock = $activeHasPdv && in_array('fiscal', $activeModules, true);
                    $activeTerminals = $this->terminalsForBranch($currentBranchKey);
                    $moduleModelPath = $editingPerBranch ? "branchModules.{$currentBranchKey}" : 'selectedModules';
                @endphp
                <div class="space-y-3">
                    <div>
                        <p class="text-sm font-bold text-zinc-900">Módulos extras (opcional)</p>
                        <p class="text-xs text-zinc-500">
                            Marque o que quiser já testar nos {{ config('plans.trial_days') }} dias grátis. Os Primeiros Passos incluem configuração e aulas de cada módulo escolhido.
                        </p>
                    </div>

                    @if ($hasMultipleBranches)
                        <div class="rounded-xl border border-zinc-200 bg-zinc-50/70 p-3 space-y-2.5">
                            <flux:checkbox
                                wire:model.live="sameModulesForAllBranches"
                                :label="'Aplicar os mesmos módulos e maquininhas em todas as '.$this->totalBranchCount.' filiais'"
                                description="Desmarque se quiser escolher módulos diferentes para cada unidade."
                            />

                            @if ($editingPerBranch)
                                <div role="tablist" aria-label="Escolher filial para configurar módulos" class="flex flex-wrap gap-1.5 pt-1">
                                    @foreach ($this->allBranchEntries as $entry)
                                        @php
                                            $isCurrentTab = $entry['key'] === $currentBranchKey;
                                            $tabModCount = count($this->modulesForBranch($entry['key']));
                                        @endphp
                                        <button
                                            type="button"
                                            role="tab"
                                            wire:key="register-mod-tab-{{ $entry['key'] }}"
                                            wire:click="selectModuleBranch('{{ $entry['key'] }}')"
                                            aria-selected="{{ $isCurrentTab ? 'true' : 'false' }}"
                                            class="inline-flex min-h-10 items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition-all duration-150 active:scale-95 focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#7A00A3] {{ $isCurrentTab ? 'border-[#7A00A3] bg-[#7A00A3] text-white' : 'border-zinc-300 bg-white text-zinc-700 hover:border-zinc-400' }}"
                                        >
                                            <span>{{ $entry['name'] }}</span>
                                            @if ($tabModCount > 0)
                                                <span class="rounded-full px-1.5 py-0.5 text-[10px] {{ $isCurrentTab ? 'bg-white/20 text-white' : 'bg-purple-100 text-[#7A00A3]' }}">
                                                    {{ $tabModCount }}
                                                </span>
                                            @endif
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="grid grid-cols-1 gap-2">
                        @foreach ($this->availableModules as $modKey => $mod)
                            @php
                                $needsPdv = $mod['requires'] === 'pdv' && ! $activeHasPdv;
                                $isComboStock = $modKey === 'stock' && $activeComboStock;
                                $isChecked = in_array($modKey, $activeModules, true);
                            @endphp
                            <label wire:key="register-module-{{ $currentBranchKey }}-{{ $modKey }}"
                                class="flex items-start gap-3 rounded-xl border p-3 transition-colors {{ $needsPdv ? 'cursor-not-allowed border-zinc-100 bg-zinc-50/70 opacity-60' : ($isChecked ? 'cursor-pointer border-[#7A00A3] bg-purple-50/40' : 'cursor-pointer border-zinc-200 bg-white hover:border-zinc-300') }}">
                                @if ($isComboStock)
                                    <input
                                        wire:key="register-module-cb-{{ $currentBranchKey }}-{{ $modKey }}-combo"
                                        type="checkbox"
                                        value="{{ $modKey }}"
                                        checked
                                        disabled
                                        class="mt-0.5 accent-[#7A00A3] shrink-0"
                                    />
                                @else
                                    <input
                                        wire:key="register-module-cb-{{ $currentBranchKey }}-{{ $modKey }}-select"
                                        type="checkbox"
                                        value="{{ $modKey }}"
                                        wire:model.live="{{ $moduleModelPath }}"
                                        @if ($needsPdv) disabled @endif
                                        class="mt-0.5 accent-[#7A00A3] shrink-0"
                                    />
                                @endif
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="text-sm font-semibold text-zinc-800">{{ $mod['label'] }}</span>
                                        <span class="text-xs font-semibold {{ $isComboStock ? 'text-green-700' : 'text-zinc-600' }}">
                                            @if ($isComboStock)
                                                Grátis (combo PDV + Fiscal)
                                            @else
                                                + R$ {{ number_format($mod['price'], 2, ',', '.') }}/mês{{ $hasMultipleBranches && $sameModulesForAllBranches ? '/filial' : '' }}
                                            @endif
                                        </span>
                                    </div>
                                    <p class="text-xs text-zinc-500 mt-0.5">{{ $mod['description'] }}</p>
                                </div>
                            </label>
                        @endforeach
                    </div>

                    {{-- Maquininhas integradas (vinculadas ao PDV) --}}
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 transition-colors {{ $activeHasPdv ? ($activeTerminals > 0 ? 'border-[#7A00A3] bg-purple-50/40' : 'border-zinc-200 bg-white') : 'border-zinc-100 bg-zinc-50/70 opacity-60' }}">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-semibold text-zinc-800">Maquininhas integradas (ConnectTEF)</span>
                                <span class="text-xs font-semibold text-zinc-600">
                                    + R$ {{ number_format($this->terminalUnitPrice, 2, ',', '.') }}/mês cada
                                </span>
                            </div>
                            <p class="text-xs text-zinc-500 mt-0.5">
                                {{ $activeHasPdv ? 'Escolha quantas maquininhas vai usar'.($hasMultipleBranches && $sameModulesForAllBranches ? ' em cada filial' : ' nesta filial').' (o QR de vínculo fica pronto nos Primeiros Passos).' : 'Requer o módulo PDV marcado acima.' }}
                            </p>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <button
                                type="button"
                                wire:click="decrementBranchTerminals('{{ $currentBranchKey }}')"
                                @if (! $activeHasPdv || $activeTerminals <= 0) disabled @endif
                                aria-label="Diminuir quantidade de maquininhas"
                                class="flex h-10 w-10 sm:h-8 sm:w-8 items-center justify-center rounded-lg border border-zinc-300 bg-white text-sm font-bold text-zinc-700 transition-transform duration-100 hover:bg-zinc-50 active:scale-95 disabled:cursor-not-allowed disabled:opacity-40"
                            >−</button>
                            <span class="w-6 text-center text-sm font-bold text-zinc-900" data-terminal-count>{{ $activeTerminals }}</span>
                            <button
                                type="button"
                                wire:click="incrementBranchTerminals('{{ $currentBranchKey }}')"
                                @if (! $activeHasPdv || $activeTerminals >= \App\Services\Company\ActivationPaymentService::MAX_TERMINALS_PER_BRANCH) disabled @endif
                                aria-label="Aumentar quantidade de maquininhas"
                                class="flex h-10 w-10 sm:h-8 sm:w-8 items-center justify-center rounded-lg border border-zinc-300 bg-white text-sm font-bold text-zinc-700 transition-transform duration-100 hover:bg-zinc-50 active:scale-95 disabled:cursor-not-allowed disabled:opacity-40"
                            >+</button>
                        </div>
                    </div>
                </div>
            @endif

            {{-- O que é cobrado e quando --}}
            <div aria-live="polite" class="rounded-xl bg-zinc-50 border border-zinc-200 p-4 text-sm text-zinc-600 space-y-2">
                <div class="flex justify-between font-bold text-zinc-900">
                    <span>Total hoje</span>
                    <span class="text-green-700">R$ 0,00</span>
                </div>

                @if ($this->extraBranchesCount > 0 || $this->selectedModulesPrice > 0 || $this->selectedTerminalsPrice > 0)
                    <div class="space-y-1 border-t border-zinc-200 pt-2 text-xs text-zinc-600">
                        <div class="flex justify-between gap-2">
                            <span>Plano ({{ $this->includedBranches }} {{ $this->includedBranches === 1 ? 'filial inclusa' : 'filiais inclusas' }})</span>
                            <span class="whitespace-nowrap">R$ {{ number_format($this->planMonthlyPrice, 2, ',', '.') }}/mês</span>
                        </div>
                        @if ($this->extraBranchesCount > 0)
                            <div class="flex justify-between gap-2">
                                <span>Filiais extras ({{ $this->extraBranchesCount }} × R$ {{ number_format($this->extraBranchUnitPrice, 2, ',', '.') }})</span>
                                <span class="whitespace-nowrap">+ R$ {{ number_format($this->extraBranchesPrice, 2, ',', '.') }}/mês</span>
                            </div>
                        @endif
                        @if ($this->selectedModulesPrice > 0)
                            <div class="flex justify-between gap-2">
                                <span>Módulos extras</span>
                                <span class="whitespace-nowrap">+ R$ {{ number_format($this->selectedModulesPrice, 2, ',', '.') }}/mês</span>
                            </div>
                        @endif
                        @if ($this->selectedTerminalsPrice > 0)
                            <div class="flex justify-between gap-2">
                                <span>Maquininhas ({{ $this->totalCardTerminals }} × R$ {{ number_format($this->terminalUnitPrice, 2, ',', '.') }})</span>
                                <span class="whitespace-nowrap">+ R$ {{ number_format($this->selectedTerminalsPrice, 2, ',', '.') }}/mês</span>
                            </div>
                        @endif
                    </div>
                @endif

                <p>
                    Depois de {{ config('plans.trial_days') }} dias, se quiser continuar: taxa de ativação de
                    R$ {{ number_format($this->planSetupFee, 2, ',', '.') }} (única) e mensalidade de
                    <strong>R$ {{ number_format($this->estimatedMonthlyTotal, 2, ',', '.') }}</strong>
                    @php
                        $summaryParts = [];
                        if ($this->extraBranchesCount > 0) {
                            $summaryParts[] = $this->extraBranchesCount.' '.($this->extraBranchesCount === 1 ? 'filial extra' : 'filiais extras');
                        }
                        if ($this->totalSelectedModuleCount > 0) {
                            $summaryParts[] = $this->totalSelectedModuleCount.' '.($this->totalSelectedModuleCount === 1 ? 'módulo' : 'módulos');
                        }
                        if ($this->totalCardTerminals > 0) {
                            $summaryParts[] = $this->totalCardTerminals.' '.($this->totalCardTerminals === 1 ? 'maquininha' : 'maquininhas');
                        }
                    @endphp
                    @if ($summaryParts !== [])
                        (plano + {{ implode(' + ', $summaryParts) }}).
                    @else
                        .
                    @endif
                </p>
                <p class="text-xs text-zinc-500">Não pedimos cartão agora. Você também pode ajustar filiais e módulos ao ativar em Assinatura.</p>
            </div>

            {{-- CPF/CNPJ --}}
            <div>
                <flux:input
                    wire:model.live="asaasCpfCnpj"
                    label="CPF ou CNPJ do responsável"
                    placeholder="000.000.000-00 ou 00.000.000/0001-00"
                    required
                    maxlength="18"
                />
                @if($asaasCpfCnpjValid)
                    <p class="mt-1.5 flex items-center gap-1.5 text-xs text-green-600">
                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                        {{ strlen(preg_replace('/\D/', '', $asaasCpfCnpj)) === 11 ? 'CPF válido' : 'CNPJ válido' }}
                    </p>
                @elseif($asaasCpfCnpjError)
                    <p class="mt-1.5 flex items-center gap-1.5 text-xs text-red-600">
                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                        </svg>
                        {{ $asaasCpfCnpjError }}
                    </p>
                @else
                    <p class="mt-1.5 text-xs text-zinc-400 flex items-center gap-1">
                        <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
                        </svg>
                        Necessário para processar pagamentos. Seus dados são protegidos.
                    </p>
                @endif
            </div>

            {{-- Termos de Uso e políticas --}}
            <div class="flex items-start gap-3">
                <input type="checkbox" id="terms-accepted" x-model="termsAccepted" class="mt-0.5 accent-[#7A00A3] shrink-0">
                <span class="text-sm text-zinc-600">
                    <label for="terms-accepted" class="cursor-pointer">Li e aceito os <span class="sr-only">Termos de Uso e políticas</span></label>
                    <button type="button" x-on:click.prevent="showTerms = true"
                            class="text-[#7A00A3] hover:underline font-medium">
                        Termos de Uso e políticas
                    </button>
                </span>
            </div>
            <p x-show="! termsAccepted" class="-mt-4 pl-7 text-xs text-zinc-500">Marque o aceite para liberar o botão de criar conta.</p>
            @error('termsAccepted') <p class="text-xs text-red-600" role="alert">{{ $message }}</p> @enderror

            {{-- Dúvidas comuns antes de decidir --}}
            @php $modulePrice = fn (string $module) => 'R$ '.number_format(\App\Services\Company\AddonModulePricing::price($module), 0, ',', '.'); @endphp
            <div class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 text-sm" wire:ignore>
                <p class="px-4 py-2 text-xs font-semibold uppercase tracking-wide text-zinc-500">Dúvidas comuns</p>
                @foreach ([
                    'Como recebo o dinheiro dos pedidos?' => 'Dinheiro, maquininha e Pix direto: o cliente paga você na entrega ou retirada. Pix e cartão online pelo chat passam pela Vindi, que cobra as próprias taxas; a conta Vindi pode ser criada depois, no passo a passo.',
                    'PDV, nota fiscal e totem estão incluídos?' => 'Não. São módulos opcionais que você já pode marcar aqui para testar nos '.config('plans.trial_days').' dias grátis (ou ajustar ao ativar em Assinatura), na mesma fatura: PDV '.$modulePrice('pdv').', nota fiscal '.$modulePrice('fiscal').', garçom '.$modulePrice('waiter').' (precisa do PDV), totem '.$modulePrice('kiosk').' e estoque geral '.$modulePrice('stock').' (grátis para quem contrata PDV + nota fiscal).',
                    'Quando vem a primeira cobrança?' => 'Só quando você assinar, na tela Assinatura, até o fim do teste. Depois a mensalidade cai no mesmo cartão todo mês.',
                    'Posso cancelar?' => 'Sim, a qualquer momento em Assinatura. Quem cancela usa até o fim do período já pago, sem reembolso proporcional.',
                    'O que acontece depois do cadastro?' => 'Você entra direto no painel, num passo a passo: loja, endereço, entrega, pagamentos e cardápio.',
                ] as $question => $answer)
                    <details class="group px-4 py-2">
                        <summary class="cursor-pointer py-1 font-medium text-zinc-700">{{ $question }}</summary>
                        <p class="pb-2 text-zinc-500">{{ $answer }}</p>
                    </details>
                @endforeach
            </div>

            {{-- Submit --}}
            <div class="flex gap-3 pt-2">
                <button type="button" wire:click="prevStep"
                    class="flex items-center justify-center gap-1.5 rounded-xl border border-zinc-200 bg-white px-5 py-2.5 text-sm font-medium text-zinc-600 hover:bg-zinc-50 transition-colors">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
                    </svg>
                    Voltar
                </button>

                <button
                    wire:click="submit"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-75 cursor-not-allowed"
                    :disabled="! termsAccepted"
                    :class="{ 'opacity-50 cursor-not-allowed': ! termsAccepted }"
                    class="flex-1 flex items-center justify-center gap-2 rounded-xl px-6 py-2.5 text-sm font-bold text-white shadow-sm transition-all duration-200 disabled:opacity-75"
                    style="background: linear-gradient(135deg, #5c0079, #7A00A3);"
                >
                    <span wire:loading.remove wire:target="submit">
                        Começar teste grátis
                    </span>
                    <span wire:loading wire:target="submit" class="flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4z"></path>
                        </svg>
                        Criando sua conta...
                    </span>
                </button>
            </div>


        </div>
    @endif

{{-- Modal de Termos de Uso e políticas --}}
<div
    x-show="showTerms"
    role="dialog" aria-modal="true" aria-labelledby="terms-title"
    x-trap.inert.noscroll="showTerms"
    @keydown.escape.stop.prevent="showTerms = false"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    style="display:none"
    class="fixed inset-0 z-50 overflow-y-auto bg-black/60 backdrop-blur-sm p-4 sm:p-6"
>
    <div class="flex min-h-full items-center justify-center">
        
        <div
            @click.outside="showTerms = false"
            class="relative w-full max-w-2xl transform rounded-2xl bg-white shadow-2xl transition-all"
        >
            <div class="flex items-center justify-between p-6 border-b border-zinc-100">
                <h2 id="terms-title" class="text-xl font-extrabold text-zinc-900" style="font-family: 'Montserrat', sans-serif;">Termos de Uso e políticas</h2>
                <button type="button" aria-label="Fechar termos" @click="showTerms = false" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg p-1.5 text-zinc-400 hover:text-zinc-600 hover:bg-zinc-100 transition-colors">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <div class="max-h-[60vh] overflow-y-auto p-6">
                <x-legal.summary />
            </div>

            <div class=" flex-col sm:flex-row items-center justify-between gap-3 p-6 border-t border-zinc-100 bg-zinc-50/50 rounded-b-2xl">
                <button
                    @click="termsAccepted = true; showTerms = false"
                    class="w-full sm:flex-1 rounded-xl px-6 py-3 text-sm font-bold text-white shadow-md transition-all duration-200 active:scale-95"
                    style="background: linear-gradient(135deg, #5c0079, #7A00A3);"
                >
                    Li e aceito
                </button>
                <button
                    @click="showTerms = false"
                    class="w-full sm:w-auto rounded-xl border border-zinc-200 bg-white px-8 py-3 text-sm font-medium text-zinc-600 hover:bg-zinc-50 transition-colors"
                >
                    Fechar
                </button>
            </div>
        </div>
    </div>
</div>
</div>
