<div class="mx-auto max-w-xl px-4 py-8 space-y-6">
    <div class="text-center space-y-1">
        <h1 class="text-2xl font-bold text-zinc-900 dark:text-zinc-100"><span class="sr-only">Reservas e fila de espera em </span>{{ $company->name }}</h1>
        <p class="text-sm text-zinc-600 dark:text-zinc-400">Reserve sua mesa ou entre na fila de espera.</p>
    </div>

    <div aria-live="polite" class="space-y-3">
        @if ($confirmationCode)
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900 space-y-1 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                <p class="font-semibold">{{ $confirmationPending ? 'Pedido de reserva enviado' : 'Reserva confirmada' }}</p>
                @if ($confirmationSummary)
                    <p>{{ $confirmationSummary }}</p>
                @endif
                <p>Código: <strong class="font-mono">{{ $confirmationCode }}</strong></p>
                <p class="text-xs">
                    {{ $confirmationPending ? 'O restaurante confirma por WhatsApp ou telefone.' : 'Guarde o código e chegue no horário combinado.' }}
                    A mesa fica guardada por alguns minutos de tolerância.
                </p>
                <button type="button" wire:click="newRequest" class="mt-1 inline-flex min-h-11 items-center text-sm font-semibold text-emerald-900 underline underline-offset-2 dark:text-emerald-200">Fazer outra reserva</button>
            </div>
        @endif

        @if ($waitlistPosition)
            <div class="rounded-xl border border-brand-200 bg-brand-50 p-4 text-sm text-brand-900 space-y-1 dark:border-brand-800 dark:bg-brand-950/40 dark:text-brand-100">
                <p>Você entrou na fila de espera na posição <strong class="num">#{{ $waitlistPosition }}</strong>.</p>
                @if ($waitlistEstimate)
                    <p class="text-xs">Previsão aproximada: {{ $waitlistEstimate }} min. Avisaremos quando sua mesa estiver pronta, fique por perto.</p>
                @else
                    <p class="text-xs">Avisaremos quando sua mesa estiver pronta, fique por perto.</p>
                @endif
                <button type="button" wire:click="newRequest" class="mt-1 inline-flex min-h-11 items-center text-sm font-semibold underline underline-offset-2">Entrar de novo para outra pessoa</button>
            </div>
        @endif
    </div>

    @if ($branches->isEmpty())
        <div class="rounded-xl border border-zinc-200 bg-white p-6 text-center text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">
            Reservas e fila de espera não estão abertas no momento.
            <a href="{{ route('chat.company', ['company' => $company->slug]) }}" class="mt-3 flex min-h-11 items-center justify-center font-semibold text-brand-700 underline underline-offset-2 dark:text-brand-300">Fazer um pedido online</a>
        </div>
    @elseif (! $confirmationCode && ! $waitlistPosition)
        <div class="rounded-xl border border-zinc-200 bg-white p-6 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            @if ($branches->count() > 1)
                <flux:select wire:model.live="branchId" label="Unidade">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            @endif
            @error('branchId') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

            @if ($activeSettings?->reservations_enabled && $activeSettings?->waitlist_enabled)
                <div class="grid grid-cols-2 gap-1 rounded-lg bg-zinc-100 p-1 dark:bg-zinc-800" role="group" aria-label="Tipo de pedido">
                    <button type="button" wire:click="$set('mode', 'reservation')" aria-pressed="{{ $mode === 'reservation' ? 'true' : 'false' }}"
                        class="min-h-11 rounded-md px-3 text-sm font-semibold transition {{ $mode === 'reservation' ? 'bg-white text-zinc-900 shadow-sm dark:bg-zinc-700 dark:text-white' : 'text-zinc-600 dark:text-zinc-300' }}">Reservar mesa</button>
                    <button type="button" wire:click="$set('mode', 'waitlist')" aria-pressed="{{ $mode === 'waitlist' ? 'true' : 'false' }}"
                        class="min-h-11 rounded-md px-3 text-sm font-semibold transition {{ $mode === 'waitlist' ? 'bg-white text-zinc-900 shadow-sm dark:bg-zinc-700 dark:text-white' : 'text-zinc-600 dark:text-zinc-300' }}">Fila de espera</button>
                </div>
            @endif

            @if ($mode === 'reservation' && $activeSettings?->reservations_enabled)
                <form wire:submit="submitReservation" class="space-y-4">
                    <flux:input wire:model="guestName" label="Seu nome" autocomplete="name" required />
                    <flux:input wire:model="guestPhone" type="tel" inputmode="tel" autocomplete="tel" label="WhatsApp / Telefone" placeholder="(44) 99999-0000" required />
                    <div class="grid gap-3 sm:grid-cols-3">
                        <flux:input wire:model="partySize" type="number" inputmode="numeric" min="1" :max="$activeSettings->max_party_size" label="Pessoas" required />
                        <flux:input wire:model="reservedDate" type="date" :min="now()->toDateString()" :max="now()->addDays($activeSettings->advance_days_limit)->toDateString()" label="Data" required />
                        <flux:input wire:model="reservedTime" type="time" step="{{ max(15, (int) $activeSettings->slot_interval_minutes) * 60 }}" label="Horário" required />
                    </div>
                    <flux:textarea wire:model="notes" label="Observações (opcional)" placeholder="Aniversário, cadeirinha, restrição alimentar..." rows="2" />
                    <flux:button type="submit" variant="primary" class="w-full min-h-11" wire:loading.attr="disabled" wire:target="submitReservation">
                        <span wire:loading.remove wire:target="submitReservation">{{ $activeSettings->auto_confirm ? 'Confirmar reserva' : 'Solicitar reserva' }}</span>
                        <span wire:loading wire:target="submitReservation">Enviando...</span>
                    </flux:button>
                    <p class="text-center text-xs text-zinc-600 dark:text-zinc-400">Até {{ $activeSettings->max_party_size }} pessoas por mesa, com até {{ $activeSettings->advance_days_limit }} dias de antecedência.</p>
                </form>
            @elseif ($activeSettings?->waitlist_enabled)
                <form wire:submit="submitWaitlist" class="space-y-4">
                    <flux:input wire:model="guestName" label="Seu nome" autocomplete="name" required />
                    <flux:input wire:model="guestPhone" type="tel" inputmode="tel" autocomplete="tel" label="WhatsApp / Telefone" placeholder="(44) 99999-0000" required />
                    <flux:input wire:model="partySize" type="number" inputmode="numeric" min="1" :max="$activeSettings->max_party_size" label="Pessoas" required />
                    <flux:button type="submit" variant="primary" class="w-full min-h-11" wire:loading.attr="disabled" wire:target="submitWaitlist">
                        <span wire:loading.remove wire:target="submitWaitlist">Entrar na fila de espera</span>
                        <span wire:loading wire:target="submitWaitlist">Entrando...</span>
                    </flux:button>
                </form>
            @endif
        </div>
    @endif
</div>
