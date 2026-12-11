<x-layouts::docs title="API de pedidos (WhatsApp)">
    @php
        $base = url('/api/v1');
        $mcp = url('/mcp/v1');
        $errors = \App\Services\ExternalApi\ApiMeta::ERROR_CODES;
        $events = \App\Services\ExternalApi\WebhookDispatcher::EVENTS;
        $nav = [
            'comecando' => 'Começando',
            'fluxo' => 'Fluxo do atendimento',
            'loja' => 'Loja e filiais',
            'cardapio' => 'Cardápio e opções',
            'cupons' => 'Cupons',
            'cliente' => 'Cliente',
            'cotacao' => 'Cotação',
            'pedido' => 'Criar pedido',
            'pagamento' => 'Pagamento, troco e Pix',
            'acompanhar' => 'Acompanhar e cancelar',
            'webhooks' => 'Webhooks',
            'erros' => 'Erros',
            'mcp' => 'MCP (agentes de IA)',
            'versao' => 'Versão',
        ];
        $endpoints = [
            'Loja' => [
                ['GET', '/company', 'Empresa, agendamento e filiais aptas'],
                ['GET', '/branches', 'Filiais aptas a receber pedidos'],
                ['GET', '/branches/{branch}', 'Filial completa'],
                ['GET', '/branches/{branch}/status', 'Aberta agora, pausa, próxima abertura'],
                ['GET', '/branches/{branch}/hours', 'Horário por dia e janelas de agendamento'],
                ['GET', '/branches/{branch}/pauses', 'Pausa ativa e próximas'],
                ['GET', '/branches/{branch}/schedule-slots?date=', 'Horários agendáveis num dia'],
                ['GET', '/branches/{branch}/delivery', 'Regras de entrega'],
                ['POST', '/branches/{branch}/delivery/fee', 'Taxa para um endereço'],
                ['GET', '/branches/{branch}/payment-methods?order_type=', 'Formas aceitas por modalidade'],
            ],
            'Cardápio' => [
                ['GET', '/branches/{branch}/catalog', 'Cardápio completo vendável (ETag)'],
                ['GET', '/branches/{branch}/catalog?q=', 'Busca por nome'],
                ['GET', '/categories?branch_id=', 'Categorias'],
                ['GET', '/categories/{category}?branch_id=', 'Categoria com produtos'],
                ['GET', '/products?branch_id=&category_id=&q=&available=', 'Produtos paginados com disponibilidade'],
                ['GET', '/products/{product}?branch_id=', 'Produto com grupos de opção'],
                ['GET', '/products/{product}/availability', 'Disponibilidade por filial'],
                ['GET', '/products/{product}/option-groups', 'Grupos e opções'],
            ],
            'Cupons e cliente' => [
                ['GET', '/coupons', 'Cupons vigentes'],
                ['GET', '/coupons/{code}', 'Um cupom'],
                ['POST', '/coupons/validate', 'Valida no carrinho e calcula o desconto'],
                ['GET', '/customers?phone=', 'Dados para pré-preencher'],
                ['GET', '/customers/{phone}/orders', 'Últimos pedidos do telefone'],
            ],
            'Pedidos' => [
                ['POST', '/branches/{branch}/quote', 'Cotação (não cria pedido)'],
                ['POST', '/orders', 'Cria o pedido (Idempotency-Key)'],
                ['GET', '/orders?status=&updated_since=&external_id=&phone=', 'Lista para conciliação'],
                ['GET', '/orders/{order}', 'Pedido completo'],
                ['POST', '/orders/{order}/cancel', 'Cancela antes do aceite'],
                ['POST', '/orders/{order}/pix', 'Gera Pix novo'],
                ['GET', '/meta', 'Status, formas, erros e eventos'],
            ],
        ];
    @endphp

<header class="sticky top-0 z-40 bg-white border-b border-zinc-200 shadow-sm">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-14 flex items-center gap-4">
        <x-app-logo href="{{ route('docs') }}" class="shrink-0" />
        <span class="text-zinc-300 hidden sm:block" aria-hidden="true">|</span>
        <span class="text-sm font-semibold text-zinc-600">API de pedidos</span>
        <a href="{{ $base }}/openapi.yaml" class="ml-auto text-sm font-medium text-purple-700 hover:underline">OpenAPI (YAML)</a>
    </div>
