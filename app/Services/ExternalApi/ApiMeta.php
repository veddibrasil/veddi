<?php

namespace App\Services\ExternalApi;

use App\Models\Order;
use App\Support\BranchPaymentMethods;

/** Listas fixas que o sistema externo mapeia (GET /meta, recurso MCP veddi://meta). */
class ApiMeta
{
    public const VERSION = '1.0.0';

    public const STATUSES = ['pending', 'awaiting_payment', 'scheduled', 'paid', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'cancelled', 'refunded'];

    public const ERROR_CODES = [
        'unauthenticated' => [401, 'Chave ausente, inválida ou revogada.'],
        'forbidden' => [403, 'Integração não liberada para esta empresa.'],
        'company_inactive' => [403, 'Empresa bloqueada ou inativa na VEDDI.'],
        'not_found' => [404, 'Rota ou recurso inexistente.'],
        'branch_not_found' => [404, 'Filial inexistente, inativa ou de outra empresa.'],
        'category_not_found' => [404, 'Categoria inexistente ou inativa.'],
        'product_not_found' => [404, 'Produto inexistente, inativo ou fora do cardápio de delivery.'],
        'order_not_found' => [404, 'Pedido inexistente ou que não foi criado pela API.'],
        'customer_not_found' => [404, 'Nenhum cliente com este telefone.'],
        'coupon_invalid' => [422, 'Cupom inválido, vencido, esgotado ou fora das regras do pedido.'],
        'validation_failed' => [422, 'Campos inválidos: veja error.details.fields.'],
        'idempotency_key_required' => [400, 'POST /orders exige o header Idempotency-Key.'],
        'store_unavailable' => [422, 'A loja não está aceitando pedidos.'],
        'branch_closed' => [422, 'Filial fechada agora (use agendamento, se houver).'],
        'branch_paused' => [422, 'Filial em pausa.'],
        'schedule_invalid' => [422, 'Horário de agendamento fora das regras da loja.'],
        'schedule_unavailable' => [422, 'A loja não aceita agendamento.'],
        'product_unavailable' => [422, 'Item pausado ou indisponível na filial.'],
        'insufficient_stock' => [422, 'Estoque menor que a quantidade pedida.'],
        'invalid_options' => [422, 'Opções fora das regras do produto (mínimo, máximo, grupo).'],
        'option_unavailable' => [422, 'Opção pausada.'],
        'empty_cart' => [422, 'Pedido sem itens.'],
        'delivery_unavailable' => [422, 'A filial não entrega.'],
        'delivery_out_of_area' => [422, 'Endereço fora da área de entrega.'],
        'below_minimum' => [422, 'Subtotal abaixo do pedido mínimo para entrega.'],
        'address_required' => [422, 'Pedido de entrega sem endereço.'],
        'address_not_located' => [422, 'Endereço não encontrado no mapa: envie latitude e longitude.'],
        'payment_method_unavailable' => [422, 'Forma de pagamento desligada na filial para esta modalidade.'],
        'tax_id_required' => [422, 'Pix online exige o CPF do cliente.'],
        'invalid_change' => [422, 'Valor do troco menor que o total ou alto demais.'],
        'order_rejected' => [422, 'A loja recusou o pedido (mensagem em error.message).'],
        'price_changed' => [409, 'O total mudou desde a cotação: a cotação nova vem em error.details.quote.'],
        'order_not_cancellable' => [409, 'Pedido já aceito, em preparo ou encerrado.'],
        'order_not_awaiting_payment' => [409, 'Pedido pago, cancelado ou fora da espera de pagamento.'],
        'pix_not_applicable' => [409, 'Pedido não é Pix online.'],
        'pix_unavailable' => [502, 'Falha ao gerar o Pix; o pedido foi cancelado.'],
        'rate_limited' => [429, 'Limite de requisições por minuto atingido.'],
        'internal_error' => [500, 'Erro inesperado.'],
    ];

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return [
            'api_version' => self::VERSION,
            'statuses' => collect(self::STATUSES)->map(fn (string $status) => [
                'code' => $status,
                'label' => Order::statusLabel($status),
                'final' => in_array($status, ApiOrderPresenter::FINAL_STATUSES, true),
            ])->all(),
            'payment_methods' => collect(ApiStore::PAYMENT_METHODS)->map(fn (string $code) => [
                'code' => $code,
                'label' => BranchPaymentMethods::LABELS['chat'][$code],
                'online' => $code === 'pix_online',
            ])->all(),
            'order_types' => [
                ['code' => 'delivery', 'label' => 'Entrega'],
                ['code' => 'pickup', 'label' => 'Retirada'],
            ],
            'coupon_types' => [
                ['code' => 'percentage', 'label' => 'Percentual sobre o subtotal (ou escopo)'],
                ['code' => 'fixed', 'label' => 'Valor fixo'],
                ['code' => 'free_delivery', 'label' => 'Frete grátis'],
                ['code' => 'free_product', 'label' => 'Produto de brinde'],
            ],
            'delivery_fee_types' => [
                ['code' => 'flat', 'label' => 'Taxa fixa'],
                ['code' => 'neighborhood', 'label' => 'Por bairro'],
                ['code' => 'distance', 'label' => 'Por faixa de distância (km)'],
                ['code' => 'zone', 'label' => 'Por área desenhada no mapa'],
            ],
            'error_codes' => collect(self::ERROR_CODES)->map(fn (array $info, string $code) => [
                'code' => $code, 'http_status' => $info[0], 'description' => $info[1],
            ])->values()->all(),
            'webhook_events' => collect(WebhookDispatcher::EVENTS)->map(fn (string $description, string $event) => [
                'event' => $event, 'description' => $description,
            ])->values()->all(),
        ];
    }
}
