<?php

namespace App\Livewire\Chat;

use App\Models\CompanyNotification;
use App\Models\DeliveryRun;
use App\Models\DeliveryRunStop;
use App\Models\Order;
use App\Models\OrderReview;
use App\Models\OrderReviewItem;
use App\Support\CompanyFeature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Avaliação do pedido (N5): link assinado de 7 dias, uma avaliação por pedido entregue.
 * Abre sozinha em /avaliar/{pedido} ou dentro do acompanhamento do chat.
 */
class Review extends Component
{
    /** URL assinada completa: cada ação revalida a assinatura (nunca confia em id vindo do navegador). */
    #[Locked]
    public string $token;

    /** Fixado no mount para não quebrar morphing do Livewire em POST /livewire/update. */
    #[Locked]
    public bool $standalone = false;

    public array $tags = [];

    public array $ratings = [];

    public ?string $comment = null;

    public ?int $deliveryRating = null;

    /** Link vencido, alterado ou de pedido sem avaliação aberta: mostra aviso próprio em vez do 403 de login. */
    #[Locked]
    public bool $unavailable = false;

    public const TAGS = OrderReview::TAGS;

    public static function link(Order $order, string $channel = 'tracking'): string
    {
        $expiresAt = ($order->delivered_at ?? $order->updated_at ?? now())->copy()->addDays(7);

        return URL::temporarySignedRoute('reviews.rate', $expiresAt, [
            'token' => $order->id,
            'company' => $order->company_id,
            'channel' => $channel,
        ]);
    }

    public function mount(string $token): void
    {
        $this->standalone = request()->routeIs('reviews.rate');
        $this->token = $this->standalone ? request()->fullUrl() : $token;

        try {
            $this->order();
        } catch (HttpExceptionInterface $e) {
            // Cliente com link velho não tem login: o 403 padrão pede "Fazer login" e confunde.
            if (! $this->standalone || ! in_array($e->getStatusCode(), [403, 404], true)) {
                throw $e;
            }

            $this->unavailable = true;
        }
    }

    public function rate(int $rating): void
    {
        $order = $this->order();
        abort_unless($rating >= 1 && $rating <= 5, 422);

        $this->validate([
            'comment' => 'nullable|string|max:1500',
            'tags' => 'array|max:5',
            'tags.*' => ['distinct', Rule::in(self::TAGS)],
            'deliveryRating' => 'nullable|integer|between:1,5',
            'ratings' => 'array',
            'ratings.*' => 'nullable|integer|between:1,5',
        ]);

        $channel = Request::create($this->token)->query('channel');

        DB::transaction(function () use ($order, $rating, $channel) {
            $companyId = $order->company_id;

            // Trava o pedido: dois toques seguidos nunca geram duas avaliações.
            Order::withoutGlobalScopes()->where('company_id', $companyId)->lockForUpdate()->findOrFail($order->id);

            if (OrderReview::withoutGlobalScopes()->where('company_id', $companyId)->where('order_id', $order->id)->exists()) {
                return;
            }

            $review = OrderReview::create([
                'company_id' => $companyId,
                'order_id' => $order->id,
                'branch_id' => $order->branch_id,
                'customer_id' => $order->customer_id,
                'driver_id' => $this->driverOf($order),
                'rating' => $rating,
                'delivery_rating' => $order->isDeliveryOrder() ? $this->deliveryRating : null,
                'tags' => array_values($this->tags),
                'comment' => filled($this->comment) ? trim($this->comment) : null,
                'channel' => in_array($channel, ['tracking', 'whatsapp', 'email'], true) ? $channel : 'tracking',
            ]);

            $products = $order->items->pluck('product_id')->filter()->unique();
            foreach ($products as $productId) {
                if ($score = $this->ratings[$productId] ?? null) {
                    OrderReviewItem::create([
                        'company_id' => $companyId,
                        'order_review_id' => $review->id,
                        'product_id' => $productId,
                        'rating' => (int) $score,
                    ]);
                }
            }

            if ($rating <= 2) {
                CompanyNotification::create([
                    'company_id' => $companyId,
                    'type' => 'negative_review',
                    'is_admin_only' => false,
                    'title' => 'Avaliação precisa de atenção',
                    'subtitle' => 'Nota '.$rating.' de 5 no pedido '.$order->displayNumber(),
                    'link' => route('admin.reviews.index'),
                ]);
            }
        });
    }

    public function google()
    {
        $order = $this->order();
        abort_unless($order->branch->google_review_url, 403);

        // Só quem deu nota 5 vê o convite para o Google.
        $review = OrderReview::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->where('rating', 5)
            ->firstOrFail();

        if (! $review->google_redirect_clicked_at) {
            OrderReview::withoutGlobalScopes()
                ->where('company_id', $order->company_id)
                ->whereKey($review->id)
                ->update(['google_redirect_clicked_at' => now()]);
        }

        return redirect()->away($order->branch->google_review_url);
    }

    public function render()
    {
        if ($this->unavailable) {
            return view('livewire.chat.review', ['order' => null, 'review' => null, 'standalone' => true, 'unavailable' => true])
                ->layout('layouts.operations', ['title' => 'Avaliar pedido', 'light' => true]);
        }

        $order = $this->order();
        $review = OrderReview::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->first();

        return view('livewire.chat.review', [
            'order' => $order,
            'review' => $review,
            'standalone' => $this->standalone,
            'unavailable' => false,
        ])->layout('layouts.operations', ['title' => 'Avaliar pedido', 'light' => true]);
    }

    private function order(): Order
    {
        $request = Request::create($this->token);
        abort_unless(URL::hasValidSignature($request) && preg_match('~^avaliar/(\d+)$~', $request->path(), $match), 403);

        $companyId = $request->integer('company');
        abort_unless(CompanyFeature::enabled('reviews', $companyId), 403);

        // Rota pública: empresa vem da URL assinada, nunca do tenant.
        $order = Order::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'delivered')
            ->with([
                'items' => fn ($q) => $q->withoutGlobalScopes(),
                'branch' => fn ($q) => $q->withoutGlobalScopes(),
                'company:id,name',
            ])
            ->findOrFail($match[1]);

        abort_unless((int) $order->branch?->company_id === $companyId && $order->branch->reviews_enabled, 403);

        return $order;
    }

    /** Entregador da parada entregue (o pedido pode ter voltado à fila e saído em outra rota). */
    private function driverOf(Order $order): ?int
    {
        $runId = DeliveryRunStop::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->where('status', 'delivered')
            ->latest('id')
            ->value('delivery_run_id');

        return $runId
            ? DeliveryRun::withoutGlobalScopes()->where('company_id', $order->company_id)->whereKey($runId)->value('driver_id')
            : null;
    }
}
