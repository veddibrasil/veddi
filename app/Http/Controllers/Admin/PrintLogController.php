<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BranchPrinter;
use App\Models\PrintLog;
use App\Services\Printing\PrintMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Registro de impressão: o navegador avisa cada envio ao QZ Tray (pdv-printer.js,
 * sendToPrinter), de qualquer origem. Pedido, via e filial são conferidos no servidor pela
 * empresa atual; o que vem do navegador só aponta qual é.
 */
class PrintLogController extends Controller
{
    public function store(Request $request, PrintMonitor $monitor): JsonResponse
    {
        abort_unless(app()->bound('current.company'), 403);

        $data = $request->validate([
            'agent' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'source' => ['required', 'string', 'in:'.implode(',', PrintLog::SOURCES)],
            'outcome' => ['required', 'string', 'in:sent,failed'],
            'print_job_id' => ['nullable', 'integer'],
            'order_id' => ['nullable', 'integer'],
            'printer_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'station' => ['nullable', 'string', 'in:'.implode(',', BranchPrinter::STATIONS)],
            'printer' => ['nullable', 'string', 'max:200'],
            'error' => ['nullable', 'string', 'max:1000'],
        ]);

        $log = $monitor->record(app('current.company'), $request->user(), $data['agent'], $data);

        return response()->json(['ok' => $log !== null], $log ? 201 : 403);
    }
}
