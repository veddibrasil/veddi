<?php

/*
|--------------------------------------------------------------------------
| Padrão de layout das telas do painel (docs/plano-padronizacao-ui.md)
|--------------------------------------------------------------------------
|
| Leitura estática das views: não sobe a aplicação nem toca em banco.
| Cada lista abaixo é a dívida que existe hoje. O teste exige igualdade:
| tela nova fora do padrão falha, e tela corrigida também falha até sair
| da lista. A lista só pode diminuir.
|
*/

/** @return array<string, string> caminho relativo a resources/views => conteúdo */
function uiViews(): array
{
    static $views = null;

    if ($views !== null) {
        return $views;
    }

    $root = dirname(__DIR__, 3).'/resources/views/';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'livewire', FilesystemIterator::SKIP_DOTS));
    $views = [];

    foreach ($files as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));

        // Comprovantes e PDFs são impressão; chat, totem e pedido pela mesa (QR) têm identidade própria.
        if (! str_ends_with($path, '.blade.php') || preg_match('#receipt|-pdf|^livewire/(chat|kiosk|onboarding|table)/#', $path)) {
            continue;
        }

        $views[$path] = file_get_contents($file->getPathname());
    }

    ksort($views);

    return $views;
}

/** @return array<string, int> */
function uiCount(Closure $counter): array
{
    return array_filter(array_map($counter, uiViews()));
}

test('o título da tela vem do x-admin.page-header, não de um h1 solto', function () {
    $found = uiCount(fn (string $html) => preg_match_all('/<h1\b/', $html));

    // Telas de operação em tela cheia (PDV) têm cabeçalho próprio de propósito.
    unset(
        $found['livewire/admin/orders/kds.blade.php'],
        $found['livewire/driver.blade.php'],
        $found['livewire/manager.blade.php'],
        $found['livewire/admin/pdv/terminal.blade.php'],
        $found['livewire/admin/pdv/tab-terminal.blade.php'],
        $found['livewire/admin/pdv/selector.blade.php'],
        $found['livewire/admin/pdv/_terminal-header.blade.php'],
        $found['livewire/public/purchase-quote-form.blade.php'], // página pública do fornecedor, sem painel
        $found['livewire/public/reservations.blade.php'], // página pública de reservas, sem painel
    );

    expect($found)->toBe([]);
});

test('toda tabela vira lista no celular com table-stack', function () {
    $found = uiCount(function (string $html) {
        preg_match_all('/<table\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/', $html, $tables);

        return count(array_filter($tables[0], fn (string $tag) => ! str_contains($tag, 'table-stack')));
    });

    // Ficam em colunas de propósito, não são listagem de registros:
    unset(
        $found['livewire/admin/reports/_heatmap.blade.php'], // matriz dia × hora, rola na horizontal
        $found['livewire/admin/team/schedules.blade.php'], // mapa de calor de demanda (dia × hora) dentro da tela de escalas
        $found['livewire/super-admin/permissions/index.blade.php'], // matriz permissão × papel, 1ª coluna fixa
        $found['livewire/admin/users/permissions.blade.php'], // 2 colunas no celular, já cabe
        $found['livewire/super-admin/permissions/user-permissions.blade.php'], // idem
        $found['livewire/admin/pdv/tab-terminal.blade.php'], // seletor de produto de 3 colunas fixas
        $found['livewire/admin/finance/dre.blade.php'], // demonstrativo de 2 colunas (conta e valor), já cabe
    );

    expect($found)->toBe([]);
});

test('a cor do status do pedido não é decidida dentro de cada tela', function () {
    $found = uiCount(fn (string $html) => preg_match_all('/\$order->status\b[^\n]*\)\s*bg-[a-z]+-\d+/', $html));

    expect($found)->toBe([]);
});

test('botão que apaga ou desconecta registro pede confirmação', function () {
    $found = uiCount(function (string $html) {
        preg_match_all('/<(?:flux:button|button|flux:menu\.item)\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/s', $html, $tags);

        return count(array_filter(
            $tags[0],
            fn (string $tag) => preg_match('/wire:click(?:\.[a-z]+)*="(?:delete|destroy|disconnect|revoke|archive|removeTabItem)\w*\(/', $tag)
                && ! preg_match('/confirm/i', $tag),
        ));
    });

    // Aviso do sino é pessoal e descartável: sem confirmação de propósito.
    unset($found['livewire/admin/notification-bell.blade.php']);

    expect($found)->toBe([]);
});

test('botão do painel usa brand, não amber nem orange (amber é reservado para avisos)', function () {
    $found = uiCount(function (string $html) {
        preg_match_all('/<(?:flux:button|button)\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/s', $html, $tags);

        return count(array_filter(
            $tags[0],
            fn (string $tag) => preg_match('/\b!?bg-(?:amber|orange)-\d+/', $tag)
                // Botão de pausa de opção em falta usa âmbar só quando está pausado (estado de aviso).
                && ! str_contains($tag, 'Reativar (disponível novamente)'),
        ));
    });

    expect($found)->toBe([]);
});
