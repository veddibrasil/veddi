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
            <p class="sub-title">Taxa de serviço e couvert</p>
            <ul class="list">
                <li>Ligue cada cobrança separadamente</li>
                <li>Escolha o tipo: percentual ou valor fixo</li>
                <li>Informe o valor</li>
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
    subtitle="O PDV envia a cobrança direto para a maquininha" path="Filiais › Configurar › Maquininhas">
    <div class="info-box">
        <p class="sub-title">Antes de começar</p>
        <ul class="list">
            <li>Módulo PDV ativo (a integração em si não tem custo extra)</li>
            <li>Uma Smart POS com o aplicativo <strong>ConnectTEF</strong></li>
            <li>Cartão habilitado nas formas de pagamento da filial</li>
        </ul>
    </div>
    <div class="info-box">
        <p class="sub-title">Como vincular</p>
        <ul class="list">
            <li>Dê um nome para identificar a máquina no PDV</li>
            <li>Abra o ConnectTEF na Smart POS. Se pedir código de ativação, use o que aparece na tela (ou fale com o suporte)</li>
            <li>Leia o QR de vínculo com o aplicativo e aguarde: a tela atualiza sozinha</li>
            <li>Com a maquininha <strong>Ativa</strong>, abra o PDV da filial e escolha Cartão para enviar a cobrança</li>
        </ul>
    </div>
    <div class="info-box-amber">
        <p class="text-xs text-amber-700"><strong>Cobrança sem confirmação:</strong> não cobre o cliente de novo antes de conferir na maquininha. Resolva em <strong>Financeiro › Conciliar maquininha</strong>.</p>
        <p class="text-xs text-amber-700"><strong>Cancelar venda paga na maquininha:</strong> o sistema envia o estorno e o pedido só é cancelado quando a máquina confirmar. Se ela não confirmar, confira na maquininha (comprovante de estorno ou histórico de vendas) antes de tentar de novo.</p>
        <p class="text-xs text-amber-700"><strong>Totem preso em "Cancele também na maquininha":</strong> toque em <strong>Sou atendente</strong>, confira que nada foi cobrado e digite o PIN do totem.</p>
    </div>
    <x-docs.media file="maquininha.png" alt="Tela de maquininhas da filial" />
</x-docs.section>
