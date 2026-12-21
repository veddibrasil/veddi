<div class="mx-auto max-w-xl px-4 py-8 space-y-6">
    <div class="text-center space-y-1">
        <p role="heading" aria-level="1" class="text-2xl font-bold text-zinc-900 dark:text-zinc-100">{{ $company->name }}</p>
        <p class="text-sm text-zinc-500">Reserve sua mesa ou entre na fila de espera.</p>
    </div>

    @if ($confirmationCode)
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">
            Reserva registrada! Código: <strong class="font-mono">{{ $confirmationCode }}</strong>
        </div>
    @endif

    @if ($waitlistPosition)
        <div class="rounded-xl border border-brand-200 bg-brand-50 p-4 text-sm text-brand-800">
            Você entrou na fila de espera na posição <strong class="num">#{{ $waitlistPosition }}</strong>. Avisaremos quando sua mesa estiver pronta.
        </div>
    @endif

    @if ($branches->isEmpty())
        <div class="rounded-xl border border-zinc-200 bg-white p-6 text-center text-sm text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900">
            Reservas e fila de espera não estão abertas no momento.
        </div>
    @else
        <div class="rounded-xl border border-zinc-200 bg-white p-6 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            @if ($branches->count() > 1)
                <flux:select wire:model.live="branchId" label="Unidade">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            @endif

            @if ($activeSettings?->reservations_enabled && $activeSettings?->waitlist_enabled)
                <div class="flex gap-2">
                    <flux:button size="sm" :variant="$mode === 'reservation' ? 'primary' : 'ghost'" wire:click="$set('mode', 'reservation')">Reservar mesa</flux:button>
                    <flux:button size="sm" :variant="$mode === 'waitlist' ? 'primary' : 'ghost'" wire:click="$set('mode', 'waitlist')">Fila de espera</flux:button>
                </div>
            @endif

            @if ($mode === 'reservation' && $activeSettings?->reservations_enabled)
                <form wire:submit="submitReservation" class="space-y-4">
                    <flux:input wire:model="guestName" label="Seu nome" required />
                    <flux:input wire:model="guestPhone" label="WhatsApp / Telefone" required />
                    <div class="grid gap-3 sm:grid-cols-3">
                        <flux:input wire:model="partySize" type="number" min="1" :max="$activeSettings->max_party_size" label="Pessoas" required />
                        <flux:input wire:model="reservedDate" type="date" label="Data" required />
                        <flux:input wire:model="reservedTime" type="time" label="Horário" required />
                    </div>
                    <flux:textarea wire:model="notes" label="Observações (opcional)" rows="2" />
                    <flux:button type="submit" variant="primary" class="w-full">Confirmar reserva</flux:button>
                </form>
            @elseif ($activeSettings?->waitlist_enabled)
                <form wire:submit="submitWaitlist" class="space-y-4">
                    <flux:input wire:model="guestName" label="Seu nome" required />
                    <flux:input wire:model="guestPhone" label="WhatsApp / Telefone" required />
                    <flux:input wire:model="partySize" type="number" min="1" :max="$activeSettings->max_party_size" label="Pessoas" required />
                    <flux:button type="submit" variant="primary" class="w-full">Entrar na fila de espera</flux:button>
                </form>
            @endif
        </div>
    @endif
</div>
