<?php

namespace App\Livewire\Admin\Branches;

use App\Models\Branch;
use App\Models\RestaurantTable;
use App\Services\Pdv\TableQrOrderService;
use App\Support\Pdv\FloorMapLayout;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RestaurantTables extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

    public Branch $branch;

    #[Locked]
    public bool $canSave = false;

    public string $newCount = '';

    /** Pedido pelo QR da mesa liberado para a empresa (flag + piloto + PDV). */
    #[Locked]
    public bool $qrAvailable = false;

    public bool $qrEnabled = false;

    public string $qrApproval = TableQrOrderService::APPROVAL_FIRST;

    /** Modo de exibição/edição do salão: lista ou mapa posicionado (M-PDV-1). */
    public string $viewMode = 'list';

    public ?int $editingTableId = null;

    public string $editZone = '';

    public int $editCapacity = 4;

    public string $editShape = 'square';

    public int $editPosX = 0;

    public int $editPosY = 0;

    public function mount(Branch $branch): void
    {
        $this->branch = $branch;

        $user = auth()->user();
        if ($user->isSuperAdmin()) {
            $this->canSave = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            abort_unless($branch->hasModule('pdv'), 403, 'O módulo PDV não está ativo nesta filial.');
            $this->canSave = $user->hasPermission('branches.update', $company);
            // Sem ver filiais a tela nem abre (antes abria em modo leitura pela URL).
            abort_unless($this->canSave || $user->hasPermission('branches.view', $company), 403);

            if ($user->isBranchScoped($company) && $user->branchIdForCompany($company) !== $branch->id) {
                abort(403);
            }
        }

        $company = app()->bound('current.company') ? app('current.company') : $branch->company;
        $this->qrAvailable = TableQrOrderService::enabledFor($company);
        $this->qrEnabled = (bool) $branch->table_qr_enabled;
        $this->qrApproval = in_array($branch->table_qr_approval, TableQrOrderService::APPROVAL_MODES, true)
            ? $branch->table_qr_approval
            : TableQrOrderService::APPROVAL_FIRST;
    }

    public function saveQrSettings(): void
    {
        $this->authorizeSave();
        abort_unless($this->qrAvailable && TableQrOrderService::enabledFor($this->branch->company), 404);

        $this->validate([
            'qrEnabled' => ['boolean'],
            'qrApproval' => ['required', Rule::in(TableQrOrderService::APPROVAL_MODES)],
        ], [], ['qrApproval' => 'Aprovação do garçom']);

        $this->branch->update([
            'table_qr_enabled' => $this->qrEnabled,
            'table_qr_approval' => $this->qrApproval,
        ]);

        session()->flash('status', 'Pedido pelo QR da mesa salvo.');
    }

    /** Troca o QR da mesa: o impresso antes para de abrir (foto do QR circulando, mesa trocada). */
    public function rotateQr(int $tableId): void
    {
        $this->authorizeSave();
        abort_unless($this->qrAvailable, 404);

        $table = $this->branch->restaurantTables()->findOrFail($tableId);
        app(TableQrOrderService::class)->rotateToken($table);

        session()->flash('status', "QR da mesa {$table->number} trocado. Imprima o novo cartão.");
    }

    public function generate(): void
    {
        $this->authorizeSave();

        $this->validate([
            'newCount' => ['required', 'integer', 'min:1', 'max:200'],
        ], [], ['newCount' => 'Quantidade de mesas']);

        $count = (int) $this->newCount;
        $existingNumbers = $this->branch->restaurantTables()->pluck('number');

        for ($number = 1; $number <= $count; $number++) {
            if ($existingNumbers->contains($number)) {
                continue;
            }

            RestaurantTable::create([
                'company_id' => $this->branch->company_id,
                'branch_id' => $this->branch->id,
                'number' => $number,
                'active' => true,
            ]);
        }

        $this->newCount = '';
        session()->flash('status', 'Mesas geradas com sucesso.');
        $this->returnToSetup($this->branch->id);
    }

    public function toggleActive(int $tableId): void
    {
        $this->authorizeSave();

        $table = $this->branch->restaurantTables()->findOrFail($tableId);
        $table->update(['active' => ! $table->active]);
    }

    public function selectTableForMap(int $tableId): void
    {
        $this->authorizeSave();
        $table = $this->branch->restaurantTables()->findOrFail($tableId);
        $this->editingTableId = $table->id;
        $this->editZone = (string) ($table->zone ?? 'Salão');
        $this->editCapacity = (int) ($table->capacity ?: 4);
        $this->editShape = in_array($table->shape, ['square', 'round', 'rect'], true) ? $table->shape : 'square';
        $this->editPosX = (int) ($table->pos_x ?? 0);
        $this->editPosY = (int) ($table->pos_y ?? 0);
    }

    public function saveTableMeta(): void
    {
        $this->authorizeSave();
        if (! $this->editingTableId) {
            return;
        }

        $validated = $this->validate([
            'editZone' => ['nullable', 'string', 'max:60'],
            'editCapacity' => ['required', 'integer', 'min:1', 'max:50'],
            'editShape' => ['required', Rule::in(['square', 'round', 'rect'])],
            'editPosX' => ['required', 'integer', 'min:0', 'max:2000'],
            'editPosY' => ['required', 'integer', 'min:0', 'max:2000'],
        ]);

        $table = $this->branch->restaurantTables()->findOrFail($this->editingTableId);
        $table->update([
            'zone' => trim((string) $validated['editZone']) ?: null,
            'capacity' => $validated['editCapacity'],
            'shape' => $validated['editShape'],
            'pos_x' => $validated['editPosX'],
            'pos_y' => $validated['editPosY'],
        ]);

        $this->editingTableId = null;
        session()->flash('status', "Posição da mesa {$table->number} salva no mapa do salão.");
    }

    /**
     * Salva coordenadas em lote vindas do editor drag-and-drop do mapa do salão.
     *
     * @param  array<int, array{id: int, pos_x: int, pos_y: int}>  $positions
     */
    public function saveMapPositions(array $positions): void
    {
        $this->authorizeSave();

        $allowedIds = $this->branch->restaurantTables()->pluck('id')->all();
        foreach ($positions as $pos) {
            $id = (int) ($pos['id'] ?? 0);
            if (! in_array($id, $allowedIds, true)) {
                continue;
            }
            $x = max(0, min(2000, (int) ($pos['pos_x'] ?? 0)));
            $y = max(0, min(2000, (int) ($pos['pos_y'] ?? 0)));
            RestaurantTable::query()
                ->where('company_id', $this->branch->company_id)
                ->where('branch_id', $this->branch->id)
                ->whereKey($id)
                ->update(['pos_x' => $x, 'pos_y' => $y]);
        }

        session()->flash('status', 'Layout do mapa do salão salvo.');
    }

    /**
     * Salva o layout inteiro do editor do mapa (posição, formato, zona e lugares), só das mesas desta filial.
     *
     * @param  array<int, array{id: int, pos_x: int, pos_y: int, shape?: string, zone?: ?string, capacity?: int}>  $items
     */
    public function saveMapLayout(array $items): void
    {
        $this->authorizeSave();
        abort_unless(config('pdv.floor_map_enabled', true), 404);

        $allowedIds = $this->branch->restaurantTables()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $saved = 0;

        foreach (array_slice($items, 0, 500) as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (! in_array($id, $allowedIds, true)) {
                continue;
            }

            $shape = in_array($item['shape'] ?? null, ['square', 'round', 'rect'], true) ? $item['shape'] : 'square';
            $zone = is_string($item['zone'] ?? null) ? mb_substr(trim($item['zone']), 0, 60) : '';

            RestaurantTable::query()
                ->where('company_id', $this->branch->company_id)
                ->where('branch_id', $this->branch->id)
                ->whereKey($id)
                ->update([
                    'pos_x' => FloorMapLayout::clamp($item['pos_x'] ?? 0),
                    'pos_y' => FloorMapLayout::clamp($item['pos_y'] ?? 0),
                    'shape' => $shape,
                    'zone' => $zone !== '' ? $zone : null,
                    'capacity' => max(1, min(50, (int) ($item['capacity'] ?? 4))),
                ]);
            $saved++;
        }

        session()->flash('status', $saved === 1 ? 'Layout do mapa do salão salvo (1 mesa).' : "Layout do mapa do salão salvo ({$saved} mesas).");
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

    /** @return array{items: list<array<string, mixed>>, width: int, height: int, positioned: bool} */
    public function getMapProperty(): array
    {
        $tables = $this->tables->where('active', true)->values();
        $layout = FloorMapLayout::arrange($tables);
        $byId = $tables->keyBy('id');

        $layout['items'] = array_map(function (array $i) use ($byId) {
            $t = $byId[$i['id']];

            return $i + [
                'number' => (string) $t->number,
                'zone' => (string) ($t->zone ?? ''),
                'capacity' => (int) ($t->capacity ?: 4),
                'shape' => in_array($t->shape, ['square', 'round', 'rect'], true) ? $t->shape : 'square',
            ];
        }, $layout['items']);

        return $layout;
    }

    public function getTablesProperty()
    {
        return $this->branch->restaurantTables()->orderBy('number')->get();
    }

    public function render()
    {
        return view('livewire.admin.branches.restaurant-tables')
            ->layout('layouts.app', ['title' => 'Mesas e comandas — '.$this->branch->name]);
    }
}
