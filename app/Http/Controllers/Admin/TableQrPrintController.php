<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\RestaurantTable;
use App\Services\Pdv\TableQrOrderService;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Folha para imprimir os QR Codes das mesas (um cartão por mesa ativa). Mesma autorização da tela
 * Mesas e comandas; o token do QR só sai por aqui e pela própria tela.
 */
class TableQrPrintController extends Controller
{
    public function __invoke(Request $request, Branch $branch, TableQrOrderService $service): View
    {
        $user = $request->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($company && (int) $branch->company_id === (int) $company->id, 404);
        abort_unless($user->hasPermission('branches.update', $company) || $user->hasPermission('branches.view', $company), 403);
        abort_if($user->isBranchScoped($company) && $user->branchIdForCompany($company) !== $branch->id, 403);
        abort_unless(TableQrOrderService::enabledFor($company) && $branch->hasModule('pdv'), 404);

        $tableId = $request->integer('mesa') ?: null;

        $tables = RestaurantTable::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('active', true)
            ->when($tableId, fn ($q) => $q->whereKey($tableId))
            ->orderBy('number')
            ->get();

        $writer = new Writer(new ImageRenderer(new RendererStyle(320, 1), new SvgImageBackEnd));

        $cards = $tables->map(function (RestaurantTable $table) use ($service, $writer) {
            $url = $service->url($table);

            return [
                'number' => $table->number,
                'svg' => 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($url)),
            ];
        });

        return view('admin.tables.qr-print', [
            'branch' => $branch,
            'company' => $company,
            'cards' => $cards,
            'enabled' => (bool) $branch->table_qr_enabled,
        ]);
    }
}
