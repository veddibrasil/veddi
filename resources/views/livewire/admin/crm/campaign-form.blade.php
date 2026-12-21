<div class="space-y-6">
    @if($editable)
        <x-admin.unsaved-guard :save="['save','send']" :ignore="['segments','minOrders','inactiveDays','activeDays']" />
    @endif
    <x-admin.page-header
        :title="$isAutomation ? 'Texto da automação' : ($campaignId ? ($editable ? 'Editar campanha' : 'Campanha enviada') : 'Nova campanha')"
        description="Texto simples: escreva como numa mensagem. Linha em branco separa parágrafos; o botão do cardápio entra sozinho no fim."
        :back-route="route('admin.crm.campaigns')"
        back-label="Voltar para Campanhas"
    />

    <x-admin.flash-status />
    <x-admin.flash-error />

    <form wire:submit="save" class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-admin.form-card title="Mensagem">
                <flux:input wire:model="name" label="Nome interno" placeholder="Ex.: Promoção de terça" :disabled="! $editable" maxlength="120" />
                <flux:input wire:model="subject" label="Assunto do e-mail" :disabled="! $editable" maxlength="150" />
                <flux:textarea wire:model="body" label="Texto" rows="10" :disabled="! $editable" maxlength="5000" />

                <div class="rounded-lg bg-neutral-50 p-3 text-xs text-neutral-600 dark:bg-zinc-900/40 dark:text-neutral-300">
                    <p class="mb-1 font-semibold">Variáveis</p>
                    <ul class="grid gap-1 sm:grid-cols-2">
                        @foreach($variables as $key => $label)
                            <li><code class="rounded bg-white px-1 dark:bg-zinc-800">&#123;&#123;{{ $key }}&#125;&#125;</code> {{ $label }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-2">Link do cardápio: {{ $menuUrl }}</p>
                </div>
            </x-admin.form-card>
        </div>

        <div class="space-y-6">
            @unless($isAutomation)
                <x-admin.form-card title="Para quem">
                    <div class="space-y-2">
                        @foreach($segmentOptions as $key => $label)
                            <flux:checkbox wire:model.live="segments" value="{{ $key }}" :label="$label" :disabled="! $editable" />
                        @endforeach
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">Nenhum marcado = todos os segmentos.</p>
                    </div>
                    <flux:input wire:model.live.debounce.500ms="minOrders" type="number" min="0" label="Mínimo de pedidos" :disabled="! $editable" />
                    <flux:input wire:model.live.debounce.500ms="inactiveDays" type="number" min="0" label="Sem pedir há mais de (dias)" :disabled="! $editable" />
                    <flux:input wire:model.live.debounce.500ms="activeDays" type="number" min="0" label="Pediu nos últimos (dias)" :disabled="! $editable" />

                    <div class="rounded-lg border border-brand-200 bg-brand-50 px-3 py-2 text-sm text-brand-800 dark:border-brand-800 dark:bg-brand-900/30 dark:text-brand-200">
                        <span class="num font-semibold">{{ $this->audienceCount }}</span>
                        {{ $this->audienceCount === 1 ? 'cliente aceita' : 'clientes aceitam' }} e-mail neste público.
                    </div>
                    @if($this->audienceCount > (int) config('crm.max_recipients_per_campaign', 5000))
                        <p role="status" class="text-xs text-amber-800 dark:text-amber-300">
                            O limite por campanha é de {{ number_format((int) config('crm.max_recipients_per_campaign', 5000), 0, ',', '.') }} envios. Refine os filtros para segmentar melhor.
                        </p>
                    @endif
                </x-admin.form-card>
            @endunless

            @if($editable)
                <div class="flex flex-col gap-2">
                    <x-admin.button type="submit" :variant="$isAutomation ? 'primary' : 'outline'" wire:loading.attr="disabled" wire:target="save">{{ $isAutomation ? 'Salvar texto' : 'Salvar rascunho' }}</x-admin.button>
                    <flux:button type="button" wire:click="sendTest" wire:loading.attr="disabled" wire:target="sendTest" icon="paper-airplane">
                        <span wire:loading.remove wire:target="sendTest">Enviar prévia para mim</span>
                        <span wire:loading wire:target="sendTest">Enviando prévia…</span>
                    </flux:button>
                    @unless($isAutomation)
                        <x-admin.button
                            type="button"
                            wire:click="send"
                            wire:confirm="Enviar agora para os clientes deste público? Não dá para desfazer."
                            wire:loading.attr="disabled"
                            wire:target="send"
                            :disabled="$this->audienceCount === 0"
                        >Enviar campanha</x-admin.button>
                        @if($this->audienceCount === 0)
                            <p class="text-xs text-neutral-600 dark:text-neutral-400">O envio fica liberado quando houver ao menos 1 cliente com consentimento neste público.</p>
                        @endif
                    @endunless
                </div>
            @endif
        </div>
    </form>
</div>
