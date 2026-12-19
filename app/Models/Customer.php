<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'fiscal_recipient',
        'company_id',
        'name',
        'phone',
        'ifood_customer_id',
        'food99_customer_id',
        'keeta_customer_id',
        'email',
        'tax_id',
        'address_id',
        'whatsapp_opt_in_at',
        'whatsapp_opt_out_at',
        // virtual address fields (persisted on addresses table)
        'address',
        'number',
        'complement',
        'neighborhood',
        'city',
        'state',
        'cep',
        'latitude',
        'longitude',
    ];

    protected function casts(): array
    {
        return [
            'fiscal_recipient' => 'array',
            'whatsapp_opt_in_at' => 'datetime',
            'whatsapp_opt_out_at' => 'datetime',
            // CRM (gravados só pelos services do CRM, fora do fillable)
            'email_marketing_opt_in_at' => 'datetime',
            'email_marketing_opt_out_at' => 'datetime',
            'birth_date' => 'date',
            'tags' => 'array',
            'first_order_at' => 'datetime',
            'last_order_at' => 'datetime',
            'orders_count_cached' => 'integer',
            'total_spent_cents_cached' => 'integer',
            'rfm_updated_at' => 'datetime',
        ];
    }

    /** Consentimento para e-mail marketing da empresa (LGPD): opt-in sem opt-out posterior. */
    public function canReceiveEmailMarketing(): bool
    {
        return filled($this->email)
            && $this->email_marketing_opt_in_at !== null
            && $this->email_marketing_opt_out_at === null;
    }

    /**
     * Consentimento explícito para notificações por WhatsApp (Meta + LGPD):
     * opt-in preenchido e nenhum opt-out posterior.
     */
    public function canReceiveWhatsApp(): bool
    {
        return $this->whatsapp_opt_in_at !== null && $this->whatsapp_opt_out_at === null;
    }

    /**
     * Pending address values set via mutators (stored in addresses table).
     *
     * @var array<string, mixed>
     */
    protected array $pendingAddressData = [];

    protected static function booted(): void
    {
        static::saving(function (Customer $customer) {
            if ($customer->pendingAddressData === []) {
                return;
            }

            $hasAny = collect($customer->pendingAddressData)
                ->filter(fn ($v) => $v !== null && trim((string) $v) !== '')
                ->isNotEmpty();

            if (! $hasAny) {
                $customer->pendingAddressData = [];

                return;
            }

            $address = $customer->address_id ? Address::find($customer->address_id) : null;
            if (! $address) {
                $address = new Address;
            }

            $address->fill($customer->pendingAddressData);
            $address->save();

            $customer->address_id = $address->id;
            $customer->pendingAddressData = [];
        });

        static::deleting(function (Customer $customer) {
            if (! $customer->address_id) {
                return;
            }

            $address = Address::find($customer->address_id);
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

    public function getLatitudeAttribute(): ?float
    {
        return $this->addressRecord?->latitude;
    }

    public function setLatitudeAttribute($value): void
    {
        $this->pendingAddressData['latitude'] = $value !== null ? (float) $value : null;
    }

    public function getLongitudeAttribute(): ?float
    {
        return $this->addressRecord?->longitude;
    }

    public function setLongitudeAttribute($value): void
    {
        $this->pendingAddressData['longitude'] = $value !== null ? (float) $value : null;
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(CustomerCard::class)->latest();
    }

    /**
     * Persiste ou atualiza o card_token retornado pela Vindi após uma cobrança
     * aprovada, para reuso em compras futuras sem re-enviar PAN/CVV. Nunca
     * armazenamos o PAN — só os 4 últimos dígitos, extraídos do número usado
     * na cobrança original.
     */
    public function saveVindiCardToken(string $token, string $number, string $brand): ?CustomerCard
    {
        if (! $this->exists) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $number);
        $lastFour = substr($digits, -4);

        if ($lastFour === '' || strlen($lastFour) < 4) {
            return null;
        }

        return $this->cards()->updateOrCreate(
            ['last_four' => $lastFour, 'brand' => $brand],
            ['vindi_card_token' => $token]
        );
    }

    public static function findByPhone(string $phone): ?self
    {
        $normalized = preg_replace('/\D/', '', $phone);

        // A CompanyScope (global scope do BelongsToCompany) já filtra por company_id quando
        // current.company está vinculado. O filtro explícito abaixo é uma camada adicional
        // de segurança para garantir isolamento mesmo se o scope for contornado.
        $query = static::where('phone', $normalized);

        if (app()->bound('current.company')) {
            $query->where('company_id', app('current.company')->id);
        }

        return $query->first();
    }

    public static function findByPhoneGlobally(string $phone): ?self
    {
        $normalized = preg_replace('/\D/', '', $phone);

        return static::withoutGlobalScopes()
            ->where('phone', $normalized)
            ->first();
    }
}
