<div>
    <flux:button wire:click="$set('open', true)" icon="sparkles">Veddi IA</flux:button>

    <flux:modal variant="flyout" wire:model.self="open" class="md:w-[32rem]">
        <div class="space-y-5">
            <div>
                <flux:heading size="xl">Veddi IA</flux:heading>
                <flux:text class="mt-1">Respostas a partir dos números do sistema, sempre com a fonte. {{ $usage }} de {{ $quota }} perguntas usadas neste mês.</flux:text>
            </div>

            @if ($branches->count() > 1)
                <flux:select wire:model.live="branch" label="Filial">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            @endif

            <div class="space-y-3" aria-live="polite">
                @forelse ($messages as $message)
                    <div wire:key="ai-message-{{ $message->id }}" @class([
                        'whitespace-pre-line rounded-xl p-3 text-sm',
                        'ml-8 bg-brand-50 text-brand-900 dark:bg-brand-900/40 dark:text-brand-100' => $message->role === 'user',
                        'border border-neutral-200 text-neutral-800 dark:border-zinc-700 dark:text-neutral-200' => $message->role !== 'user',
                    ])>{{ $message->content }}</div>
                @empty
                    <flux:text>Escolha uma sugestão ou escreva sua pergunta.</flux:text>
                @endforelse
            </div>

            <div class="flex flex-wrap gap-2">
                @foreach (\App\Livewire\Admin\Assistant::PROMPTS as $topic => $prompt)
                    @if (in_array($topic, $allowed, true))
                        <flux:button size="sm" variant="ghost" wire:click="usePrompt('{{ $topic }}')">{{ $prompt }}</flux:button>
                    @endif
                @endforeach
            </div>

            <form wire:submit="ask" class="space-y-3">
                <flux:textarea wire:model="question" label="Pergunta" rows="2" maxlength="500" />
                <flux:button variant="primary" type="submit" wire:loading.attr="disabled" wire:target="ask" :disabled="$usage >= $quota">Perguntar</flux:button>
            </form>
        </div>
    </flux:modal>
</div>
