@props(['inPanel' => false])

<div class="space-y-3 text-sm leading-relaxed text-neutral-700 dark:text-neutral-300">
    <ol class="list-decimal space-y-3 pl-5 marker:font-semibold">
        <li>
            <strong>Instale no computador que vai imprimir.</strong>
            <a href="https://qz.io/download/" target="_blank" rel="noopener noreferrer"
               class="font-semibold text-amber-800 hover:underline underline-offset-2 max-sm:inline-block max-sm:py-3 dark:text-amber-300">Baixe o QZ Tray</a>
            e abra o programa. Depois de reiniciar o computador, confira se o ícone aparece perto do relógio ou na barra de menus.
        </li>
        <li>
            <strong>Confira a conexão.</strong>
            @if ($inPanel)
                Clique em <strong>Verificar novamente</strong> acima.
            @else
                Abra o painel <strong>Impressão</strong> no PDV e clique em <strong>Verificar novamente</strong>.
            @endif
            Se o QZ pedir autorização, confira se a solicitação veio do endereço da Veddi antes de permitir.
        </li>
        <li>
            <strong>Cadastre a impressora na filial.</strong>
            @if ($inPanel)
                Use <strong>Configurar impressoras da filial</strong> abaixo. Se o link não aparecer, peça o cadastro ao responsável pela filial.
            @else
                Use o formulário de cadastro ou edição desta página.
            @endif
            Escolha a estação e o tipo de conexão.
            <ul class="mt-1 list-disc space-y-1 pl-4">
                <li><strong>USB</strong> — instale o driver e selecione o nome exato da impressora neste computador.</li>
                <li><strong>Rede</strong> — informe o IP e a porta da impressora. O computador precisa conseguir acessá-la pela rede.</li>
            </ul>
            @if ($inPanel)
                <details class="mt-2" x-show="status === 'ready'">
                    <summary class="cursor-pointer font-medium">Impressoras encontradas pelo QZ Tray</summary>
                    <p x-show="!installed.length">Nenhuma impressora instalada foi encontrada.</p>
                    <ul class="mt-1 list-disc pl-4">
                        <template x-for="(name, i) in installed" :key="i">
                            <li class="break-words" x-text="name"></li>
                        </template>
                    </ul>
                </details>
            @endif
        </li>
        <li>
            <strong>Confira o papel e faça um teste.</strong>
            Selecione a largura da bobina, ative a impressora e marque a impressão automática desejada.
            Salve o cadastro e use <strong>Imprimir teste</strong>. Se a régua sair cortada ou quebrar em duas linhas, reduza as colunas.
        </li>
        <li>
            <strong>Escolha onde receber as vias.</strong>
            @if ($inPanel)
                Reabra o painel após alterar o cadastro. Marque <strong>Imprimir neste navegador</strong> nas estações desejadas e salve.
            @else
                Confira as estações em <strong>Este computador</strong> após salvar.
            @endif
            Mantenha o QZ Tray aberto junto com o PDV, as comandas do caixa ou a fila da estação.
        </li>
    </ol>

    <details class="rounded-lg border border-neutral-200 p-3 dark:border-zinc-700">
        <summary class="cursor-pointer font-semibold">O QZ pede permissão a cada impressão?</summary>
        <div class="mt-2 space-y-2 [overflow-wrap:anywhere]">
            <p>Peça ao responsável pelo computador para conferir o certificado. Se já existir um arquivo <code>override.crt</code>, confirme com o suporte antes de substituí-lo.</p>
            <ol class="list-decimal space-y-2 pl-5">
                <li>
                    <a href="{{ route('admin.pdv.qz-certificate') }}" target="_blank" rel="noopener" download="override.crt"
                       class="font-semibold text-amber-800 hover:underline underline-offset-2 max-sm:inline-block max-sm:py-3 dark:text-amber-300">Baixar certificado da Veddi</a>
                    neste computador. Use apenas o arquivo obtido neste painel.
                </li>
                <li>Encerre o QZ Tray pelo menu do ícone e copie <code>override.crt</code> para a pasta de instalação.
                    <p class="mt-1">Windows <code class="block text-xs">C:\Program Files\QZ Tray\</code></p>
                    <p class="mt-1">macOS <code class="block text-xs">/Applications/QZ Tray.app/Contents/Resources/</code></p>
                </li>
                <li>Abra o QZ Tray de novo, verifique a conexão e repita o teste. Se a permissão continuar aparecendo, procure o suporte.</li>
            </ol>
        </div>
    </details>
</div>
