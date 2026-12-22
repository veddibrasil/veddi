<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Livewire\Admin\Stock\Index as StockProductsIndex;
use App\Livewire\Admin\Stock\Items as StockItemsIndex;
use App\Support\Modules\ModuleAccess;
use Illuminate\Http\Request;

class StockEntrypointController extends Controller
{
    public function __invoke(Request $request)
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = $request->user();
        $lockedBranchId = ($user && $company) ? $user->lockedBranchId($company) : null;
        $hasBranchSupplyModule = $lockedBranchId === null || app(ModuleAccess::class)->has($lockedBranchId, 'stock');

        $useSupplyItems = $company
            && $company->canUseSupplyStock()
            && $company->stock_module_enabled
            && $hasBranchSupplyModule
            && (
                $user?->isSuperAdmin()
                || $user?->hasPermission('supplies.view', $company)
                || $user?->hasPermission('supplies.manage', $company)
                || $user?->hasPermission('stock.view', $company)
            );

        $componentClass = $useSupplyItems ? StockItemsIndex::class : StockProductsIndex::class;
        $instance = app('livewire')->new($componentClass);

        return app()->call([$instance, '__invoke']);
    }
}
