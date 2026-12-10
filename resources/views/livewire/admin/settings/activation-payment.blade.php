<div class="rounded-xl border bg-white p-6 shadow-sm space-y-4">
    <div class="space-y-1">
        <h2 class="text-lg font-bold text-neutral-800">{{ $trialDaysLeft > 0 ? 'Assine quando quiser' : 'Pague para ativar sua conta' }}</h2>
        <p class="text-sm text-neutral-600">
            @if ($trialDaysLeft > 0)
                Seu teste grátis termina em {{ $trialDaysLeft }} {{ $trialDaysLeft === 1 ? 'dia' : 'dias' }}.
            @endif
            R$ {{ number_format($total, 2, ',', '.') }} agora
            ({{ $setupFee > 0 ? 'taxa de ativação + 1º mês' : '1º mês' }}).
            Depois, R$ {{ number_format($monthly, 2, ',', '.') }}/mês no mesmo cartão.
            @unless ($trialDaysLeft > 0)
                O painel é liberado assim que o pagamento for aprovado.
            @endunless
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