</header>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 lg:flex lg:gap-8">
    <aside class="hidden lg:block shrink-0 w-56">
        <nav aria-label="Menu da documentação da API" class="sticky top-20 space-y-0.5 max-h-[calc(100vh-6rem)] overflow-y-auto pr-1">
            @foreach ($nav as $anchor => $label)
                <a href="#{{ $anchor }}" class="nav-link">{{ $label }}</a>
            @endforeach
        </nav>
    </aside>

    <main class="flex-1 space-y-10 min-w-0 text-sm text-zinc-700 leading-relaxed">
        <div class="rounded-2xl border border-zinc-200 bg-white p-5 sm:p-6 shadow-sm space-y-2">
            <h1 class="text-2xl sm:text-3xl font-bold text-zinc-900 tracking-tight">API de pedidos para atendimento por WhatsApp</h1>
            <p class="text-zinc-600">Para sistemas de atendimento (bots e plataformas de WhatsApp) que vendem pelos restaurantes da VEDDI: leia a loja e o cardápio, cote o carrinho, crie o pedido e acompanhe cada etapa. O pedido chega no painel da loja com o mesmo aceite, alarme e impressão dos pedidos do chat.</p>
        </div>

        <section id="comecando" class="scroll-mt-20 section-card space-y-4">
            <h2 class="text-xl font-bold text-zinc-900">Começando</h2>
            <ol class="space-y-2">
                <li class="flex gap-3"><span class="step-num">1</span><span>O restaurante entra em <strong>Painel → Integrações → API de pedidos (WhatsApp)</strong>, gera a chave e envia para você. A chave começa com <code>vdk_</code> e aparece uma vez só.</span></li>
                <li class="flex gap-3"><span class="step-num">2</span><span>Envie a chave em todas as chamadas: <code>Authorization: Bearer vdk_...</code>. A chave define a empresa; a filial vai em cada chamada.</span></li>
                <li class="flex gap-3"><span class="step-num">3</span><span>Na mesma tela, o restaurante cadastra a URL do seu webhook e recebe o segredo de assinatura.</span></li>
            </ol>
            <div class="grid sm:grid-cols-2 gap-4">
                <div class="info-box"><p class="sub-title">Endereço base</p><code class="break-all">{{ $base }}</code></div>
                <div class="info-box"><p class="sub-title">Limites</p><p>120 requisições/min por chave. Criar, cancelar e Pix: 30/min. Acima disso: 429 <code>rate_limited</code> com <code>Retry-After</code>.</p></div>
                <div class="info-box"><p class="sub-title">Formato</p><p>Sucesso em <code>{"data": ...}</code>; listas paginadas trazem <code>meta</code>. Valores em reais, datas ISO 8601 no fuso <code>America/Sao_Paulo</code>.</p></div>
                <div class="info-box"><p class="sub-title">Especificação</p><p>Importe <a class="text-purple-700 underline" href="{{ $base }}/openapi.yaml">openapi.yaml</a> no Postman, Insomnia ou gerador de cliente.</p></div>
            </div>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>curl {{ $base }}/branches \
  -H "Authorization: Bearer vdk_SUA_CHAVE" \
  -H "Accept: application/json"</code></pre>
        </section>

        <section id="fluxo" class="scroll-mt-20 section-card space-y-4">
            <h2 class="text-xl font-bold text-zinc-900">Fluxo recomendado do atendimento</h2>
            <ol class="space-y-2">
                <li class="flex gap-3"><span class="step-num">1</span><span><strong>Loja aberta?</strong> <code>GET /branches/{branch}/status</code>: use <code>can_order_now</code>. Fechada: ofereça agendamento se <code>can_schedule</code>, ou informe <code>next_opening_at</code>.</span></li>
                <li class="flex gap-3"><span class="step-num">2</span><span><strong>Cardápio</strong>: <code>GET /branches/{branch}/catalog</code> (guarde e reenvie o <code>ETag</code>; 304 = nada mudou). Só traz o que dá para vender agora.</span></li>
                <li class="flex gap-3"><span class="step-num">3</span><span><strong>Montar cada item</strong> com as opções dos grupos (veja <a class="text-purple-700 underline" href="#cardapio">regras de opção</a>).</span></li>
                <li class="flex gap-3"><span class="step-num">4</span><span><strong>Endereço e modalidade</strong>: para entrega, envie latitude/longitude quando o cliente compartilhar a localização.</span></li>
                <li class="flex gap-3"><span class="step-num">5</span><span><strong>Cotação</strong>: <code>POST /branches/{branch}/quote</code>. Mostre itens e o <code>total</code> ao cliente. Se <code>valid=false</code>, explique <code>errors[].message</code>.</span></li>
                <li class="flex gap-3"><span class="step-num">6</span><span><strong>Confirmação</strong> do cliente com o resumo e a forma de pagamento.</span></li>
                <li class="flex gap-3"><span class="step-num">7</span><span><strong>Pedido</strong>: <code>POST /orders</code> com <code>Idempotency-Key</code> e <code>expected_total</code> = total da cotação.</span></li>
                <li class="flex gap-3"><span class="step-num">8</span><span><strong>Acompanhar</strong> pelos webhooks (ou <code>GET /orders/{order}</code>) e avisar o cliente a cada etapa.</span></li>
            </ol>
            <div class="info-box-amber">Nunca informe preço, taxa ou desconto que não veio da cotação. O valor de qualquer campo de preço enviado por você é ignorado.</div>
        </section>

        <section id="loja" class="scroll-mt-20 section-card space-y-4">
            <h2 class="text-xl font-bold text-zinc-900">Referência</h2>
            @foreach ($endpoints as $group => $rows)
                <div>
                    <p class="sub-title">{{ $group }}</p>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left">
                            <tbody class="divide-y divide-zinc-100">
                                @foreach ($rows as [$method, $path, $what])
                                    <tr>
                                        <td class="py-1.5 pr-3 w-14"><span class="badge {{ $method === 'GET' ? 'bg-green-100 text-green-800' : 'bg-purple-100 text-purple-800' }}">{{ $method }}</span></td>
                                        <td class="py-1.5 pr-3 font-mono text-xs whitespace-nowrap">{{ $path }}</td>
                                        <td class="py-1.5 text-zinc-600">{{ $what }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
            <p>Filial, produto, categoria e pedido de outra empresa respondem 404. A filial precisa estar ativa e com os dados da loja completos.</p>
        </section>

        <section id="cardapio" class="scroll-mt-20 section-card space-y-4">
            <h2 class="text-xl font-bold text-zinc-900">Cardápio e regras de opção</h2>
            <ul class="list">
                <li><code>effective_price</code> é o preço que vale agora (já com promoção); <code>price</code> é o cheio.</li>
                <li><code>availability.sellable=false</code> em <code>/products</code>: pausado (<code>paused</code>), sem insumo (<code>supply_blocked</code>) ou sem estoque (<code>quantity=0</code>). O <code>catalog</code> já tira esses itens.</li>
                <li>Cada grupo de opção: o cliente escolhe entre <code>min</code> e <code>max</code> unidades (soma das quantidades). <code>required=true</code> = precisa escolher.</li>
                <li><code>fixed=true</code>: itens inclusos, sem escolha e sem custo. Não envie; a VEDDI preenche.</li>
                <li><code>is_variant_price=true</code> (primeiro grupo de produto com variação, ex. tamanho): o preço da opção substitui o do produto.</li>
                <li>Opção com <code>available=false</code> está pausada: não ofereça.</li>
            </ul>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>"items": [
  { "product_id": 12, "quantity": 2, "notes": "sem cebola",
    "options": [ { "group_id": 4, "option_id": 31, "quantity": 1 } ] }
]</code></pre>
        </section>

        <section id="cupons" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Cupons</h2>
            <p><code>GET /coupons</code> lista os vigentes; <code>POST /coupons/validate</code> recebe o mesmo corpo da cotação com <code>code</code> e devolve se vale e o desconto, com o motivo quando não vale (mínimo, forma de pagamento, limite por cliente, escopo). Envie o telefone do cliente para conferir o limite por cliente.</p>
            <div class="info-box-amber">Não ofereça cupom que o cliente não citou: a lista inclui cupons de uso restrito da loja.</div>
        </section>

        <section id="cliente" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Cliente</h2>
            <p><code>GET /customers?phone=44999990000</code> devolve nome e último endereço para confirmar com o cliente. O CPF nunca volta; só <code>has_tax_id</code>. O cliente é gravado ao criar o pedido; não há endpoint de cadastro.</p>
            <p>Telefone: DDD + número, com ou sem 55.</p>
        </section>

        <section id="cotacao" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Cotação</h2>
            <p>Mesmas checagens da criação: loja aberta, pausa, agendamento, itens, opções, estoque, entrega (área, mínimo), cupom, forma de pagamento e troco. Problemas de regra voltam com status 200, <code>valid=false</code> e <code>errors[]</code> (com <code>item_index</code> quando é de um item).</p>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>curl -X POST {{ $base }}/branches/3/quote \
  -H "Authorization: Bearer vdk_SUA_CHAVE" -H "Content-Type: application/json" \
  -d '{"order_type":"delivery",
       "address":{"cep":"87000000","street":"Rua das Flores","number":"10","neighborhood":"Centro","city":"Maringá","state":"PR"},
       "items":[{"product_id":12,"quantity":2}],
       "payment":{"method":"cash"}}'</code></pre>
        </section>

        <section id="pedido" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Criar pedido</h2>
            <ul class="list">
                <li>Header <code>Idempotency-Key</code> obrigatório (8–100 caracteres). Mesma chave = mesmo pedido, sem duplicar (200 + <code>Idempotent-Replayed: true</code>). Use uma por pedido, ex. <code>conversa-8812-1</code>.</li>
                <li><code>expected_total</code> = total mostrado ao cliente. Se o preço mudou: 409 <code>price_changed</code> com a cotação nova em <code>error.details.quote</code>; confirme de novo com o cliente.</li>
                <li><code>external_id</code>: seu id (conversa, ticket). Volta no pedido e no webhook.</li>
                <li>O pedido entra <strong>aguardando aceite</strong> da loja (<code>awaiting_acceptance=true</code>). Se a loja não aceitar no prazo, ele é cancelado e você recebe <code>order.cancelled</code>.</li>
            </ul>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>curl -X POST {{ $base }}/orders \
  -H "Authorization: Bearer vdk_SUA_CHAVE" -H "Content-Type: application/json" \
  -H "Idempotency-Key: conversa-8812-1" \
  -d '{"branch_id":3,"external_id":"conversa-8812","order_type":"pickup",
       "customer":{"name":"Ana","phone":"44999990000"},
       "items":[{"product_id":12,"quantity":2}],
       "payment":{"method":"cash","change_for":100},
       "expected_total":59.80}'</code></pre>
        </section>

        <section id="pagamento" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Pagamento, troco e Pix</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="text-zinc-500"><tr><th class="py-1.5 pr-3">Código</th><th class="py-1.5">Como funciona</th></tr></thead>
                    <tbody class="divide-y divide-zinc-100">
                        <tr><td class="py-1.5 pr-3 font-mono">cash</td><td>Dinheiro na entrega/retirada. <code>change_for</code> = valor para o troco (≥ total).</td></tr>
                        <tr><td class="py-1.5 pr-3 font-mono">card_on_receipt</td><td>Maquininha na entrega/retirada.</td></tr>
                        <tr><td class="py-1.5 pr-3 font-mono">pix_on_receipt</td><td>Pix direto para a loja na entrega/retirada.</td></tr>
                        <tr><td class="py-1.5 pr-3 font-mono">pix_online</td><td>Pago antes, pela VEDDI. Exige <code>customer.tax_id</code> (CPF). A resposta traz <code>payment.pix.copy_paste</code> e <code>qr_code</code> (PNG em base64). Pago: <code>order.paid</code>. Venceu: <code>order.payment_expired</code>; gere outro com <code>POST /orders/{order}/pix</code>.</td></tr>
                    </tbody>
                </table>
            </div>
            <p>As formas aceitas variam por filial e modalidade: confira em <code>/branches/{branch}/payment-methods</code>. Cartão online não está disponível pela API.</p>
            <p><strong>Agendamento:</strong> envie <code>scheduled_at</code> com um horário de <code>/schedule-slots</code>. Sem <code>scheduled_at</code>, o pedido é para agora.</p>
        </section>

        <section id="acompanhar" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Acompanhar e cancelar</h2>
            <p>Etapas: <code>awaiting_payment</code>/<code>pending</code> (aguardando aceite ou Pix) → <code>preparing</code> → <code>ready</code> → <code>out_for_delivery</code> → <code>delivered</code>. Agendado: <code>scheduled</code>. Finais: <code>delivered</code>, <code>cancelled</code>, <code>refunded</code>. Rótulos em <code>GET /meta</code>.</p>
            <p><code>POST /orders/{order}/cancel</code> só antes do aceite da loja; depois, 409 <code>order_not_cancellable</code> (o cliente fala com a loja). Pix já pago é estornado automaticamente.</p>
            <p>Sem webhook, consulte <code>GET /orders?updated_since=...</code> a cada 30–60 s.</p>
        </section>

        <section id="webhooks" class="scroll-mt-20 section-card space-y-4">
            <h2 class="text-xl font-bold text-zinc-900">Webhooks</h2>
            <p>POST JSON para a URL cadastrada no painel. Responda 2xx em até 10 s e processe depois. Sem 2xx (ou 408/429/5xx), reenviamos até 8 vezes em ~2 h (30 s, 2 min, 5 min, 15 min, 30 min, 1 h). Outros 4xx não são reenviados. O mesmo envio mantém o <code>X-Veddi-Delivery</code>: use para descartar repetidos.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <tbody class="divide-y divide-zinc-100">
                        @foreach ($events as $event => $description)
                            <tr><td class="py-1.5 pr-3 font-mono whitespace-nowrap">{{ $event }}</td><td>{{ $description }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p>Eventos de pedido trazem <code>data.order</code> no mesmo formato de <code>GET /orders/{order}</code>. Eventos da loja são agrupados em janelas de 60 s e trazem <code>branch_id</code>: busque de novo o que mudou.</p>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>{ "id": "6f1c…", "event": "order.accepted", "api_version": "v1", "company_id": 5,
  "created_at": "2026-12-10T19:42:10-03:00",
  "data": { "order": { "id": 812, "number": "API-0042", "status": "preparing", "accepted": true, … } } }</code></pre>
            <p class="sub-title">Verificar a assinatura</p>
            <p>Headers: <code>X-Veddi-Event</code>, <code>X-Veddi-Delivery</code>, <code>X-Veddi-Timestamp</code>, <code>X-Veddi-Signature: sha256=…</code> = HMAC-SHA256 do segredo sobre <code>"{timestamp}.{corpo bruto}"</code>. Recuse timestamp com mais de 5 min.</p>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>// PHP
$body = file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_VEDDI_TIMESTAMP'];
$expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);
$ok = abs(time() - (int) $ts) <= 300 && hash_equals($expected, $_SERVER['HTTP_X_VEDDI_SIGNATURE']);</code></pre>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>// Node.js (use o corpo bruto, antes do JSON.parse)
const crypto = require('crypto');
const ts = req.headers['x-veddi-timestamp'];
const expected = 'sha256=' + crypto.createHmac('sha256', secret).update(`${ts}.${rawBody}`).digest('hex');
const sig = req.headers['x-veddi-signature'];
const ok = Math.abs(Date.now() / 1000 - Number(ts)) <= 300
  && sig.length === expected.length
  && crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(expected));</code></pre>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code># Python
