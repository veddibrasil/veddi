<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\IntegrateApi;
use App\Mcp\Prompts\OrderAttendant;
use App\Mcp\Resources\ApiMetaResource;
use App\Mcp\Resources\IntegrationGuide;
use App\Mcp\Resources\OpenApiSpec;
use App\Mcp\Resources\WebhooksGuide;
use App\Mcp\Tools\CalculateDeliveryFee;
use App\Mcp\Tools\CancelOrder;
use App\Mcp\Tools\CreateOrder;
use App\Mcp\Tools\FindCustomer;
use App\Mcp\Tools\GetBranchHours;
use App\Mcp\Tools\GetBranchStatus;
use App\Mcp\Tools\GetCustomerOrders;
use App\Mcp\Tools\GetDeliveryRules;
use App\Mcp\Tools\GetMenu;
use App\Mcp\Tools\GetOrder;
use App\Mcp\Tools\GetPaymentMethods;
use App\Mcp\Tools\GetProduct;
use App\Mcp\Tools\GetStoreInfo;
use App\Mcp\Tools\ListCategories;
use App\Mcp\Tools\ListCoupons;
use App\Mcp\Tools\ListOrders;
use App\Mcp\Tools\QuoteCart;
use App\Mcp\Tools\RegeneratePix;
use App\Mcp\Tools\SearchProducts;
use App\Mcp\Tools\ValidateCoupon;
use App\Services\ExternalApi\ApiMeta;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * Servidor MCP da API de pedidos (/mcp/v1): mesma chave Bearer, mesmo tenant e mesmos services
 * da API REST. As ferramentas só embrulham os services; nenhuma regra é reimplementada aqui.
 */
#[Name('VEDDI Pedidos')]
#[Version(ApiMeta::VERSION)]
#[Instructions(<<<'MD'
    Servidor de pedidos de um restaurante VEDDI, para atendimento por WhatsApp. A chave define a loja; a filial (branch_id) vai em cada ferramenta.

    Fluxo: get_store_info → get_branch_status → get_menu/search_products → quote_cart → confirmação explícita do cliente com o total → create_order (idempotency_key + confirmed_total) → get_order.

    Regras:
    - Nunca invente preço, taxa, desconto ou item: todo valor vem de quote_cart; o servidor ignora preço enviado.
    - Só chame create_order depois de o cliente confirmar o resumo e o total da cotação.
    - Use uma idempotency_key nova por pedido e a mesma ao repetir uma chamada que falhou.
    - price_changed: mostre a cotação nova (error.details.quote) e confirme de novo.
    - cancel_order só antes de a loja aceitar.
    - Erros vêm como {"error": {code, message}}; message está em português e pode ir ao cliente.

    Guia completo no recurso veddi://docs/guide; prompt atendente_pedidos traz o roteiro de atendimento.
    MD)]
class VeddiOrdersServer extends Server
{
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        GetStoreInfo::class,
        GetBranchStatus::class,
        GetBranchHours::class,
        ListCategories::class,
        GetMenu::class,
        SearchProducts::class,
        GetProduct::class,
        ListCoupons::class,
        ValidateCoupon::class,
        GetDeliveryRules::class,
        CalculateDeliveryFee::class,
        GetPaymentMethods::class,
        FindCustomer::class,
        GetCustomerOrders::class,
        QuoteCart::class,
        CreateOrder::class,
        GetOrder::class,
        ListOrders::class,
        CancelOrder::class,
        RegeneratePix::class,
    ];

    protected array $resources = [
        IntegrationGuide::class,
        OpenApiSpec::class,
        ApiMetaResource::class,
        WebhooksGuide::class,
    ];

    protected array $prompts = [
        OrderAttendant::class,
        IntegrateApi::class,
    ];
}
