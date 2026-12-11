{{-- Migração do plano antigo para o VEDDI, sem cobrar nada na hora. --}}
<section aria-labelledby="plan-migration-heading" class="space-y-4 rounded-xl border bg-white p-5 dark:border-zinc-700 dark:bg-zinc-800">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 id="plan-migration-heading" class="text-lg font-semibold text-neutral-800 dark:text-neutral-100">Migrar para o plano VEDDI</h2>
            @if ($migration === null)
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Escolha os módulos de cada filial. Nada é cobrado na hora; o valor novo vem na próxima fatura.</p>
            @endif
        </div>
        @if ($migration === null)
            <flux:button variant="primary" wire:click="openMigration" wire:loading.attr="disabled" wire:target="openMigration">Montar migração</flux:button>
        @endif
    </div>

    @if ($company->plan_migration_requested_at)
        <p class="rounded-lg border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-800 dark:border-orange-700/50 dark:bg-orange-900/20 dark:text-orange-300">
            Aguardando o cliente confirmar o cartão desde {{ $company->plan_migration_requested_at->format('d/m/Y H:i') }}. Até lá o preço atual continua.
        </p>
    @endif

    @if ($migrationError)
        <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-400">{{ $migrationError }}</p>
    @endif

    @if ($migration !== null)
        @if ($migrationTerms['path'] === 'blocked')
            <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-400">{{ $migrationTerms['blocked_reason'] }}</p>
        @else
            @php
                $pathMessage = [
                    'value_update' => 'O valor da assinatura muda a partir da próxima fatura.',
                    'replace_token' => 'A assinatura é recriada com o cartão salvo, no mesmo vencimento, sem cobrança agora.',
                    'needs_card' => 'Sem cartão salvo: o cliente será avisado para confirmar o cartão. Até lá o preço atual continua.',
                    'local_only' => 'Não há cobrança ativa a alterar: mudam só o plano e os módulos.',
                ][$migrationTerms['path']];
            @endphp
            <x-billing.plan-migration-grid :migration="$migration" :terms="$migrationTerms" allow-complimentary>
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $pathMessage }}</p>

                <flux:modal.trigger name="confirm-plan-migration">
                    <flux:button variant="primary" class="w-full" :disabled="$migration['error'] !== null">Migrar agora</flux:button>
                </flux:modal.trigger>
            </x-billing.plan-migration-grid>

            <flux:modal name="confirm-plan-migration" class="max-w-sm">
                <div class="space-y-4">
                    <flux:heading size="lg">Migrar {{ $company->name }}?</flux:heading>
                    <flux:text>
                        Nova mensalidade: <strong>R$ {{ number_format($migration['total'], 2, ',', '.') }}</strong>{{ $migrationTerms['next_due_date'] ? ', a partir de '.$migrationTerms['next_due_date'] : '' }}.
                        {{ $pathMessage }}
                    </flux:text>
                    <div class="flex justify-end gap-3">
                        <flux:modal.close>
                            <flux:button variant="ghost">Cancelar</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" wire:click="migratePlan" wire:loading.attr="disabled" wire:target="migratePlan">Confirmar migração</flux:button>
                    </div>
                </div>
            </flux:modal>
        @endif
    @endif
</section>
