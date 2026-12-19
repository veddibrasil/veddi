<?php

namespace App\Http\Controllers;

use App\Livewire\Driver;
use App\Models\DeliveryRun;
use Illuminate\Http\Request;

class DriverLocationController
{
    public function __invoke(Request $request)
    {
        $driver = Driver::current();
        $data = $request->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180', 'run' => 'required|integer']);
        abort_unless(DeliveryRun::where('company_id', $driver->company_id)->where('branch_id', $driver->branch_id)->where('driver_id', $driver->id)->where('status', 'in_progress')->whereKey($data['run'])->exists(), 403);
        $driver->update(['last_lat' => $data['lat'], 'last_lng' => $data['lng'], 'last_location_at' => now()]);

        return response()->noContent();
    }
}
