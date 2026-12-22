{{-- Pagamentos por filial, mesas, taxas, pausas e maquininha. --}}
<x-docs.section id="funcionamento" title="Pagamentos, mesas e pausas" icon="adjustments-horizontal"
    subtitle="Configurações de cada filial, no botão Configurar da lista de filiais">
    <div class="info-box">
        <p class="sub-title">Formas de pagamento da filial</p>
        <p class="text-sm text-zinc-600 mb-2">Escolha o que aceitar em cada modalidade. Cada modalidade precisa de ao menos uma forma.</p>
        <ul class="list">
            <li><strong>Chat (entrega e retirada):</strong> {{ implode(', ', \App\Support\BranchPaymentMethods::LABELS['chat']) }}</li>
            <li><strong>PDV (entrega, retirada, balcão, mesas e comandas):</strong> {{ implode(', ', \App\Support\BranchPaymentMethods::LABELS['pdv']) }}</li>
            <li>Consumo de funcionário só existe no balcão, vem desligado, não conta como venda e não emite nota</li>
        </ul>
    </div>
    <div class="grid sm:grid-cols-2 gap-3">
        <div class="info-box">
            <p class="sub-title">Mesas e comandas</p>
            <ul class="list">
                <li>Informe a quantidade de mesas a criar (de 1 a 200)</li>
                <li>As mesas aparecem no PDV, no modo Mesa/Comanda</li>
            </ul>
        </div>
        <div class="info-box">
            <p class="sub-title">Taxa de serviço e gorjetas (e couvert)</p>
            <ul class="list">
                <li>Tudo fica centralizado em <strong>PDV › Taxa de serviço e gorjetas</strong> (também acessível em <strong>Filiais › Configurar</strong>)</li>
                <li>Ligue a taxa de serviço e o couvert artístico separadamente, escolhendo percentual ou valor fixo</li>
                <li>Na mesma tela, defina o rateio da taxa de serviço entre a equipe (couvert artístico não entra no rateio)</li>
            </ul>
        </div>
    </div>
    <div class="info-box">
        <p class="sub-title">Pausas e feriados (fechar a loja)</p>
        <ul class="list">
            <li>Informe data de início e de término; horários e motivo são opcionais</li>
            <li>Marque <strong>Repetir todo ano nesta mesma data</strong> para feriados fixos</li>
            <li>Se a filial estiver ligada a iFood, 99Food ou Keeta, você pode fechar também a loja na plataforma</li>
            <li>Durante a pausa, a filial aparece fechada para o cliente</li>
        </ul>
    </div>
    <x-docs.media file="funcionamento.png" alt="Formas de pagamento da filial" />
</x-docs.section>

<x-docs.section id="maquininha" title="Maquininha integrada" icon="device-phone-mobile"
    subtitle="O PDV e o totem enviam cobranças de cartão e Pix direto para a maquininha" path="Filiais › Configurar › Maquininhas">
    <div class="info-box">
        <p class="sub-title">Antes de começar</p>
        <ul class="list">
            <li>Módulo PDV ativo na filial</li>
            <li>R$ {{ number_format(\App\Services\Company\AddonModulePricing::terminalPrice(), 2, ',', '.') }}/mês por maquininha vinculada, na mesma fatura do plano. Ao vincular, o proporcional até o próximo vencimento é cobrado no cartão salvo. Inativar tira da fatura a partir do vencimento seguinte, sem estorno</li>
            <li>Uma Smart POS com o aplicativo <strong>ConnectTEF</strong></li>
            <li>Cartão ou Pix habilitado nas formas de pagamento da filial</li>
            <li>CPF ou CNPJ cadastrado: se a empresa ainda não tiver documento, informe o <strong>CPF/CNPJ da filial</strong> diretamente nesta tela</li>
        </ul>
    </div>
    <div class="grid sm:grid-cols-2 gap-3">
        <div class="info-box">
            <p class="sub-title">Como vincular</p>
            <ul class="list">
                <li>Dê um nome para identificar a máquina no PDV</li>
                <li>Abra o ConnectTEF na Smart POS. Se pedir código de ativação, use o que aparece na tela (ou fale com o suporte)</li>
                <li>Leia o QR de vínculo com o aplicativo e aguarde: a tela atualiza sozinha</li>
                <li>Use <strong>Testar impressão</strong> para validar o comprovante na Smart POS</li>
                <li>Com a maquininha <strong>Ativa</strong>, abra o PDV da filial e escolha Cartão ou Pix para enviar a cobrança (sem parcelamento)</li>
            </ul>
        </div>
        <div class="info-box">
            <p class="sub-title">Totem, PDV e troca de filial</p>
            <ul class="list">
                <li><strong>Uso compartilhado:</strong> uma maquininha vinculada a um totem também pode ser usada no PDV da mesma filial — uma cobrança por vez. Se estiver ocupada, o outro canal avisa e não envia</li>
                <li><strong>Liberar do totem:</strong> remove o vínculo com o totem mantendo a maquininha ativa no PDV da filial</li>
                <li><strong>Mover para filial:</strong> transfere a maquininha para outra unidade (libera automaticamente de qualquer totem). Só é permitido sem cobrança em andamento</li>
            </ul>
        </div>
    </div>
    <div class="info-box">
        <p class="sub-title">Conciliação de cobranças <span class="font-mono text-purple-700 text-xs font-normal">/admin/pdv/conciliacao-maquininha</span></p>
        <p class="text-sm text-zinc-600 mb-2">Quando há pendências, o menu <strong>Financeiro › Conciliar maquininha</strong> mostra um contador em destaque. A tela resolve quatro situações:</p>
        <ul class="list">
            <li><strong>Sem retorno:</strong> confira na maquininha e informe o NSU do comprovante para confirmar, ou descarte se nada foi cobrado</li>
            <li><strong>Valor aprovado diferente do cobrado:</strong> o pedido fica segurado antes da produção até acertar a diferença e liberar, ou cancelar após devolver o valor</li>
            <li><strong>Pagamento dividido incompleto:</strong> uma parte aprovou na máquina e faltou registrar o restante (dinheiro, Pix ou cartão manual)</li>
            <li><strong>Aprovadas depois do cancelamento:</strong> cobranças que a máquina aprovou após canceladas no PDV/totem — estorne ou acerte com o cliente e marque como resolvida</li>
        </ul>
    </div>
    <div class="info-box-amber space-y-1.5">
        <p class="text-xs text-amber-700"><strong>Cobrança sem confirmação:</strong> não cobre o cliente de novo antes de conferir na maquininha. Em algumas credenciadoras é necessário cancelar diretamente na máquina; após 20 segundos sem resposta, o PDV libera a opção para conferência do caixa.</p>
        <p class="text-xs text-amber-700"><strong>Cancelar venda paga na maquininha:</strong> o sistema envia o estorno e o pedido só é cancelado quando a máquina confirmar. Se ela não confirmar, confira na maquininha (comprovante de estorno ou histórico de vendas) antes de tentar de novo.</p>
        <p class="text-xs text-amber-700"><strong>Totem preso em "Cancele também na maquininha":</strong> toque em <strong>Sou atendente</strong>, confira que nada foi cobrado e digite o PIN do totem.</p>
    </div>
    <x-docs.media file="maquininha.png" alt="Tela de maquininhas da filial" />
</x-docs.section>
