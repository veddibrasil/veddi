<div class="space-y-6">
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
                </x-admin.form-card>
            @endunless

            @if($editable)
                <div class="flex flex-col gap-2">
                    <flux:button type="submit" variant="{{ $isAutomation ? 'primary' : 'filled' }}">{{ $isAutomation ? 'Salvar texto' : 'Salvar rascunho' }}</flux:button>
                    <flux:button type="button" wire:click="sendTest" icon="paper-airplane">Enviar prévia para mim</flux:button>
                    @unless($isAutomation)
                        <flux:button
                            type="button"
                            variant="primary"
                            wire:click="send"
                            wire:confirm="Enviar agora para os clientes deste público? Não dá para desfazer."
                            wire:loading.attr="disabled"
                            wire:target="send"
                        >Enviar campanha</flux:button>
                    @endunless
                </div>
            @endif
        </div>
    </form>
</div>