import hmac, hashlib, time
ts = request.headers["X-Veddi-Timestamp"]
expected = "sha256=" + hmac.new(secret.encode(), f"{ts}.".encode() + raw_body, hashlib.sha256).hexdigest()
ok = abs(time.time() - int(ts)) <= 300 and hmac.compare_digest(expected, request.headers["X-Veddi-Signature"])</code></pre>
        </section>

        <section id="erros" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">Erros</h2>
            <p>Formato: <code>{"error": {"code": "branch_closed", "message": "...", "details": {...}}}</code>. A <code>message</code> está em português e pode ser mostrada ao cliente.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="text-zinc-500"><tr><th class="py-1.5 pr-3">HTTP</th><th class="py-1.5 pr-3">Código</th><th class="py-1.5">Quando</th></tr></thead>
                    <tbody class="divide-y divide-zinc-100">
                        @foreach ($errors as $code => [$status, $description])
                            <tr><td class="py-1.5 pr-3">{{ $status }}</td><td class="py-1.5 pr-3 font-mono whitespace-nowrap">{{ $code }}</td><td>{{ $description }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section id="mcp" class="scroll-mt-20 section-card space-y-3">
            <h2 class="text-xl font-bold text-zinc-900">MCP (agentes de IA)</h2>
            <p>Se o seu atendimento usa um modelo de linguagem, conecte o servidor MCP: as mesmas operações da API viram ferramentas (cardápio, cotação, pedido, status), com a mesma chave e as mesmas regras. Ferramentas que criam ou cancelam pedido são marcadas como destrutivas, para o cliente MCP pedir confirmação.</p>
            <pre class="bg-zinc-900 text-zinc-100 rounded-xl p-4 text-xs overflow-x-auto"><code>{
  "mcpServers": {
    "veddi": {
      "type": "http",
      "url": "{{ $mcp }}",
      "headers": { "Authorization": "Bearer vdk_SUA_CHAVE" }
    }
  }
}</code></pre>
            <p>O servidor traz o prompt <code>atendente_pedidos</code> (roteiro de atendimento com as regras) e <code>integrar_api</code> (passo a passo para o desenvolvedor).</p>
        </section>

        <section id="versao" class="scroll-mt-20 section-card space-y-2">
            <h2 class="text-xl font-bold text-zinc-900">Versão</h2>
            <p><strong>v1 · {{ \App\Services\ExternalApi\ApiMeta::VERSION }}</strong>: primeira versão. Campos novos podem ser adicionados sem aviso; ignore os que não conhecer. Mudança que quebra compatibilidade só em <code>/api/v2</code>.</p>
        </section>
    </main>
</div>
</x-layouts::docs>
