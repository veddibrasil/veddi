<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FiscalNote extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'model',
        'fiscal_config_id',
        'environment',
        'issuer_cnpj',
        'number',
        'series',
        'protocol',
        'order_id',
        'branch_id',
        'status',
        'provider_reference',
        'access_key',
        'data',
    ];

    protected $casts = [
        'data' => 'array',
    ];

    public function getModelLabelAttribute(): string
    {
        return $this->model === '55' ? 'NF-e' : 'NFC-e';
    }

    public function events(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FiscalNoteEvent::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** A reimpressão preserva o cadastro do emitente no momento da emissão. */
    public function issuerDetails(): array
    {
        if (isset($this->data['issuer'])) {
            return $this->data['issuer'];
        }

        $config = app(\App\Services\Fiscal\FiscalConfigResolver::class)->forNote($this);
        $branch = $config?->branch ?? $this->branch ?? $this->order?->branch;

        return [
            'name' => $config?->legal_name ?: ($this->company?->name ?? config('app.name')),
            'cnpj' => $this->issuer_cnpj ?: ($config?->issuer_cnpj ?: ($branch?->cnpj ?: $this->company?->owner_cpf_cnpj)),
            'street' => $branch?->address,
            'number' => $branch?->number,
            'neighborhood' => $branch?->neighborhood,
            'city' => $branch?->city,
            'state' => $branch?->state,
            'zip' => $branch?->cep,
        ];
    }

    public function getDanfeUrlAttribute(): ?string
    {
        return $this->data['danfe_url'] ?? null;
    }

    public function getXmlUrlAttribute(): ?string
    {
        return $this->data['xml_url'] ?? null;
    }

    public function getErrorMessageAttribute(): ?string
    {
        // Focus NFe preenche mensagem_sefaz mesmo em nota autorizada (ex.: "Autorizado
        // o uso da NF-e"), então só é erro de fato quando o status também é de falha.
        if (! in_array($this->status, ['rejected', 'error'], true)) {
            return null;
        }

        return $this->data['error_message'] ?? null;
    }

    /**
     * Resposta bruta da Focus NFe (JSON completo do body) para inspeção de erro —
     * mensagem curta em error_message costuma esconder detalhes como o campo
     * específico rejeitado ou o código do erro da SEFAZ.
     *
     * @return array<string, mixed>
     */
    public function getRawResponseAttribute(): array
    {
        return $this->data['raw_response'] ?? [];
    }

    /**
     * Payload enviado à Focus NFe na tentativa de emissão — só existe quando a nota
     * já foi para o provider (não em falhas anteriores, como validação local).
     *
     * @return array<string, mixed>
     */
    public function getRequestPayloadAttribute(): array
    {
        return $this->data['request_payload'] ?? [];
    }

    /** QR oficial da SEFAZ (qrcode_url); sem ele, a chave de acesso. */
    public function qrData(): ?string
    {
        return ($this->raw_response['qrcode_url'] ?? null) ?: (\App\Support\Fiscal\AccessKey::normalize($this->access_key) ?: null);
    }

    /** O mesmo QR como SVG embutido, para o DANFE em HTML/PDF. */
    public function qrCodeDataUri(): ?string
    {
        $data = $this->qrData();

        if (! $data) {
            return null;
        }

        $writer = new \BaconQrCode\Writer(new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(240, 0),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd,
        ));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($data));
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['pending', 'authorized']);
    }

    /**
     * Cancelamento na SEFAZ só se aplica a nota já autorizada — "pending" ainda está
     * em processamento assíncrono na Focus/SEFAZ, cancelar nesse estado só rende um
     * erro genérico da API em vez de deixar claro que é preciso esperar a autorização.
     */
    public function isCancellable(): bool
    {
        return $this->status === 'authorized';
    }
}
