<?php

namespace App\Services\Fiscal;

use App\Models\CompanyFiscalConfig;
use App\Models\Product;
use App\Services\Supply\CompositeGtinLookup;
use App\Support\Fiscal\IbscbsNcmDefaults;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TaxSuggestionService
{
    /** @var array<int, string>|null */
    private ?array $monophasicPrefixes = null;

    public function suggest(string $name, ?string $barcode, ?string $category, CompanyFiscalConfig $config): ?TaxSuggestionDTO
    {
        $companyId = $config->company_id;
        $data = $barcode ? app(CompositeGtinLookup::class)->find($barcode, $companyId) : null;
        $source = 'gtin';
        $confidence = 'high';
        $reason = 'GTIN encontrado na Cosmos';
        if (! preg_match('/^\d{8}$/', $data['ncm'] ?? '')) {
            $source = 'company_history';
            $confidence = 'medium';
            $reason = 'Produto de mesmo nome em pedido com nota autorizada';
            $data = Product::where('company_id', $companyId)->where('name', trim($name))
                ->whereIn('id', DB::table('order_items')->join('fiscal_notes', 'fiscal_notes.order_id', '=', 'order_items.order_id')
                    ->where('fiscal_notes.company_id', $companyId)->where('fiscal_notes.branch_id', $config->branch_id)->where('fiscal_notes.status', 'authorized')->select('order_items.product_id'))
                ->whereNotNull('fiscal_data->ncm')->latest('updated_at')->first()?->fiscal_data;
            if (! preg_match('/^\d{8}$/', $data['ncm'] ?? '')) {
                $source = 'catalog';
                $confidence = 'low';
                $reason = 'Correspondência no catálogo por nome ou categoria';
                $data = [];
                foreach ([$name, $category] as $term) {
                    foreach (config('fiscal_ncm_catalog') as $label => $code) {
                        if (preg_match('/\b'.preg_quote($label, '/').'s?\b/i', Str::ascii((string) $term))) {
                            $data = ['ncm' => $code];
                            break 2;
                        }
                    }
                }
            }
        }
        if (empty($data['ncm'])) {
            return null;
        }
        $ncm = $data['ncm'];
        $fields = compact('ncm');
        if (preg_match('/^\d{7}$/', $data['cest'] ?? '')) {
            $fields['cest'] = $data['cest'];
        }
        // CEST sozinho não comprova substituição tributária.
        $st = ($data['cfop'] ?? null) === '5405';
        if (in_array($config->crt, [1, 2, 3, 4], true)) {
            $fields['cfop'] = $st ? '5405' : '5102';
            $fields['icms_situation'] = in_array($config->crt, [2, 3], true) ? ($st ? '60' : '00') : ($st ? '500' : '102');
        }
        $this->monophasicPrefixes ??= DB::table('tax_monophasic_ncm')->pluck('ncm_prefix')->all();
        if (Str::startsWith($ncm, $this->monophasicPrefixes)) {
            $fields['pis_situation'] = $fields['cofins_situation'] = '04';
            $reason .= '. NCM na lista de monofásicos';
        }
        $fields += Arr::only(IbscbsNcmDefaults::resolve($ncm) ?? [], ['ibs_cbs_cst', 'ibs_cbs_class_trib']);

        $state = $config->branch?->state;
        $regime = 'CRT '.$config->crt.($state ? ' · '.$state : '');

        return new TaxSuggestionDTO($fields, $confidence, $source, $reason.'. '.$regime.'. Confira regime, ST e revenda com a contabilidade.');
    }
}
