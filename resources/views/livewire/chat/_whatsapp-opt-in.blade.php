@if ($this->whatsappAvailable)
    <label class="flex items-start gap-2.5 cursor-pointer">
        <input wire:model="whatsappOptIn" type="checkbox" class="mt-0.5 w-4 h-4 rounded border-gray-300 shrink-0" />
        <span class="text-xs text-gray-600 leading-snug">
            Quero receber atualizações do meu pedido pelo WhatsApp
            <span class="block text-gray-400">Você pode parar a qualquer momento respondendo PARAR.</span>
        </span>
    </label>
@endif 
