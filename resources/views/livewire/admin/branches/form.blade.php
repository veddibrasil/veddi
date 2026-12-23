@php
    $days = [0 => 'Domingo', 1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado'];
    $hasSlots = collect($scheduling_slots)->contains(fn ($daySlots) => ! empty($daySlots));
@endphp

<div class="w-full space-y-6">
    <x-admin.unsaved-guard :dirty-on="['addSchedulingSlot', 'removeSchedulingSlot']" />

    {{-- Editando, o breadcrumb das abas já leva de volta à lista; só a criação (sem abas) precisa da seta. --}}
    <x-admin.page-header
        :back-route="$isEditing ? null : route('admin.branches.index')"
        back-label="Voltar para filiais"
        :title="$isEditing ? 'Editar filial' : 'Nova filial'"
        description="Nome, endereço, contato e horários de funcionamento da loja."
    />

    @if ($isEditing && $branch)
        <x-admin.branch-nav :branch="$branch" current="edit" />
        @if ($branch->company && auth()->user()->isCompanyAdmin($branch->company))
            <p data-setup-hide class="text-sm text-neutral-600 dark:text-neutral-400">
                Módulos (PDV, Nota Fiscal, Garçom, Totem e Estoque) são contratados por filial.
                <a href="{{ route('admin.billing') }}" wire:navigate class="font-semibold text-brand-600 hover:underline dark:text-brand-400">Gerenciar em Assinatura →</a>
            </p>
        @endif
    @endif

    <x-admin.flash-status />

    @if ($planLimitReached)
        <x-admin.alert variant="warning" heading="Limite de filiais do plano atual atingido" role="alert">
            @if (app()->bound('current.company') && app('current.company')->isVeddi())
                Para criar mais filiais, assine o plano.
            @else
                Para criar mais filiais, mude para o plano VEDDI, sem limite de filiais.
            @endif
            @if (app()->bound('current.company') && auth()->user()?->isCompanyAdmin(app('current.company')))
                <a href="{{ route('admin.billing') }}" wire:navigate class="font-semibold hover:underline max-sm:inline-block max-sm:py-3">Ver planos →</a>
            @else
                Peça ao administrador da empresa.
            @endif
        </x-admin.alert>
    @endif

    <fieldset @disabled(! $canSave) class="min-w-0 space-y-6" x-enter-next="$wire.save()">
        <legend class="sr-only">Dados da filial</legend>

        <x-admin.form-card title="Informações básicas">
            @if ($needsCompanySelect)
                <div>
                    {{-- .live: a lista de filiais para copiar o cardápio depende da empresa escolhida. --}}
                    <flux:select wire:model.live="company_id" label="Empresa" placeholder="Selecione uma empresa...">
                        @foreach ($companies as $company)
                            <flux:select.option value="{{ $company->id }}">{{ $company->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <flux:input wire:model="name" label="Nome da filial" placeholder="Ex: Filial Centro" />
                </div>
                <div>
                    <flux:input
                        wire:model="phone"
                        mask-dynamic="$input.replace(/\D/g,'').length <= 10 ? '(99) 9999-9999' : '(99) 99999-9999'"
                        label="Telefone (opcional)"
                        placeholder="(44) 99999-9999"
                    />
                </div>
                <flux:input wire:model="default_prep_time_minutes" type="number" min="5" max="1440" label="Preparo padrão (min)" description="Usado quando o produto não define tempo próprio." />
                <flux:input wire:model="default_delivery_time_minutes" type="number" min="5" max="1440" label="Trajeto após a saída (min)" description="Tempo estimado da saída até a entrega ao cliente." />
                <flux:input wire:model="sla_warning_pct" type="number" min="1" max="100" label="Alertar ao atingir (% do prazo)" description="Percentual do tempo de preparo em que o Kanban destaca aviso." />
            </div>

            @php
                $reviewsCompanyId = $company_id ?: (app()->bound('current.company') ? app('current.company')->id : null);
            @endphp
            @if($reviewsCompanyId && \App\Support\CompanyFeature::enabled('reviews', (int) $reviewsCompanyId))
                <fieldset class="space-y-3 border-t border-neutral-100 pt-4 dark:border-zinc-700">
                    <legend class="text-sm font-semibold text-neutral-800 dark:text-neutral-200">Avaliações</legend>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start">
                        <div class="pt-1">
                            <flux:checkbox
                                wire:model.live="reviews_enabled"
                                label="Receber avaliações após a entrega"
                                description="Exibe o formulário de nota ao cliente por 7 dias no acompanhamento do pedido."
                            />
                        </div>
                        <flux:input
                            type="url"
                            wire:model="google_review_url"
                            label="Link de avaliação no Google (opcional)"
                            description="Mostrado apenas para quem der 5 estrelas. Ex.: https://g.page/r/... ou maps.app.goo.gl/..."
                            placeholder="https://g.page/r/..."
                            :disabled="! $reviews_enabled"
                        />
                    </div>
                </fieldset>
            @endif

            <div>
                <flux:input
                    wire:model="order_prefix"
                    label="Iniciais dos pedidos (opcional)"
                    placeholder="{{ $companyOrderPrefix ?: 'Ex: MGA' }}"
                    maxlength="10"
                    class="max-w-xs"
                />
                <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-1">
                    Ex.: pedido <strong>{{ $order_prefix ?: ($companyOrderPrefix ?: 'ORD') }}-{{ now()->year }}-0001</strong>.
                    Vazio usa o prefixo da empresa{{ $companyOrderPrefix ? " ({$companyOrderPrefix})" : '' }}.
                </p>
            </div>

            <div>
                <flux:checkbox wire:model="active" label="Filial ativa" />
            </div>
        </x-admin.form-card>

        <x-admin.form-card title="Endereço">
            {{-- CEP primeiro: ao completar os 8 dígitos, preenche rua, bairro, cidade e UF (ViaCEP). Tudo continua editável. --}}
            <div
                class="space-y-4"
                x-data="{
                    cepLoading: false,
                    cepMessage: '',
                    // Só leva ao próximo campo quem ainda está no CEP.
                    focusAfterCep(field) {
                        if (! document.activeElement?.matches('input[wire\\:model=cep]')) return;
                        this.$nextTick(() => this.$root.querySelector(`input[wire\\:model=${field}]`)?.focus());
                    },
                    async lookupCep(value) {
                        const digits = (value || '').replace(/\D/g, '');
                        if (digits.length !== 8) { this.cepMessage = ''; return; }
                        this.cepLoading = true;
                        this.cepMessage = '';
                        try {
                            const res = await fetch('https://viacep.com.br/ws/' + digits + '/json/');
                            const data = await res.json();
                            if (data.erro) { this.cepMessage = 'CEP não encontrado. Preencha o endereço manualmente.'; this.focusAfterCep('address'); return; }
                            if (data.logradouro) $wire.address = data.logradouro;
                            if (data.bairro) $wire.neighborhood = data.bairro;
                            if (data.localidade) $wire.city = data.localidade;
                            if (data.uf) $wire.state = data.uf;
                            this.cepMessage = 'Endereço preenchido pelo CEP. Confira e informe o número.';
                            this.focusAfterCep(data.logradouro ? 'number' : 'address');
                        } catch (e) {
                            this.cepMessage = 'Não foi possível consultar o CEP agora. Preencha o endereço manualmente.';
                        } finally {
                            this.cepLoading = false;
                        }
                    },
                }"
            >
                <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                    <div>
                        <flux:input
                            wire:model="cep"
                            mask="99999-999"
                            inputmode="numeric"
                            autocomplete="postal-code"
                            label="CEP"
                            placeholder="00000-000"
                            x-on:input.debounce.400ms="lookupCep($event.target.value)"
                        />
                    </div>
                    <div class="sm:col-span-2">
                        <flux:input wire:model="address" label="Rua" placeholder="Ex: Av. Brasil" />
                    </div>
                    <div>
                        <flux:input wire:model="number" label="Número" placeholder="123" />
                    </div>
                </div>

                <p x-show="cepLoading" x-cloak class="text-xs text-neutral-600 dark:text-neutral-400" role="status">Buscando endereço…</p>
                <p x-show="cepMessage" x-cloak x-text="cepMessage" class="text-xs text-neutral-600 dark:text-neutral-400" role="status"></p>

                <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="neighborhood" label="Bairro" placeholder="Centro" />
                    </div>
                    <div>
                        <flux:input wire:model="city" label="Cidade" placeholder="Maringá" />
                    </div>
                    <div>
                        <flux:select wire:model="state" label="UF" placeholder="Selecione">
                            @foreach (\App\Livewire\Admin\Branches\Form::STATES as $uf => $stateName)
                                <flux:select.option value="{{ $uf }}">{{ $uf }} — {{ $stateName }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </div>

                <div>
                    <flux:input wire:model="complement" label="Complemento (opcional)" placeholder="Apto 12, Bloco B..." />
                </div>
            </div>
        </x-admin.form-card>

        <x-admin.form-card title="Horário de funcionamento">
            @error('available_days') <p class="text-red-500 text-xs">{{ $message }}</p> @enderror

            <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                @foreach ($days as $dayIndex => $dayLabel)
                    <x-admin.business-hours-row
                        :day-index="$dayIndex"
                        :day-label="$dayLabel"
                        :is-active="in_array($dayIndex, $available_days)"
                    />
                @endforeach
            </div>
        </x-admin.form-card>

        {{-- Só na criação e quando já existe outra filial: a nova passa a vender os mesmos produtos. --}}
        @if (! $isEditing && $copySources->isNotEmpty())
            <x-admin.form-card title="Cardápio e atalhos da filial">
                <div>
                    <flux:select wire:model.live="copyMenuFromBranchId" label="Copiar produtos e categorias de">
                        <flux:select.option value="">Não copiar — começar sem produtos</flux:select.option>
                        @foreach ($copySources as $source)
                            <flux:select.option value="{{ $source->id }}">
                                {{ $source->name }}{{ $source->active ? '' : ' (inativa)' }} — {{ $copySourceProductCounts[$source->id] ?? 0 }} produto(s)
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($selectedCopySource)
                    <div class="space-y-3 rounded-lg border border-purple-100 bg-purple-50/40 p-3 dark:border-purple-800/50 dark:bg-purple-950/20">
                        @if ($selectedCopySource->payment_methods !== null)
                            <flux:checkbox
                                wire:model="copyPaymentsFromSource"
                                :label="'Copiar também as formas de pagamento de '.$selectedCopySource->name"
                                description="A nova filial já nasce com as formas de pagamento salvas (você pode ajustar depois)."
                            />
                        @endif

                        @if (! empty($selectedCopySource->business_hours))
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                <span class="text-xs text-neutral-600 dark:text-neutral-300">Quer usar os mesmos horários e tempos de preparo?</span>
                                <flux:button type="button" size="sm" variant="outline" icon="clock" wire:click="applyHoursFromSource" wire:loading.attr="disabled">
                                    Aplicar horários de {{ $selectedCopySource->name }}
                                </flux:button>
                            </div>
                        @endif
                    </div>
                @endif

                <p class="text-xs text-neutral-600 dark:text-neutral-400">
                    A nova filial passa a vender os mesmos produtos da filial escolhida, com suas categorias e adicionais.
                    Preço, foto e descrição continuam compartilhados: editar um produto muda nas duas filiais.
                    O estoque não é copiado — produtos com controle de estoque começam zerados até você lançar a quantidade desta filial.
                </p>
            </x-admin.form-card>
        @endif
    </fieldset>

    {{-- Agendamento: recolhido no guia ou quando a empresa não usa agendamento (evita uma segunda lista de 7 dias sem uso). --}}
    <div
        x-data="{ open: @js($setupStep === null && ($schedulingEnabled || $hasSlots)) }"
        class="bg-white border rounded-xl shadow-sm dark:bg-zinc-800 dark:border-zinc-700"
    >
        <button
            type="button"
            x-on:click="open = ! open"
            x-bind:aria-expanded="open.toString()"
            aria-controls="scheduling-slots-panel"
            class="flex w-full items-center justify-between gap-3 rounded-xl p-6 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500"
        >
            <span>
                <span class="block font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Horários de agendamento</span>
                <span class="mt-1 block text-xs text-neutral-600 dark:text-neutral-400">
                    @if ($schedulingEnabled)
                        Agendamento ativo na empresa. Defina os intervalos em que o cliente pode agendar.
                    @elseif ($hasSlots)
                        Há horários cadastrados, mas o agendamento está desativado nas configurações da empresa.
                    @else
                        Opcional — só é usado se o agendamento estiver ativado nas configurações da empresa.
                    @endif
                </span>
            </span>
            <flux:icon name="chevron-down" class="size-5 shrink-0 text-neutral-500 transition-transform" x-bind:class="open ? 'rotate-180' : ''" />
        </button>

        <div id="scheduling-slots-panel" x-show="open" x-cloak class="space-y-4 px-6 pb-6">
            <p class="text-xs text-neutral-600 dark:text-neutral-400">
                Defina os intervalos em que os clientes podem agendar pedidos. Se nenhum horário for definido para um dia, o agendamento usará o horário de funcionamento normal daquele dia.
            </p>

            @if ($canCompanySettings)
                <p data-setup-hide class="text-xs text-neutral-600 dark:text-neutral-400">
                    {{ $schedulingEnabled ? 'Para desativar o agendamento ou mudar a antecedência mínima, veja' : 'Para usar o agendamento, ative-o em' }}
                    <a href="{{ route('admin.settings') }}#agendamento" class="font-medium text-brand-700 underline underline-offset-2 hover:text-brand-800 dark:text-brand-400 dark:hover:text-brand-300">Configurações › Empresa › Agendamento de pedidos</a>.
                </p>
            @endif

            <fieldset @disabled(! $canSave) class="min-w-0">
                <legend class="sr-only">Horários de agendamento por dia</legend>
                <div class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($days as $dayIndex => $dayLabel)
                        <x-admin.scheduling-slots-row
                            :day-index="$dayIndex"
                            :day-label="$dayLabel"
                            :is-active="in_array($dayIndex, $available_days)"
                            :slots="$scheduling_slots[$dayIndex] ?? []"
                        />
                    @endforeach
                </div>
            </fieldset>
        </div>
    </div>

    @error('active')
        <x-admin.alert variant="danger" role="alert">{{ $message }}</x-admin.alert>
    @enderror

    @if ($extraBranchQuote)
        <x-admin.alert variant="warning" heading="Filial cobrada à parte" role="alert">
            @if ($extraBranchQuote['new_plan'] ?? null)
                <p class="mb-2">
                    Ao adicionar esta filial, o preço do seu plano atual deixa de valer e a assinatura passa para o plano
                    <strong>{{ $extraBranchQuote['new_plan'] }}</strong>.
                </p>
            @endif
            <p>
                Cobrado agora no cartão salvo: <strong>R$ {{ number_format($extraBranchQuote['charge_now'], 2, ',', '.') }}</strong>
                (proporcional até {{ $extraBranchQuote['next_due_date'] }}). A mensalidade passa a ser
                <strong>R$ {{ number_format($extraBranchQuote['monthly_total'], 2, ',', '.') }}</strong>.
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <flux:button type="button" variant="primary" wire:click="confirmExtraBranch" wire:loading.attr="disabled">Confirmar e salvar</flux:button>
                <flux:button type="button" variant="ghost" wire:click="cancelExtraBranch">Cancelar</flux:button>
            </div>
        </x-admin.alert>
    @endif

    @if ($deactivationQuote)
        <x-admin.alert variant="warning" heading="A mensalidade vai mudar" role="alert">
            <p>
                Ao desativar, a filial e os módulos dela saem da assinatura: de
                <strong>R$ {{ number_format($deactivationQuote['current_total'], 2, ',', '.') }}</strong> para
                <strong>R$ {{ number_format($deactivationQuote['monthly_total'], 2, ',', '.') }}</strong> por mês.
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <flux:button type="button" variant="primary" wire:click="confirmDeactivation" wire:loading.attr="disabled">Desativar e salvar</flux:button>
                <flux:button type="button" variant="ghost" wire:click="cancelDeactivation">Manter ativa</flux:button>
            </div>
        </x-admin.alert>
    @endif

    <x-admin.form-actions
        :save-label="$isEditing ? 'Salvar alterações' : 'Criar filial'"
        :cancel-route="route('admin.branches.index')"
        :cancel-label="$isEditing ? 'Voltar à lista' : 'Cancelar'"
        :can-save="$canSave"
        :readonly-reason="$planLimitReached ? 'Não é possível criar: o plano atual não permite mais filiais.' : null"
        sticky
    />
</div>
