<?php

namespace App\Services\ExternalApi;

use App\Enums\OrderChannel;
use App\Exceptions\ExternalApiException;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/** Pedidos da API: só `channel=whatsapp` da empresa da chave (pedido do chat não aparece). */
class ApiOrderQuery
{
    public function __construct(private ApiContext $context, private ApiOrderPresenter $presenter) {}

    public function find(int|string $orderId): Order
    {
        $order = is_numeric($orderId) ? $this->query()->find((int) $orderId) : null;

        if (! $order) {
            throw new ExternalApiException('order_not_found', 'Pedido não encontrado.', 404);
        }

        return $order;
    }

    /** @param  array<string, mixed>  $filters */
    public function list(array $filters, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $paginator = $this->query()
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->whereIn('status', array_filter(explode(',', (string) $status))))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, $branch) => $q->where('branch_id', (int) $branch))
            ->when($filters['external_id'] ?? null, fn (Builder $q, $external) => $q->where('external_order_id', (string) $external))
            ->when($filters['phone'] ?? null, fn (Builder $q, $phone) => $q->where('buyer_data->phone', ApiOrderInput::phone((string) $phone)))
            ->when($filters['updated_since'] ?? null, fn (Builder $q, $since) => $q->where('updated_at', '>=', Carbon::parse($since)->setTimezone(config('app.timezone'))))
            ->with(['items', 'payments', 'coupon'])
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(perPage: max(1, min(100, $perPage)), page: max(1, $page));

        return $paginator->setCollection($paginator->getCollection()->map(fn (Order $order) => $this->presenter->present($order)));
    }

    private function query(): Builder
    {
        return Order::withoutGlobalScopes()
            ->where('company_id', $this->context->company()->id)
            ->where('channel', OrderChannel::WhatsApp->value);
    }
}
