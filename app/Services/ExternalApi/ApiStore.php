<?php

namespace App\Services\ExternalApi;

use App\Exceptions\DeliveryException;
use App\Exceptions\ExternalApiException;
use App\Models\Branch;
use App\Models\BranchPause;
use App\Models\DeliverySetting;
use App\Services\Order\DeliveryService;
use App\Services\Order\GeocodingService;
use App\Support\BranchPaymentMethods;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Loja vista pelo sistema externo: empresa, filiais, horários, pausas, entrega e formas de
 * pagamento. Regras do chat público (mesma config `chat` da filial, mesma régua de aberto/fechado),
 * para o WhatsApp vender exatamente o que o chat venderia.
 */
class ApiStore
{
    /** Formas que a API aceita (cartão online fica fora: exige o formulário do chat). */
    public const PAYMENT_METHODS = ['cash', 'card_on_receipt', 'pix_on_receipt', 'pix_online'];

    public const ORDER_TYPES = ['delivery', 'pickup'];

    private const DAY_NAMES = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];

    public function __construct(
        private ApiContext $context,
        private DeliveryService $delivery,
        private GeocodingService $geocoding,
    ) {}

    /** @return array<string, mixed> */
    public function company(): array
    {
        $company = $this->context->company();

        return [
            'id' => $company->id,
            'name' => $company->name,
            'slug' => $company->slug,
            'accepts_orders' => $company->acceptsDirectOrders(),
            'scheduling' => [
                'enabled' => $company->schedulingEnabled(),
                'min_advance_minutes' => $company->schedulingEnabled() ? (int) $company->schedule_min_advance_minutes : null,
            ],
            'timezone' => config('app.timezone'),
            'currency' => 'BRL',
            'branches' => $this->branches(),
        ];
    }

    /** Filiais que recebem pedido do chat (ativas e com cadastro completo quando a empresa exige). */
    public function branches(): array
    {
        $company = $this->context->company();

        // Chave por filial: retorna só a filial da credencial.
        if (app()->bound('current.branch')) {
            $fixed = app('current.branch');
            $fixed->load(['pauses', 'deliverySetting']);

            return $fixed->canReceiveChatOrders($company) ? [$this->branch($fixed)] : [];
        }

        return Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->with(['pauses', 'deliverySetting'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Branch $branch) => $branch->canReceiveChatOrders($company))
            ->map(fn (Branch $branch) => $this->branch($branch))
            ->values()->all();
    }

    /** @return array<string, mixed> */
    public function branch(Branch $branch): array
    {
        $settings = $this->activeDeliverySetting($branch);

        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'phone' => $branch->phone,
            'address' => [
                'street' => $branch->address,
                'number' => $branch->number,
                'complement' => $branch->complement,
                'neighborhood' => $branch->neighborhood,
                'city' => $branch->city,
                'state' => $branch->state,
                'cep' => $branch->cep,
            ],
            'status' => $this->status($branch),
            'order_types' => $this->orderTypes($branch),
            'payment_methods' => $this->paymentMethodCodes($branch),
            'delivery' => [
                'offered' => $branch->canDeliver(),
                'fee_type' => $settings?->fee_type,
                'minimum_order_value' => $settings && $settings->minimum_order_value > 0 ? round($settings->minimum_order_value, 2) : null,
                'free_delivery_above' => $settings?->free_delivery_above !== null ? round($settings->free_delivery_above, 2) : null,
            ],
        ];
    }

    /**
     * Situação de agora, para o bot conferir antes de vender.
     *
     * @return array<string, mixed>
     */
    public function status(Branch $branch): array
    {
        $company = $this->context->company();
        $now = now(config('app.timezone'));
        $pause = $branch->activePauseAt($now);
        $openNow = $branch->isOpenNow();
        $receives = $company->acceptsDirectOrders() && $branch->active && $branch->canReceiveChatOrders($company);

        return [
            'branch_id' => $branch->id,
            'accepts_orders' => $receives,
            'open_now' => $openNow,
            'can_order_now' => $receives && $openNow,
            'can_schedule' => $receives && $company->schedulingEnabled(),
            'paused' => $pause !== null,
            'pause' => $pause ? $this->pausePayload($pause) : null,
            'next_opening_at' => $openNow ? null : $this->nextOpening($branch, $now)?->toIso8601String(),
            'checked_at' => $now->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function hours(Branch $branch): array
    {
        $days = [];
        for ($day = 0; $day <= 6; $day++) {
            $hours = $branch->hoursForDay($day);
            $open = $branch->available_days === null || in_array($day, $branch->available_days);

            $days[] = [
                'day' => $day,
                'name' => self::DAY_NAMES[$day],
                'open' => $open && $hours['opens_at'] && $hours['closes_at'],
                'opens_at' => $open ? $this->hhmm($hours['opens_at']) : null,
                'closes_at' => $open ? $this->hhmm($hours['closes_at']) : null,
                'crosses_midnight' => $open && $hours['opens_at'] && $hours['closes_at'] && $hours['opens_at'] > $hours['closes_at'],
                'scheduling_slots' => $open ? collect($branch->schedulingSlotsForDay($day))
                    ->filter(fn ($slot) => ($slot['opens_at'] ?? null) && ($slot['closes_at'] ?? null))
                    ->map(fn ($slot) => ['opens_at' => $this->hhmm($slot['opens_at']), 'closes_at' => $this->hhmm($slot['closes_at'])])
                    ->values()->all() : [],
            ];
        }

        return ['branch_id' => $branch->id, 'timezone' => config('app.timezone'), 'days' => $days];
    }

    /** @return array<string, mixed> */
    public function pauses(Branch $branch): array
    {
        $now = now(config('app.timezone'));
        $active = $branch->activePauseAt($now);

        return [
            'branch_id' => $branch->id,
            'active' => $active ? $this->pausePayload($active) : null,
            'upcoming' => $branch->pauses
                ->filter(fn (BranchPause $pause) => $pause->recurring_annual || $pause->ends_at->gte($now))
                ->reject(fn (BranchPause $pause) => $active && $pause->is($active))
                ->sortBy('starts_at')
                ->map(fn (BranchPause $pause) => $this->pausePayload($pause))
                ->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function scheduleSlots(Branch $branch, ?string $date): array
    {
        $company = $this->context->company();

        if (! $company->schedulingEnabled()) {
            throw new ExternalApiException('schedule_unavailable', 'O agendamento não está disponível nesta loja.', 422);
        }

        $tz = config('app.timezone');
        $day = $date ? Carbon::createFromFormat('Y-m-d', $date, $tz)->startOfDay() : now($tz)->startOfDay();
        $minimum = (int) $company->schedule_min_advance_minutes;

        return [
            'branch_id' => $branch->id,
            'date' => $day->toDateString(),
            'min_advance_minutes' => $minimum,
            'slots' => $branch->scheduleTimeSlotsForDate($day, $minimum),
        ];
    }

    /** @return array<string, mixed> */
    public function delivery(Branch $branch): array
    {
        $settings = $this->activeDeliverySetting($branch);
        $settings?->loadMissing(['neighborhoods', 'distanceTiers']);

        return [
            'branch_id' => $branch->id,
            'offered' => $branch->canDeliver(),
            'configured' => $settings !== null,
            'fee_type' => $settings?->fee_type,
            'flat_fee' => $settings?->fee_type === 'flat' ? round((float) $settings->flat_fee, 2) : null,
            'minimum_order_value' => $settings && $settings->minimum_order_value > 0 ? round($settings->minimum_order_value, 2) : null,
            'free_delivery_above' => $settings?->free_delivery_above !== null ? round($settings->free_delivery_above, 2) : null,
            'service_radius_km' => $settings && $settings->service_radius_km > 0 ? round($settings->service_radius_km, 2) : null,
            'requires_coordinates' => $settings ? $this->needsCoordinates($settings) : false,
            'neighborhoods' => $settings?->fee_type === 'neighborhood'
                ? $settings->neighborhoods->where('active', true)->sortBy('neighborhood')
                    ->map(fn ($n) => ['name' => $n->neighborhood, 'fee' => round((float) $n->fee, 2)])->values()->all()
                : [],
            'distance_tiers' => $settings?->fee_type === 'distance'
                ? $settings->distanceTiers->map(fn ($t) => ['min_km' => $t->min_km, 'max_km' => $t->max_km, 'fee' => round((float) $t->fee, 2)])->values()->all()
                : [],
            'zones' => $settings?->fee_type === 'zone'
                ? collect($settings->zones ?? [])->filter(fn ($z) => $z['active'] ?? true)
                    ->map(fn ($z) => ['name' => $z['name'] ?? null, 'fee' => round((float) ($z['fee'] ?? 0), 2)])->values()->all()
                : [],
        ];
    }

    /**
     * Taxa de entrega para um endereço. Sem coordenadas, geocodifica quando o frete depende de
     * distância/área (mesma regra do chat). Nunca lança: devolve `available=false` com o código.
     *
     * @param  array<string, mixed>  $address
     * @return array{available: bool, fee: float, free: bool, latitude: ?float, longitude: ?float, error: ?array{code: string, message: string}}
     */
    public function deliveryFee(Branch $branch, array $address, float $subtotal): array
    {
        $lat = isset($address['latitude']) && $address['latitude'] !== '' ? (float) $address['latitude'] : null;
        $lng = isset($address['longitude']) && $address['longitude'] !== '' ? (float) $address['longitude'] : null;
        $refuse = fn (string $code, string $message) => [
            'available' => false, 'fee' => 0.0, 'free' => false, 'latitude' => $lat, 'longitude' => $lng,
            'error' => ['code' => $code, 'message' => $message],
        ];

        if (! $branch->canDeliver()) {
            return $refuse('delivery_unavailable', "A filial {$branch->name} não está fazendo entregas.");
        }

        $settings = $this->activeDeliverySetting($branch);

        if (! $settings) {
            return ['available' => true, 'fee' => 0.0, 'free' => false, 'latitude' => $lat, 'longitude' => $lng, 'error' => null];
        }

        if (($lat === null || $lng === null) && $this->needsCoordinates($settings)) {
            $coords = $this->geocoding->geocode([
                'address' => (string) ($address['street'] ?? ''),
                'number' => (string) ($address['number'] ?? ''),
                'neighborhood' => (string) ($address['neighborhood'] ?? ''),
                'city' => (string) ($address['city'] ?? ''),
                'state' => (string) ($address['state'] ?? ''),
                'cep' => preg_replace('/\D/', '', (string) ($address['cep'] ?? '')),
            ]);

            if ($coords === null) {
                return $refuse('address_not_located', 'Não encontramos o endereço no mapa. Envie latitude e longitude do cliente.');
            }

            [$lat, $lng] = [(float) $coords['latitude'], (float) $coords['longitude']];
        }

        try {
            $result = $this->delivery->validate($settings, (string) ($address['neighborhood'] ?? ''), $subtotal, $lat, $lng);
        } catch (DeliveryException $e) {
            return $refuse(self::deliveryErrorCode($e->getMessage()), $e->getMessage());
        }

        return ['available' => true, 'fee' => round((float) $result['fee'], 2), 'free' => (bool) $result['free'], 'latitude' => $lat, 'longitude' => $lng, 'error' => null];
    }

    /**
     * Resposta de POST /delivery/fee e da ferramenta MCP: taxa do endereço + mínimo e frete grátis.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public function deliveryFeeQuote(Branch $branch, array $address, float $subtotal): array
    {
        $settings = $this->activeDeliverySetting($branch);

        return [
            'branch_id' => $branch->id,
            ...$this->deliveryFee($branch, $address, $subtotal),
            'minimum_order_value' => $settings && $settings->minimum_order_value > 0 ? round($settings->minimum_order_value, 2) : null,
            'free_delivery_above' => $settings?->free_delivery_above !== null ? round($settings->free_delivery_above, 2) : null,
        ];
    }

    /** Regras do endereço de POST /delivery/fee (API e MCP). @return array<string, array<int, string>> */
    public static function deliveryFeeRules(): array
    {
        return [
            'address' => ['required', 'array'],
            'address.street' => ['nullable', 'string', 'max:255'],
            'address.number' => ['nullable', 'string', 'max:20'],
            'address.neighborhood' => ['required', 'string', 'max:100'],
            'address.city' => ['nullable', 'string', 'max:100'],
            'address.state' => ['nullable', 'string', 'size:2'],
            'address.cep' => ['nullable', 'regex:/^\d{5}-?\d{3}$/'],
            'address.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'address.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** @return array<string, mixed> */
    public function paymentMethods(Branch $branch, ?string $orderType): array
    {
        $types = $orderType ? [$orderType] : self::ORDER_TYPES;

        return [
            'branch_id' => $branch->id,
            'order_types' => collect($types)->mapWithKeys(fn (string $type) => [
                $type => collect($this->methodsFor($branch, $type))->map(fn (string $code) => [
                    'code' => $code,
                    'label' => BranchPaymentMethods::LABELS['chat'][$code] ?? $code,
                    'online' => $code === 'pix_online',
                    'requires_tax_id' => $code === 'pix_online',
                    'accepts_change' => $code === 'cash',
                ])->values()->all(),
            ])->all(),
        ];
    }

    /** Formas da config `chat` da filial que a API consegue cobrar. @return array<int, string> */
    public function methodsFor(Branch $branch, string $orderType): array
    {
        return array_values(array_intersect($branch->paymentMethodsFor('chat', $orderType), self::PAYMENT_METHODS));
    }

    /** @return array<int, string> */
    public function orderTypes(Branch $branch): array
    {
        return array_values(array_filter(self::ORDER_TYPES, fn (string $type) => ($type !== 'delivery' || $branch->canDeliver())
            && $this->methodsFor($branch, $type) !== []));
    }

    public function activeDeliverySetting(Branch $branch): ?DeliverySetting
    {
        $settings = $branch->relationLoaded('deliverySetting')
            ? $branch->deliverySetting
            : $branch->deliverySetting()->withoutGlobalScopes()->first();

        return $settings?->active ? $settings : null;
    }

    public function needsCoordinates(DeliverySetting $settings): bool
    {
        if ($settings->fee_type === 'zone') {
            return true;
        }
        if ($settings->branch_latitude === null || $settings->branch_longitude === null) {
            return false;
        }

        return $settings->fee_type === 'distance' || ($settings->service_radius_km !== null && $settings->service_radius_km > 0);
    }

    public static function deliveryErrorCode(string $message): string
    {
        return match (true) {
            str_contains($message, 'Pedido mínimo') => 'below_minimum',
            str_contains($message, 'fora da área'), str_contains($message, 'não está na área') => 'delivery_out_of_area',
            default => 'delivery_unavailable',
        };
    }

    /** @return array<string, mixed> */
    private function paymentMethodCodes(Branch $branch): array
    {
        return collect(self::ORDER_TYPES)->mapWithKeys(fn (string $type) => [$type => $this->methodsFor($branch, $type)])->all();
    }

    /** @return array<string, mixed> */
    private function pausePayload(BranchPause $pause): array
    {
        return [
            'id' => $pause->id,
            'reason' => $pause->reason,
            'starts_at' => $pause->starts_at?->toIso8601String(),
            'ends_at' => $pause->ends_at?->toIso8601String(),
            'recurring_annual' => (bool) $pause->recurring_annual,
        ];
    }

    /** Próximo horário de abertura nos próximos 8 dias, pulando dia sem atendimento e pausa. */
    private function nextOpening(Branch $branch, CarbonInterface $now): ?CarbonInterface
    {
        for ($offset = 0; $offset <= 8; $offset++) {
            $date = $now->copy()->startOfDay()->addDays($offset);
            $day = (int) $date->format('w');

            if ($branch->available_days !== null && ! in_array($day, $branch->available_days)) {
                continue;
            }

            $opensAt = $branch->hoursForDay($day)['opens_at'] ?? null;
            if (! $opensAt) {
                continue;
            }

            [$hour, $minute] = array_map('intval', explode(':', $opensAt) + [0, 0]);
            $candidate = $date->copy()->setTime($hour, $minute);

            if ($candidate->gt($now) && ! $branch->isPaused($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function hhmm(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }
}
