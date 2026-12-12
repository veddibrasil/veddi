<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FinanceAccountingPackage;
use Illuminate\Support\Facades\Storage;

class FinanceAccountingPackageController extends Controller
{
    public function __invoke(int $package)
    {
        $company = app('current.company');
        $user = auth()->user();

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.export', $company), 403);

        // Escopo da empresa atual: pacote de outra empresa responde 404.
        $package = FinanceAccountingPackage::where('company_id', $company->id)->findOrFail($package);
        abort_unless($package->isReady() && Storage::disk('local')->exists($package->path), 404);

        return Storage::disk('local')->download($package->path, $package->filename(), [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
