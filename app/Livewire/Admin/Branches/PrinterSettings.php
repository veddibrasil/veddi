<?php

namespace App\Livewire\Admin\Branches;

use App\Contracts\PrinterServiceInterface;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\PrintJob;
use App\Services\Printing\PrintQueue;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PrinterSettings extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

    public Branch $branch;

    #[Locked]
    public bool $canSave = false;

    #[Locked]
    public ?int $editingId = null;

    public string $station = 'geral';

    public string $name = '';

    public string $connectionType = 'network';

    public string $ipAddress = '';

    public string $port = '9100';

    public string $printerName = '';

    public string $paperWidth = '80';

    /** Colunas por linha deste modelo; vazio = padrão da largura do papel. */
    public string $columns = '';

    public bool $autoPrint = false;

    /** Venda direta do PDV (sem comanda) sai nesta impressora. */
    public bool $printDirectSales = true;

    public bool $printFiscalNote = false;

    public bool $active = true;

    public ?int $testResultFor = null;

    public ?bool $testResult = null;

    protected function rules(): array
    {
        return [
            'station' => ['required', 'in:'.implode(',', BranchPrinter::STATIONS)],
            'name' => ['nullable', 'string', 'max:100'],
            'connectionType' => ['required', 'in:'.implode(',', BranchPrinter::CONNECTION_TYPES)],
            'ipAddress' => ['required_if:connectionType,network', 'nullable', 'ip'],
            'port' => ['required_if:connectionType,network', 'nullable', 'integer', 'between:1,65535'],
            'printerName' => ['required_if:connectionType,usb', 'nullable', 'string', 'max:150'],
            'paperWidth' => ['required', 'in:58,80'],
            'columns' => ['nullable', 'in:'.implode(',', BranchPrinter::COLUMN_OPTIONS)],
            'autoPrint' => ['boolean'],
            'printDirectSales' => ['boolean'],
            'printFiscalNote' => ['boolean'],
            'active' => ['boolean'],
        ];
    }

    protected function messages(): array
    {
        return [
            'ipAddress.required_if' => 'Informe o endereço IP da impressora.',
            'ipAddress.ip' => 'Informe um endereço IP válido.',
            'port.required_if' => 'Informe a porta da impressora.',
            'printerName.required_if' => 'Informe o nome da impressora exatamente como aparece no sistema operacional.',
        ];
    }

    public function mount(Branch $branch): void
    {
        $this->branch = $branch;

        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            $this->canSave = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            $this->canSave = $user->hasPermission('branches.update', $company);
            // Sem ver filiais a tela nem abre (antes abria em modo leitura pela URL).
            abort_unless($this->canSave || $user->hasPermission('branches.view', $company), 403);

            if ($user->isBranchScoped($company) && $user->branchIdForCompany($company) !== $branch->id) {
                abort(403);
            }
        }

        $this->resetForm();
    }

    public function getPrintersProperty(): Collection
    {
        // Ordena pela posição em STATIONS via PHP (não orderByRaw com FIELD()) porque
        // os testes rodam em sqlite, que não tem essa função — só existe no MySQL.
        $order = array_flip(BranchPrinter::STATIONS);

        return $this->branch->printers()->get()
            ->sortBy(fn (BranchPrinter $printer) => $order[$printer->station] ?? 999)
            ->values();
    }

    public function getAvailableStationsProperty(): array
    {
        $used = $this->branch->printers()
            ->when($this->editingId, fn ($query) => $query->where('id', '!=', $this->editingId))
            ->pluck('station')
            ->all();

        return array_values(array_diff(BranchPrinter::STATIONS, $used));
    }

    public function edit(int $printerId): void
    {
        $this->authorizeSave();

        $printer = $this->branch->printers()->findOrFail($printerId);

        $this->editingId = $printer->id;
        $this->station = $printer->station;
        $this->name = $printer->name ?? '';
        $this->connectionType = $printer->connection_type;
        $this->ipAddress = $printer->ip_address ?? '';
        $this->port = (string) $printer->port;
        $this->printerName = $printer->printer_name ?? '';
        $this->paperWidth = (string) $printer->paper_width;
        $this->columns = (string) ($printer->columns ?? '');
        $this->autoPrint = $printer->auto_print;
        $this->printDirectSales = $printer->print_direct_sales;
        $this->printFiscalNote = $printer->print_fiscal_note;
        $this->active = $printer->active;
        $this->testResult = null;
    }

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->station = $this->availableStations[0] ?? 'geral';
        $this->name = '';
        $this->connectionType = 'network';
        $this->ipAddress = '';
        $this->port = '9100';
        $this->printerName = '';
        $this->paperWidth = '80';
        $this->columns = '';
        $this->autoPrint = false;
        $this->printDirectSales = true;
        $this->printFiscalNote = false;
        $this->active = true;
        $this->testResult = null;
        $this->resetErrorBag();
    }

    public function testConnection(): void
    {
        $this->authorizeSave();
        // Teste de conexão só faz sentido pra impressora de rede — USB fala com o
        // navegador do caixa via driver do SO, o backend não alcança de jeito nenhum.
        abort_if($this->connectionType === 'usb', 422);

        $this->validate($this->rules(), $this->messages());

        $printer = new BranchPrinter([
            'ip_address' => $this->ipAddress,
            'port' => (int) $this->port,
        ]);

        $this->testResultFor = $this->editingId;
        $this->testResult = app(PrinterServiceInterface::class)->testConnection($printer);
    }

    public function save(): void
    {
        $this->authorizeSave();

        $this->validate($this->rules(), $this->messages());

        $isUsb = $this->connectionType === 'usb';

        BranchPrinter::updateOrCreate(
            ['branch_id' => $this->branch->id, 'station' => $this->station],
            [
                'company_id' => $this->branch->company_id,
                'name' => $this->name !== '' ? $this->name : null,
                'connection_type' => $this->connectionType,
                'ip_address' => $isUsb ? null : $this->ipAddress,
                // port não é nullable no schema (tem default 9100) — pra USB o valor
                // fica sem uso, só não pode ser NULL.
                'port' => $isUsb ? 9100 : (int) $this->port,
                'printer_name' => $isUsb ? $this->printerName : null,
                'paper_width' => (int) $this->paperWidth,
                'columns' => $this->columns !== '' ? (int) $this->columns : null,
                'auto_print' => $this->autoPrint,
                'print_direct_sales' => $this->printDirectSales,
                'print_fiscal_note' => $this->printFiscalNote,
                'active' => $this->active,
            ]
        );

        session()->flash('status', 'Impressora salva.');
        $this->resetForm();
        $this->returnToSetup($this->branch->id);
    }

    /**
     * Últimas vias da fila de impressão desta filial (status, onde saiu, erro).
     *
     * @return Collection<int, PrintJob>
     */
    public function getRecentPrintJobsProperty(): Collection
    {
        return PrintJob::query()
            ->where('branch_id', $this->branch->id)
            ->with('order:id,order_number')
            ->latest('id')
            ->limit(30)
            ->get();
    }

    /** Impressoras desta filial pro painel "Este computador" (print-agent.js decide o que imprime aqui). */
    public function getComputerPrintersProperty(): array
    {
        return $this->printers
            ->where('active', true)
            ->map(fn (BranchPrinter $printer) => [
                'station' => $printer->station,
                'label' => ucfirst($printer->station).($printer->name ? ' — '.$printer->name : ''),
                'connection_type' => $printer->connection_type,
                'name' => $printer->printer_name,
                'ip' => $printer->ip_address,
            ])
            ->values()
            ->all();
    }

    /** Via que falhou ou não saiu: entra de novo na fila (a tela com a impressora imprime). */
    public function reprint(int $printJobId): void
    {
        $this->authorizeSave();

        $job = PrintJob::query()->where('branch_id', $this->branch->id)->findOrFail($printJobId);

        $queued = app(PrintQueue::class)->queueReprint($job);

        session()->flash('status', $queued
            ? 'Via enviada de novo para a fila de impressão.'
            : 'Não foi possível reenviar: confira se a impressora da estação está ativa.');
    }

    public function delete(int $printerId): void
    {
        $this->authorizeSave();

        $this->branch->printers()->where('id', $printerId)->delete();

        if ($this->editingId === $printerId) {
            $this->resetForm();
        }

        session()->flash('status', 'Impressora removida.');
        $this->returnToSetup($this->branch->id);
    }

    /**
     * canSave vem do mount e só desenha a tela; quem grava é reconferido aqui (permissão do
     * papel e filial do gerente), sem confiar no estado que volta do navegador.
     */
    private function authorizeSave(): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless(
            $this->canSave
                && $company
                && (int) $this->branch->company_id === (int) $company->id
                && $user->hasPermission('branches.update', $company)
                && $user->canAccessBranch($company, $this->branch->id),
            403
        );
    }

    public function render()
    {
        return view('livewire.admin.branches.printer-settings')
            ->layout('layouts.app', ['title' => 'Impressoras — '.$this->branch->name]);
    }
}
