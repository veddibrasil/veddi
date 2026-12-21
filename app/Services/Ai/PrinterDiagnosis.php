<?php

namespace App\Services\Ai;

use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\PrintLog;
use App\Services\Printing\PrintMonitor;
use Illuminate\Support\Collection;

/** Consulta o mesmo monitor da tela de impressoras. Não testa, reenvia ou descarta vias. */
final class PrinterDiagnosis
{
    public function __construct(private PrintMonitor $monitor) {}

    public function answer(Branch $branch, string $text): string
    {
        $lines = ['Loja › Filiais › Impressoras', $branch->name.' · '.now()->format('d/m H:i')];
        $rows = $this->monitor->stations($branch);
        if ($rows->isEmpty()) {
            $lines[] = 'Não há impressora ativa nesta filial. Confira se escolheu a filial certa. Em Impressoras, ative o cadastro existente ou cadastre a impressora e escolha a estação.';
            $lines[] = 'Se for USB, use o nome exato instalado no computador. Se for de rede, confira o IP e a porta. Salve e use “Imprimir teste”.';

            return implode("\n\n", $lines);
        }

        if (preg_match('/\b(geral|cozinha|bar|entrega)\b/', $text, $match)) {
            $rows = $rows->where('printer.station', $match[1]);
            if ($rows->isEmpty()) {
                return implode("\n", $lines)."\n\nNão encontrei impressora ativa na estação {$match[1]}. Confira a estação escolhida no cadastro da impressora e o destino dos itens do pedido.";
            }
        }

        $agents = $this->monitor->agents($branch)->filter->isOnline();
        $logs = PrintLog::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)->where('branch_id', $branch->id)
            ->where('created_at', '>=', now()->subDay())->latest('id')->limit(60)
            ->get(['station', 'outcome', 'created_at'])->groupBy('station');

        foreach ($rows as $row) {
            $printer = $row['printer'];
            $station = $printer->station;
            $checks = $this->checks($printer, $row, $agents, $text);
            $log = $logs->get($station)?->first();
            if ($log?->outcome === 'failed') {
                $checks[] = 'O último envio registrado para esta estação falhou em '.$log->created_at->format('d/m H:i').'. Confira o erro em Impressoras antes de reenviar.';
            }
            if ($row['pending']) {
                $checks[] = 'Vias na fila agora: '.$row['pending'].'. Confira a fila antes de reimprimir para evitar duplicidade.';
            }
            if (! $checks) {
                $checks[] = 'O monitor detecta um computador atendendo a estação. Isso não confirma a saída do papel. Confira a bobina, a tampa e a fila de impressão do sistema operacional.';
            }
            $lines[] = ucfirst($station).' · '.($printer->connection_type === 'usb' ? 'USB' : 'Rede')."\n".implode("\n", $checks);
        }

        if (preg_match('/teste (saiu|funcionou)|saiu sim/', $text)) {
            $lines[] = 'Se o teste saiu, confira o fluxo automático. O pedido foi pago? Confira a estação dos itens, a opção de impressão automática e o histórico de envios. Foi uma venda do PDV ou um pedido online?';
        } elseif (preg_match('/nao saiu|nao funcionou|nao resolveu|continua|ainda nao|mesmo erro|nao deu certo/', $text)) {
            $lines[] = 'Tente imprimir uma página de teste pelo sistema operacional. Se ela falhar, confira papel, conexão e driver. Se sair, confira a conexão do QZ Tray e o cadastro da estação. Qual mensagem aparece no teste do Veddi?';
        } elseif (str_contains($text, 'em branco')) {
            $lines[] = 'Se o papel sai em branco, confira o lado térmico da bobina e faça o autoteste da impressora. A página de teste do computador também sai em branco?';
        } elseif (str_contains($text, 'online')) {
            $lines[] = 'Em Vendas › Pedidos, confira o pagamento e a estação dos itens. Compare o pedido com o histórico de impressões antes de reenviar.';
        } elseif (str_contains($text, 'pdv')) {
            $lines[] = 'Confira se a venda foi finalizada no PDV e se a estação recebe vendas diretas. Verifique se o pedido já está na fila antes de reimprimir.';
        } elseif (preg_match('/duplic|duas vezes|dobro/', $text)) {
            $lines[] = 'Se saíram duas vias, compare a estação em cada uma. Geral e Cozinha podem apontar para o mesmo aparelho. Confira os envios em “Últimas impressões automáticas”.';
        } elseif (preg_match('/cortad|largura|quebra|desalinh/', $text)) {
            $lines[] = 'Use “Imprimir teste”. Se a régua quebrar ou perder a ponta, confira a largura da bobina e reduza as colunas por linha.';
        } else {
            $lines[] = 'No computador da impressora, use “Imprimir teste”. O teste sai no papel ou aparece alguma mensagem de erro?';
        }

        return implode("\n\n", $lines);
    }

    private function checks(BranchPrinter $printer, array $row, Collection $agents, string $text): array
    {
        $checks = [];
        if (! $printer->auto_print) {
            $checks[] = 'A impressão automática está desativada. Para imprimir sem clicar, habilite essa opção na estação.';
        }
        if (! $printer->print_direct_sales && str_contains($text, 'pdv')) {
            $checks[] = 'Esta estação não está configurada para vendas diretas do PDV.';
        }

        $serving = $agents->filter(fn ($agent) => in_array($printer->station, $agent->stations ?? [], true));
        if ($serving->isEmpty()) {
            $checks[] = 'Nenhum computador online atende esta estação. Abra o QZ Tray e mantenha o PDV ou a fila da estação aberta na filial correta. Confira “Imprimir neste computador”.';
        } elseif ($serving->every(fn ($agent) => $agent->qz_connected === false)) {
            $checks[] = 'Os computadores desta estação informaram que o QZ Tray está desconectado. Abra o QZ Tray, recarregue a tela e confira a conexão.';
        } elseif ($row['online']->isEmpty()) {
            $checks[] = $printer->connection_type === 'usb'
                ? 'Nenhum computador online da estação listou o nome USB cadastrado. Confira o cabo, o driver, o QZ Tray e se o nome é idêntico ao instalado.'
                : 'Não encontrei um computador pronto para esta impressora de rede. Confira o QZ Tray, o IP e a porta cadastrados.';
        } elseif ($row['oldest_pending']?->lt(now()->subMinute())) {
            $checks[] = 'Há vias paradas há mais de um minuto. Confira o QZ Tray e a fila de impressão do computador.';
        } elseif ($row['online']->count() > 1 && $printer->connection_type === 'usb') {
            $checks[] = 'Mais de um computador reconhece esse nome USB. Confira em qual aparelho a via está saindo.';
        }

        return $checks;
    }
}
