{{--
    Resumo do que a empresa aceita ao contratar, com a versão integral de cada documento.
    O texto completo e vigente mora no site (config/legal.php); aqui só o essencial, sem
    contradizer o site. Usado no cadastro e no painel de Assinatura.
--}}
@php
    $docs = config('legal.documents');
    $plan = config('plans.veddi');
    $money = fn ($value) => 'R$'.number_format((float) $value, 0, ',', '.');
@endphp

<div class="space-y-4 text-sm text-zinc-700 dark:text-neutral-300">
    <p>Resumo do que você contrata. O texto completo de cada documento abre em outra aba e vale em caso de diferença.</p>

    <ul class="list-disc space-y-2 pl-5">
        <li><strong>Plano VEDDI:</strong> {{ $money($plan['monthly_price']) }} por mês com 1 filial e pedidos ilimitados, sem taxa da Veddi por pedido. Cada filial ativa a mais custa {{ $money($plan['extra_branch_price']) }} por mês. Taxa de ativação única de {{ $money($plan['setup_fee']) }}, cobrada junto com a primeira mensalidade.</li>
        <li><strong>Teste grátis:</strong> {{ config('plans.trial_days') }} dias da conta, sem cartão. Módulos opcionais são contratados por filial, na mesma fatura, e o valor da próxima fatura aparece antes de você confirmar. Há ainda {{ config('plans.module_trial_days') }} dias de teste grátis por módulo elegível, que expiram sem cobrança se você não contratar.</li>
        <li><strong>Cancelamento:</strong> a qualquer momento, em Assinatura. O acesso segue até o fim do período pago. Dentro de 7 dias da contratação você também pode desistir e receber de volta o que pagou (direito de arrependimento).</li>
        <li><strong>Pagamentos e dados do cartão:</strong> os dados do cartão vão direto à operadora de pagamentos e não ficam nos nossos servidores. Tarifas de PIX e cartão dos pedidos dos seus clientes são à parte.</li>
        <li><strong>Seus clientes:</strong> você decide como usar os dados dos seus clientes; a Veddi os trata em seu nome, para operar a plataforma.</li>
        <li><strong>Mudanças nos documentos:</strong> avisamos com 15 dias de antecedência quando a mudança for relevante.</li>
    </ul>

    <div>
        <p class="mb-1 font-semibold text-zinc-900 dark:text-neutral-100">Documentos completos</p>
        <ul class="space-y-1">
            @foreach ($docs as $doc)
                <li>
                    <a href="{{ $doc['url'] }}" target="_blank" rel="noopener" class="font-medium text-[#7A00A3] hover:underline dark:text-purple-300">{{ $doc['title'] }}</a>
                    <span class="text-xs text-zinc-500">({{ $doc['kind'] === 'contract' ? 'aceite' : 'ciência' }}, versão {{ $doc['version'] }})</span>
                </li>
            @endforeach
        </ul>
    </div>
</div>
