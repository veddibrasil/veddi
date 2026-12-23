{{-- Totem e marketplaces. --}}
<x-docs.section id="totem" title="Totem de autoatendimento" icon="computer-desktop"
    subtitle="O cliente pede e paga sozinho e recebe uma senha de retirada" path="/admin/kiosks">
    <div class="info-box">
        <p class="text-sm text-zinc-600">Módulo pago (R$ {{ number_format(\App\Services\Company\AddonModulePricing::price('kiosk'), 2, ',', '.') }}/mês). Cada totem fica preso a uma filial e o pedido só vai para a cozinha <strong>depois de pago</strong>. Somente o administrador da empresa configura.</p>
    </div>
    <div class="info-box">
        <p class="sub-title">Como colocar para funcionar</p>
        <div class="space-y-2 mt-1">
            @foreach ([
                'Ative o Módulo Totem em Assinatura (cartão no totem exige também o módulo PDV)',
                'Em Produtos, marque "Disponível no Totem" em cada item (vem desligado) e, se quiser, "Sugerir no Totem antes de finalizar"',
                'Em Totens, cadastre nome, filial e formas de pagamento: pagar no caixa, Pix ou cartão na maquininha do totem',
                'Defina o PIN do menu administrativo, as mensagens e a aparência',
                'No aparelho, abra o endereço do totem (/totem/app), instale o app (PWA) e abra o app instalado em tela cheia',
                'Gere o código de pareamento e digite no aparelho (vale 15 minutos, uso único)',
                'Faça um pedido de teste e confira a impressão na cozinha',
            ] as $step)
                <div class="flex gap-3 items-start">
                    <span class="step-num">{{ $loop->iteration }}</span>
                    <p class="text-sm text-zinc-600">{{ $step }}</p>
                </div>
            @endforeach
        </div>
    </div>
    <div class="grid sm:grid-cols-2 gap-3">
        <div class="info-box">
            <p class="sub-title">Requisitos</p>
            <ul class="list">
                <li>Com maquininha no totem, o cliente paga o Pix nela. Sem maquininha conectada, o QR aparece na tela, o que exige o telefone da filial e o CPF do cliente</li>
                <li>Cada maquininha atende um único totem e também pode ser usada no PDV, uma cobrança por vez</li>
                <li>Para a via da cozinha, uma estação com o Veddi aberto e o QZ Tray</li>
            </ul>
        </div>
        <div class="info-box">
            <p class="sub-title">No dia a dia</p>
            <ul class="list">
                <li><strong>Pagar no caixa:</strong> o cliente leva a senha e o pagamento é recebido no PDV, em Comandas</li>
                <li><strong>Cancelar pagamento na máquina:</strong> enquanto aguarda aprovação no cartão ou Pix na maquininha, o cancelamento é feito na própria máquina (ou o cliente escolhe outra forma)</li>
                <li><strong>Impressão:</strong> na maquininha ou numa térmica ligada ao totem, sai sozinho um cupom com a senha, os opcionais e o recibo (também exibidos na cozinha); a nota fiscal sai separada, quando o cliente pedir ou automaticamente, conforme a configuração do totem</li>
                <li><strong>Painel de senhas (TV):</strong> abra o link exclusivo da filial (<code class="font-mono text-purple-700 text-xs">/painel-senhas/{token}</code>) na TV e instale como app (PWA) separado do totem</li>
                <li><strong>Sair do totem:</strong> toque longo no logo e digite o PIN</li>
                <li>O painel mostra se cada aparelho está ligado e em tela cheia</li>
            </ul>
        </div>
    </div>
    <x-docs.media file="totem.mp4" alt="Vídeo de um pedido no totem" />
    <x-docs.media file="totem.png" alt="Cadastro de totens no painel" />
</x-docs.section>

<x-docs.section id="integracoes" title="iFood, 99Food e Keeta" icon="link"
    subtitle="Pedidos dos marketplaces no mesmo painel" path="/admin/integrations">
    <div class="info-box">
        <ul class="list">
            <li>Disponível para planos pagos ou empresas com algum módulo ativo. 99Food e Keeta estão em liberação gradual: se não aparecerem, fale com o suporte</li>
            <li>A ligação é <strong>por filial</strong>, e só o administrador da empresa conecta</li>
            <li>A tela de Integrações mostra o estado de cada uma: Conectado, Não conectado ou Precisa de atenção</li>
        </ul>
    </div>
    <div class="grid sm:grid-cols-3 gap-3">
        <div class="info-box">
            <p class="sub-title">iFood</p>
            <ul class="list">
                <li>Escolha a filial e autorize o Veddi no portal do iFood</li>
                <li>Cole o código de autorização e escolha a loja correspondente</li>
                <li>Abas: Loja, Pausas, Horários, Cardápio e Diagnóstico</li>
            </ul>
        </div>
        <div class="info-box">
            <p class="sub-title">99Food</p>
            <ul class="list">
                <li>Escolha a filial, informe o ID da sua loja e confirme o nome antes de ligar</li>
                <li>Revise horários, cardápio e status da loja</li>
            </ul>
        </div>
        <div class="info-box">
            <p class="sub-title">Keeta</p>
            <ul class="list">
                <li>Escolha a filial e clique em Conectar Keeta</li>
                <li>Autorize na página da Keeta, volte e escolha a loja</li>
            </ul>
        </div>
    </div>
    <div class="info-box">
        <p class="sub-title">Como os pedidos se comportam</p>
        <ul class="list">
            <li>Aceite e avance as etapas pelo Veddi: a plataforma é avisada antes de o status mudar aqui</li>
            <li>Itens, valores e endereço pertencem à plataforma e não podem ser editados no Veddi</li>
            <li>Cancelamento pede um motivo da lista da própria plataforma</li>
            <li>Marque em cada produto em quais plataformas ele é vendido</li>
        </ul>
    </div>
    <x-docs.media file="integracoes.png" alt="Tela de integrações" />
    <div class="info-box">
        <p class="sub-title">API de pedidos para WhatsApp</p>
        <p class="text-sm text-zinc-600">Para integrar um atendimento externo, abra Loja › Integrações e procure API de pedidos (WhatsApp). A opção depende da liberação para a empresa. Gere a chave e mantenha-a no servidor da integração. Consulte a <a href="{{ route('docs.api') }}" class="underline text-purple-700">referência da API</a> para consultar o cardápio, cotar a entrega, validar cupons e criar e acompanhar pedidos. Cartão online não está disponível nesse canal.</p>
    </div>
</x-docs.section>
