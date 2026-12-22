<?php

namespace App\Services\Ai;

use App\Models;
use App\Support\BranchPaymentMethods;

/** Leituras agregadas. O chamador valida o acesso à tela e à filial antes desta consulta. */
final class ModuleDiagnosis
{
    public function check(string $screen, Models\Branch $branch, Models\Company $company, string $text): ?string
    {
        $query = fn ($model) => $model::query()->where('company_id', $company->id)->where('branch_id', $branch->id);
        $state = match ($screen) {
            'branches.payments' => $this->payments($branch, $text),
            'branches.delivery' => $branch->canDeliver()
                ? 'A filial permite entrega. Confira se o endereço está na área atendida.'
                : 'A entrega está indisponível. '.($branch->offers_delivery === false ? 'A oferta de entrega está desligada.' : 'Falta uma configuração de frete ativa.'),
            'branches.edit' => ($missing = $branch->missingStoreData())
                ? 'Pendências do cadastro: '.implode(', ', $missing).'.' : 'Endereço e horários preenchidos.',
            'branches.pauses' => $branch->isPaused() ? 'Existe uma pausa ativa agora.' : 'Não há pausa ativa agora.',
            'branches.tables' => 'Mesas ativas: '.$query(Models\RestaurantTable::class)->where('active', true)->count().'.',
            'branches.service-charges', 'pdv.service-charges' => ($fees = $query(Models\BranchServiceCharge::class)->first(['service_fee_enabled', 'couvert_enabled']))
                ? 'Taxa de serviço '.($fees->service_fee_enabled ? 'ativa' : 'desativada').' e couvert '.($fees->couvert_enabled ? 'ativo' : 'desativado').'.'
                : 'Nenhuma configuração de taxa de serviço cadastrada.',
            'branches.card-terminals' => 'Maquininhas vinculadas com cadastro ativo: '.$query(Models\PaymentTerminal::class)->where('status', 'active')->count().'.',
            'pdv', 'pdv.checkout' => 'Sessões de caixa abertas na filial: '.$query(Models\PdvCashSession::class)->whereNull('closed_at')->count().'.',
            'reservations.index' => ($config = $query(Models\BranchReservationSetting::class)->first(['reservations_enabled', 'waitlist_enabled']))
                ? 'Reservas '.($config->reservations_enabled ? 'ativas' : 'desativadas').' e fila de espera '.($config->waitlist_enabled ? 'ativa' : 'desativada').'.'
                : 'Nenhuma configuração de reservas cadastrada nesta filial.',
            'kiosks.index' => 'Totens com cadastro ativo: '.$query(Models\Kiosk::class)->where('status', 'active')->count().'.',
            'products.index' => 'Produtos vinculados à filial: '.$branch->products()->where('products.company_id', $company->id)->count().'.',
            'finance.payables', 'finance.receivables' => 'Lançamentos em aberto com vencimento anterior a hoje: '.$query(Models\FinanceEntry::class)
                ->open()->where('direction', $screen === 'finance.payables' ? 'out' : 'in')->where('due_date', '<', today())->count().'.',
            'stock.counts' => 'Contagens sem fechamento: '.$query(Models\StockCount::class)->whereNull('closed_at')->count().'.',
            'fiscal.notes' => $query(Models\CompanyFiscalConfig::class)->where('enabled', true)->exists()
                ? 'Emissão habilitada no cadastro fiscal.' : 'Nenhum cadastro fiscal habilitado para emissão.',
            'settings.api' => $query(Models\ApiCredential::class)->where('active', true)->whereNull('revoked_at')->exists()
                ? 'Existe uma credencial ativa para a filial.' : 'Não encontrei uma credencial ativa vinculada à filial.',
            'settings.ifood', 'settings.99food', 'settings.keeta' => $this->integration($query(match ($screen) {
                'settings.ifood' => Models\IfoodIntegration::class,
                'settings.99food' => Models\Food99Integration::class,
                'settings.keeta' => Models\KeetaIntegration::class,
            })->pluck('status')->all()),
            'settings.whatsapp' => $company->whatsappConnection()->where('status', Models\WhatsAppConnection::STATUS_ACTIVE)->exists()
                ? 'A conexão própria da empresa está ativa.' : 'Não há conexão própria ativa. A empresa pode usar o envio da plataforma, se disponível.',
            default => null,
        };

        return $state ? ($screen === 'settings.whatsapp' ? 'Empresa' : $branch->name).' · '.now()->format('d/m H:i')."\n".$state : null;
    }

    private function integration(array $statuses): string
    {
        return match (true) {
            ! $statuses => 'Não encontrei vínculo com essa plataforma nesta filial.',
            in_array('active', $statuses, true) => 'Há um vínculo marcado como ativo. Isso não confirma o recebimento de pedidos.',
            in_array('paused', $statuses, true) => 'O vínculo da plataforma está pausado.',
            default => 'Não encontrei um vínculo ativo. Confira a autorização da loja.',
        };
    }

    private function payments(Models\Branch $branch, string $text): string
    {
        $channel = preg_match('/\b(pdv|balcao|mesa|comanda|caixa)\b/', $text) ? 'pdv' : 'chat';
        $lines = [];
        foreach (BranchPaymentMethods::ORDER_TYPES[$channel] as $type => $label) {
            $methods = $branch->paymentMethodsFor($channel, $type);
            $names = array_intersect_key(BranchPaymentMethods::LABELS[$channel], array_flip($methods));
            $lines[] = $label.': '.(implode(', ', $names) ?: 'nenhuma forma selecionada').'.';
        }

        return 'Formas selecionadas no '.strtoupper($channel)."\n".implode("\n", $lines);
    }
}
