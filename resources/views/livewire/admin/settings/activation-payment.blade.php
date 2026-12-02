<div class="rounded-xl border bg-white p-6 shadow-sm space-y-4">
    <div class="space-y-1">
        <h2 class="text-lg font-bold text-neutral-800">Pague para ativar sua conta</h2>
        <p class="text-sm text-neutral-600">
            R$ {{ number_format($total, 2, ',', '.') }} agora
            @if ($monthly > 0)
                (taxa de ativação + 1º mês). Depois, R$ {{ number_format($monthly, 2, ',', '.') }}/mês no mesmo cartão.
            @else
                (taxa de ativação, cobrada uma única vez).
            @endif
            O painel é liberado assim que o pagamento for aprovado.
        </p>
    </div>

    <x-onboarding.card-fields
        class="max-w-lg"
        :total="$total"
        :monthly="$monthly"
        :card-success="$cardSuccess"
        :card-error="$cardError"
        :card-processing="$cardProcessing"
    />
</div>
