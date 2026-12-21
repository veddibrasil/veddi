<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\BranchPaymentMethods;
use App\Support\Modules\ModuleAccess;
use App\Support\Printing\ThermalWriter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Branch extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'order_prefix',
        'cnpj',
        'card_terminal_document',
        'address_id',
        // virtual address fields (persisted on addresses table)
        'address',
        'number',
        'complement',
        'neighborhood',
        'city',
        'state',
        'cep',
        // other branch fields
        'phone',
        'active',
        'opens_at',
        'closes_at',
        'available_days',
        'business_hours',
        'scheduling_slots',
        'payment_methods',
        'offers_delivery',
        'default_prep_time_minutes',
        'google_review_url', 'reviews_enabled',
        'sla_warning_pct',
        'default_delivery_time_minutes',
        'requires_delivery_config',
        'table_qr_enabled',
        'table_qr_approval',
    ];

    /**
     * O token do painel de senhas só sai pela tela de Totens (company_admin), nunca em serialização.
     * O documento das maquininhas pode ser um CPF.
     */
    protected $hidden = ['queue_display_token', 'card_terminal_document'];

    protected $casts = [
        'active' => 'boolean',
        'offers_delivery' => 'boolean',
        'default_prep_time_minutes' => 'integer',
        'sla_warning_pct' => 'integer',
        'default_delivery_time_minutes' => 'integer',
        'requires_delivery_config' => 'boolean',
        'table_qr_enabled' => 'boolean',
        'available_days' => 'array',
        'business_hours' => 'array',
        'scheduling_slots' => 'array',
        'payment_methods' => 'array',
    ];

    /**
     * Pending address values set via mutators (stored in addresses table).
     *
     * @var array<string, mixed>
     */
    protected array $pendingAddressData = [];

    protected static function booted(): void
    {
        static::saving(function (Branch $branch) {
            if ($branch->pendingAddressData === []) {
                return;
            }

            $hasAny = collect($branch->pendingAddressData)
                ->filter(fn ($v) => $v !== null && trim((string) $v) !== '')
                ->isNotEmpty();

            if (! $hasAny) {
                $branch->pendingAddressData = [];

                return;
            }

            $address = $branch->address_id ? Address::find($branch->address_id) : null;
            if (! $address) {
                $address = new Address;
            }

            $address->fill($branch->pendingAddressData);
            $address->save();

            $branch->address_id = $address->id;
            $branch->pendingAddressData = [];
        });

        // Empresa com módulo marcado e sem filial nenhuma que o tenha (criada pelo super admin
        // antes da 1ª filial): a filial nova herda como contratado.
        static::created(function (Branch $branch) {
            app(ModuleAccess::class)->flush();
            app(\App\Services\Company\BranchModuleService::class)->inheritCompanyModules($branch);
        });

        // Filial desativada ou excluída deixa de ter módulos (super admin e painel, sem exceção).
        static::updating(function (Branch $branch) {
            if ($branch->isDirty('active') && ! $branch->active) {
                app(\App\Services\Company\BranchModuleService::class)->release($branch);
                $branch->releaseBilledCardTerminals();
            }
        });

        static::updated(fn () => app(ModuleAccess::class)->flush());
        static::deleted(fn () => app(ModuleAccess::class)->flush());

        static::deleting(function (Branch $branch) {
            app(\App\Services\Company\BranchModuleService::class)->release($branch);
            // Antes de excluir: a FK deixaria a maquininha sem filial e ainda cobrada.
            $branch->releaseBilledCardTerminals();

            if (! $branch->address_id) {
                return;
            }

            $address = Address::find($branch->address_id);
            $address?->delete();
        });
    }

    public function addressRecord(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'address_id');
    }

    // --- Virtual accessors/mutators for address fields ---

    public function getAddressAttribute(): ?string
    {
        return $this->addressRecord?->line1;
    }

    public function setAddressAttribute($value): void
    {
        $this->pendingAddressData['line1'] = $value;
    }

    public function getNumberAttribute(): ?string
    {
        return $this->addressRecord?->number;
    }

    public function setNumberAttribute($value): void
    {
        $this->pendingAddressData['number'] = $value;
    }

    public function getComplementAttribute(): ?string
    {
        return $this->addressRecord?->complement;
    }

    public function setComplementAttribute($value): void
    {
        $this->pendingAddressData['complement'] = $value;
    }

    /** Endereço para o cliente achar a loja: "Rua, número — Bairro, Cidade". */
    public function displayAddress(): string
    {
        $street = implode(', ', array_filter([$this->address, $this->number], 'filled'));
        $area = implode(', ', array_filter([$this->neighborhood, $this->city], 'filled'));

        return implode(' — ', array_filter([$street, $area], 'filled'));
    }

    public function getNeighborhoodAttribute(): ?string
    {
        return $this->addressRecord?->neighborhood;
    }

    public function setNeighborhoodAttribute($value): void
    {
        $this->pendingAddressData['neighborhood'] = $value;
    }

    public function getCityAttribute(): ?string
    {
        return $this->addressRecord?->city;
    }

    public function setCityAttribute($value): void
    {
        $this->pendingAddressData['city'] = $value;
    }

    public function getStateAttribute(): ?string
    {
        return $this->addressRecord?->state;
    }

    public function setStateAttribute($value): void
    {
        $this->pendingAddressData['state'] = $value;
    }

    public function getCepAttribute(): ?string
    {
        return $this->addressRecord?->cep;
    }

    public function setCepAttribute($value): void
    {
        $this->pendingAddressData['cep'] = $value;
    }

    public function getOpensAtAttribute($value): ?string
    {
        return $value ? substr($value, 0, 5) : null;
    }

    public function getClosesAtAttribute($value): ?string
    {
        return $value ? substr($value, 0, 5) : null;
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class)
            ->withPivot(['available', 'quantity', 'min_quantity', 'track_stock'])
            ->withTimestamps();
    }

    /** Filiais com o módulo contratado; o Estoque Geral também sai do combo PDV + Fiscal. */
    public function scopeWithModule(\Illuminate\Database\Eloquent\Builder $query, string $module): void
    {
        $contracted = fn (string $name) => fn ($modules) => $modules->withoutGlobalScopes()->where('module', $name);

        $query->where(fn ($any) => $any
            ->whereHas('modules', $contracted($module))
            ->when($module === 'stock', fn ($any) => $any->orWhere(fn ($combo) => $combo
                ->whereHas('modules', $contracted('pdv'))
                ->whereHas('modules', $contracted('fiscal')))));
    }

    public function modules(): HasMany
    {
        return $this->hasMany(BranchModule::class);
    }

    /** Filial fora de operação não segue pagando maquininha; as isentas ficam como estão. */
    public function releaseBilledCardTerminals(): void
    {
        PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $this->company_id)
            ->where('branch_id', $this->id)
            ->licensed()
            ->where('billing_exempt', false)
            ->update(['status' => PaymentTerminal::STATUS_INACTIVE]);
    }

    public function hasModule(string $module): bool
    {
        return app(ModuleAccess::class)->has($this, $module);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * O que falta para o cliente saber onde e quando a loja atende.
     *
     * @return array<int, string>
     */
    public function missingStoreData(): array
    {
        return array_values(array_filter([
            blank($this->address) ? 'Rua' : null,
            blank($this->city) ? 'Cidade' : null,
            blank($this->state) ? 'UF' : null,
            blank($this->cep) ? 'CEP' : null,
            // O cadastro cria a filial sem horários: só passam a existir quando alguém salva a tela.
            empty($this->business_hours) ? 'Confirmar dias e horários de funcionamento' : null,
        ]));
    }

    /** Se o chat pode receber pedido nesta filial (ver Company::requiresCompleteBranch). */
    public function canReceiveChatOrders(Company $company): bool
    {
        return ! $company->requiresCompleteBranch() || $this->missingStoreData() === [];
    }

    public function deliverySetting(): HasOne
    {
        return $this->hasOne(DeliverySetting::class);
    }

    /**
     * Se o chat pode oferecer entrega. Filial com `requires_delivery_config` só entrega com frete
     * configurado e ativo; as anteriores a essa regra seguem entregando (frete R$ 0,00 sem configuração).
     */
    public function canDeliver(): bool
    {
        if ($this->offers_delivery === false) {
            return false;
        }

        return ! $this->requires_delivery_config || $this->hasActiveDeliverySetting();
    }

    public function hasActiveDeliverySetting(): bool
    {
        return $this->deliverySetting()->withoutGlobalScope(\App\Models\Scopes\CompanyScope::class)->where('active', true)->exists();
    }

    public function paymentMethodsFor(string $channel, string $orderType): array
    {
        if (! isset(BranchPaymentMethods::ORDER_TYPES[$channel][$orderType])) {
            return [];
        }

        $allowed = array_keys(BranchPaymentMethods::LABELS[$channel]);
        // Consumo de funcionário não é venda: só no balcão do PDV e só quando a filial liga (padrão desligado).
        $staffAllowed = $channel === 'pdv' && $orderType === 'balcao';
        $allowed = $staffAllowed ? $allowed : array_values(array_diff($allowed, [BranchPaymentMethods::STAFF]));
        $configured = $this->payment_methods[$channel][$orderType] ?? array_values(array_diff($allowed, [BranchPaymentMethods::STAFF]));

        return array_values(array_intersect($allowed, $configured));
    }

    public function fiscalConfig(): HasOne
    {
        return $this->hasOne(CompanyFiscalConfig::class);
    }

    public function printers(): HasMany
    {
        return $this->hasMany(BranchPrinter::class);
    }

    public function printerForStation(string $station): ?BranchPrinter
    {
        return $this->printers->firstWhere('station', $station);
    }

    /**
     * Largura (mm) do cupom em PDF da estação. Sem impressora própria, o cupom sai na impressora
     * geral (ou na que a filial tiver): com 80 mm fixo, o PDF da cozinha ia para um rolo de 58 mm
     * e o navegador encolhia, ficando menor que os outros cupons.
     */
    public function receiptPaperWidth(string $station): int
    {
        return (int) ($this->receiptPrinter($station)?->paper_width ?: 80);
    }

    /** Colunas por linha do cupom da estação: ajuste do modelo da impressora ou padrão da bobina. */
    public function receiptColumns(string $station): int
    {
        $printer = $this->receiptPrinter($station);

        return $printer ? $printer->receiptColumns() : ThermalWriter::columnsFor(80);
    }

    /** Impressora que dita a bobina do cupom: a da estação, a geral ou qualquer da filial. */
    private function receiptPrinter(string $station): ?BranchPrinter
    {
        return $this->printerForStation($station)
            ?? $this->printerForStation('geral')
            ?? $this->printers->sortByDesc('active')->first();
    }

    public function restaurantTables(): HasMany
    {
        return $this->hasMany(RestaurantTable::class);
    }

    public function serviceCharge(): HasOne
    {
        return $this->hasOne(BranchServiceCharge::class);
    }

    public function pauses(): HasMany
    {
        return $this->hasMany(BranchPause::class);
    }

    public function activePauseAt(?CarbonInterface $at = null): ?BranchPause
    {
        $at ??= now(config('app.timezone'));

        return $this->pauses->first(fn (BranchPause $pause) => $pause->coversAt($at));
    }

    public function isPaused(?CarbonInterface $at = null): bool
    {
        return $this->activePauseAt($at) !== null;
    }

    public function hoursForDay(int $day): array
    {
        $perDay = $this->business_hours[$day] ?? $this->business_hours[(string) $day] ?? null;

        return [
            'opens_at' => $perDay['opens_at'] ?? $this->getRawOriginal('opens_at') ?? $this->opens_at,
            'closes_at' => $perDay['closes_at'] ?? $this->getRawOriginal('closes_at') ?? $this->closes_at,
        ];
    }

    public function isOpen(): bool
    {
        if ($this->isPaused()) {
            return false;
        }

        $now = now(config('app.timezone'));
        $currentDay = (int) $now->format('w');
        $currentTime = $now->format('H:i');

        $days = $this->available_days;
        if ($days !== null && ! in_array($currentDay, $days)) {
            return false;
        }

        $hours = $this->hoursForDay($currentDay);

        return $currentTime >= $hours['opens_at'] && $currentTime <= $hours['closes_at'];
    }

    /**
     * Aberta agora, inclusive na janela que vira a noite (ex.: 18:00–02:00), que isOpen() não
     * cobre. Regra do chat público e da API de pedidos: precisa de `pauses` carregado ou consulta.
     */
    public function isOpenNow(): bool
    {
        if ($this->isPaused()) {
            return false;
        }
        if ($this->isOpen()) {
            return true;
        }

        $now = now(config('app.timezone'));
        $day = (int) $now->format('w');

        if ($this->available_days !== null && ! in_array($day, $this->available_days)) {
            return false;
        }

        $hours = $this->hoursForDay($day);
        $time = $now->format('H:i:s');

        return $hours['opens_at'] && $hours['closes_at']
            && $hours['opens_at'] > $hours['closes_at']
            && ($time >= $hours['opens_at'] || $time <= $hours['closes_at']);
    }

    /**
     * Janelas de horário em que a filial aceita agendamento no dia informado.
     * Sem configuração específica, cai na janela única de funcionamento do dia.
     */
    public function schedulingSlotsForDay(int $day): array
    {
        $slots = $this->scheduling_slots[$day] ?? $this->scheduling_slots[(string) $day] ?? [];

        return $slots !== [] ? $slots : [$this->hoursForDay($day)];
    }

    public function isWithinSchedulingSlot(int $day, string $timeStr): bool
    {
        foreach ($this->schedulingSlotsForDay($day) as $slot) {
            if (($slot['opens_at'] ?? null) && ($slot['closes_at'] ?? null)
                && $timeStr >= $slot['opens_at'] && $timeStr <= $slot['closes_at']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Horários de agendamento disponíveis (intervalos de 15min) para a data informada,
     * unindo e deduplicando todas as janelas configuradas para o dia da semana.
     */
    public function scheduleTimeSlotsForDate(CarbonInterface $date, int $minAdvanceMinutes, ?CarbonInterface $now = null): array
    {
        $dayOfWeek = (int) $date->format('w');

        $availableDays = $this->available_days;
        if ($availableDays !== null && ! in_array($dayOfWeek, $availableDays)) {
            return [];
        }

        $now ??= now(config('app.timezone'));
        $minTime = $now->copy()->addMinutes($minAdvanceMinutes);

        $slots = [];
        foreach ($this->schedulingSlotsForDay($dayOfWeek) as $slot) {
            if (! ($slot['opens_at'] ?? null) || ! ($slot['closes_at'] ?? null)) {
                continue;
            }

            [$openHour, $openMin] = explode(':', $slot['opens_at']);
            [$closeHour, $closeMin] = explode(':', $slot['closes_at']);

            $cursor = $date->copy()->setTime((int) $openHour, (int) $openMin, 0);
            $end = $date->copy()->setTime((int) $closeHour, (int) $closeMin, 0);

            while ($cursor->lte($end)) {
                if ($cursor->gt($minTime) && ! $this->isPaused($cursor)) {
                    $slots[$cursor->format('H:i')] = true;
                }
                $cursor->addMinutes(15);
            }
        }

        ksort($slots);

        return array_keys($slots);
    }
}
