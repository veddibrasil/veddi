<div class="space-y-6">
    <x-admin.unsaved-guard
        :save="['createQuote', 'saveSupplierPhone']"
        :dirty-on="['addLine', 'removeLine']"
        :ignore="['branchId', 'selectedQuoteId', 'showPhoneModal']"
    />
    <x-admin.page-header
        title="Cotações de compra"
        description="Envie a mesma lista para 2 ou 3 fornecedores, compare preços e converta os vencedores em entradas de estoque."
        :back-route="route('admin.stock.shopping')"
        back-label="Voltar para a Lista de compras"
    />

    <x-admin.stock-nav current="quotes" />

    @if (session('status'))
        <x-admin.alert variant="success">
            {{ session('status') }}
            @if (session('drafts_link'))
                <a href="{{ route('admin.stock.entries', ['status' => 'draft']) }}" wire:navigate class="ml-1 font-semibold underline">Ver rascunhos em Entradas</a>
            @endif
        </x-admin.alert>
    @endif
    @if (session('error'))
        <x-admin.alert variant="danger">{{ session('error') }}</x-admin.alert>
    @endif

    @if ($canReceive)
        <form wire:submit="createQuote" class="rounded-xl border border-zinc-200 bg-white p-5 space-y-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Nova cotação</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                @if ($branches->count() > 1)
                    <flux:select wire:model.live="branchId" label="Filial">
                        @foreach ($branches as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </flux:select>
                @endif
                <flux:input wire:model="title" label="Título" required />
                <flux:input wire:model="expiresInDays" type="number" min="1" max="30" inputmode="numeric" label="Link válido por (dias)" required />
            </div>

            <fieldset>
                <legend class="mb-1 text-sm font-medium">Fornecedores convidados</legend>
                <p class="mb-2 text-xs text-zinc-500 dark:text-zinc-400">Cada um recebe um link próprio e só enxerga a própria proposta.</p>
                @if ($suppliers->isEmpty())
                    <p class="rounded-lg border border-dashed border-zinc-300 px-3 py-3 text-sm text-zinc-600 dark:border-zinc-600 dark:text-zinc-300">
                        Nenhum fornecedor cadastrado.
                        <a href="{{ route('admin.stock.suppliers') }}" wire:navigate class="font-medium text-brand-700 underline dark:text-brand-300">Cadastre um fornecedor</a> para convidar.
                    </p>
                @else
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($suppliers as $s)
                            <label wire:key="quote-sup-{{ $s->id }}" class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-zinc-200 px-3 py-2 text-sm has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50 dark:border-zinc-700 dark:has-[:checked]:bg-brand-900/20">
                                <input type="checkbox" wire:model="selectedSupplierIds" value="{{ $s->id }}" class="size-4 rounded border-zinc-300 text-brand-600" />
                                <span class="min-w-0 break-words">{{ $s->name }}</span>
                            </label>
                        @endforeach
                    </div>
                @endif
                @error('selectedSupplierIds') <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </fieldset>

            <div class="space-y-2">
                <p class="text-sm font-medium">Itens a cotar</p>
                @if ($stockItems->isEmpty())
                    <p class="rounded-lg border border-dashed border-zinc-300 px-3 py-3 text-sm text-zinc-600 dark:border-zinc-600 dark:text-zinc-300">
                        Nenhum insumo cadastrado. <a href="{{ route('admin.stock.index') }}" wire:navigate class="font-medium text-brand-700 underline dark:text-brand-300">Cadastre os insumos</a> para cotar.
                    </p>
                @endif
                @foreach ($quoteLines as $idx => $line)
                    <div class="grid items-start gap-2 sm:grid-cols-[1fr_9rem_auto]" wire:key="qline-{{ $idx }}">
                        <div>
                            <flux:select wire:model="quoteLines.{{ $idx }}.stock_item_id" aria-label="Insumo da linha {{ $idx + 1 }}">
                                <option value="">Escolha o insumo...</option>
                                @foreach ($stockItems as $si)
                                    <option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</option>
                                @endforeach
                            </flux:select>
                            @error("quoteLines.{$idx}.stock_item_id") <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <flux:input wire:model="quoteLines.{{ $idx }}.quantity" type="number" step="0.001" min="0.001" inputmode="decimal" placeholder="Qtd" aria-label="Quantidade da linha {{ $idx + 1 }}" />
                            @error("quoteLines.{$idx}.quantity") <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        <flux:button type="button" variant="ghost" icon="x-mark" wire:click="removeLine({{ $idx }})" wire:loading.attr="disabled" wire:target="removeLine({{ $idx }})" aria-label="Remover item {{ $idx + 1 }}" :disabled="count($quoteLines) < 2" />
                    </div>
                @endforeach
                <flux:button type="button" size="sm" variant="ghost" icon="plus" wire:click="addLine">Adicionar item</flux:button>
            </div>

            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createQuote">Gerar cotação e links</flux:button>
        </form>
    @endif

    @if ($quotes->count() > 1 || $quotes->hasPages())
        <div class="space-y-2">
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Cotações recentes">
                <span class="text-xs font-semibold uppercase text-zinc-500 dark:text-zinc-400">Recentes</span>
                @foreach ($quotes as $q)
                    <button type="button" wire:key="recent-quote-{{ $q->id }}" wire:click="selectQuote({{ $q->id }})" aria-pressed="{{ $activeQuote?->id === $q->id ? 'true' : 'false' }}"
                        class="min-h-9 max-sm:min-h-11 rounded-full border px-3 text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 {{ $activeQuote?->id === $q->id ? 'border-brand-600 bg-brand-50 font-semibold text-brand-800 dark:bg-brand-900/30 dark:text-brand-200' : 'border-zinc-300 text-zinc-700 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800' }}">
                        {{ $q->title }}
                    </button>
                @endforeach
            </div>
            @if ($quotes->hasPages())
                <div>{{ $quotes->links() }}</div>
            @endif
        </div>
    @endif

    @if ($activeQuote)
        @php
            $respondedCount = $activeQuote->invites->whereNotNull('responded_at')->count();
            $isConverted = $activeQuote->status === 'converted';
            $isClosed = $activeQuote->status === 'closed';
            $isCancelled = $activeQuote->status === 'cancelled';
            $isExpired = ! $isConverted && ! $isClosed && ! $isCancelled && $activeQuote->expires_at?->isPast();
            $isOpenForSuppliers = ! $isConverted && ! $isClosed && ! $isCancelled && ! $isExpired;
            $totals = $comparison['totals_by_invite'] ?? [];
            $bestInviteId = $comparison['best_invite_id'] ?? null;
            $coverage = $comparison['coverage_by_invite'] ?? [];
            $itemCount = $activeQuote->items->count();
        @endphp
        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="text-base font-semibold break-words">{{ $activeQuote->title }}</h2>
                    <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-zinc-600 dark:text-zinc-400">
                        <span class="inline-flex items-center rounded-full px-2 py-0.5 font-medium {{ $isConverted ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : ($isCancelled ? 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300' : ($isClosed || $isExpired ? 'bg-zinc-200 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-200' : 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300')) }}">
                            {{ $isConverted ? 'Convertida em entrada' : ($isCancelled ? 'Cancelada' : ($isClosed ? 'Encerrada' : ($isExpired ? 'Link expirado' : 'Aguardando respostas'))) }}
                        </span>
                        <span>{{ $respondedCount }} de {{ $activeQuote->invites->count() }} responderam</span>
                        <span>· Link válido até {{ $activeQuote->expires_at?->format('d/m/Y H:i') }}</span>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button variant="ghost" size="sm" icon="arrow-down-tray" wire:click="exportCsv({{ $activeQuote->id }})" wire:loading.attr="disabled" wire:target="exportCsv({{ $activeQuote->id }})">
                        <span wire:loading.remove wire:target="exportCsv({{ $activeQuote->id }})">Exportar CSV</span>
                        <span wire:loading wire:target="exportCsv({{ $activeQuote->id }})">Exportando...</span>
                    </flux:button>
                    @if ($canReceive && ! $isConverted)
                        @if ($isClosed || $isCancelled || $isExpired)
                            <flux:button variant="outline" size="sm" wire:click="reopenQuote({{ $activeQuote->id }})" wire:loading.attr="disabled" wire:target="reopenQuote({{ $activeQuote->id }})">
                                Reabrir cotação
                            </flux:button>
                        @else
                            <flux:button variant="ghost" size="sm" wire:click="closeQuote({{ $activeQuote->id }})" wire:loading.attr="disabled" wire:target="closeQuote({{ $activeQuote->id }})">
                                Encerrar
                            </flux:button>
                            <flux:button variant="ghost" size="sm" class="!text-red-600 dark:!text-red-400" wire:click="cancelQuote({{ $activeQuote->id }})"
                                wire:confirm="Cancelar esta cotação? Os fornecedores não poderão mais responder pelo link."
                                data-confirm-title="Cancelar cotação?"
                                data-confirm-action="Cancelar cotação"
                                data-confirm-variant="danger"
                                wire:loading.attr="disabled" wire:target="cancelQuote({{ $activeQuote->id }})">
                                Cancelar
                            </flux:button>
                        @endif
                        @if (! $isCancelled)
                            @if ($bestInviteId)
                                <flux:button variant="primary" size="sm" wire:click="convertToSupplier({{ $activeQuote->id }}, {{ $bestInviteId }})"
                                    wire:confirm="Gerar uma entrada em rascunho com todos os itens do fornecedor de menor total?"
                                    data-confirm-title="Fechar com o menor total?"
                                    data-confirm-action="Gerar entrada"
                                    data-confirm-variant="primary"
                                    wire:loading.attr="disabled" wire:target="convertToSupplier,convertBestToEntries">
                                    Fechar com o menor total
                                </flux:button>
                            @endif
                            <flux:button variant="{{ $bestInviteId ? 'ghost' : 'primary' }}" size="sm" wire:click="convertBestToEntries({{ $activeQuote->id }})"
                                wire:confirm="Gerar entradas em rascunho dividindo cada item pelo fornecedor de menor preço?"
                                data-confirm-title="Gerar entradas dos menores preços?"
                                data-confirm-action="Gerar entradas"
                                data-confirm-variant="primary"
                                wire:loading.attr="disabled" wire:target="convertToSupplier,convertBestToEntries" :disabled="$respondedCount === 0">
                                Gerar entradas dos menores preços
                            </flux:button>
                        @endif
                    @endif
                </div>
            </div>

            @if ($respondedCount === 0)
                <p class="rounded-lg bg-zinc-50 px-3 py-2 text-sm text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">Envie os links abaixo. Quando o primeiro fornecedor responder, a comparação aparece aqui.</p>
            @endif

            <div class="space-y-2">
                <p class="text-xs font-semibold uppercase text-zinc-500 dark:text-zinc-400">Links individuais dos fornecedores</p>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach ($activeQuote->invites as $invite)
                        @php
                            $url = $invite->publicUrl();
                            $waNum = \App\Livewire\Admin\Stock\ShoppingList::whatsappNumber($invite->supplier?->phone);
                            $waText = "Olá! Segue o link para cotação de preços de {$company->name}: {$url}";
                        @endphp
                        <div class="rounded-lg border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700" wire:key="invite-{{ $invite->id }}">
                            <div class="font-medium break-words">{{ $invite->supplier?->name }}</div>
                            <div class="text-xs text-zinc-600 dark:text-zinc-400">
                                {{ $invite->responded_at ? 'Respondido em '.$invite->responded_at->format('d/m H:i') : 'Aguardando resposta' }}
                            </div>
                            @if ($url && $isOpenForSuppliers)
                                <div class="mt-2 flex flex-wrap gap-2" x-data="{ copied: false, copyError: false }">
                                    <button type="button" class="inline-flex min-h-9 max-sm:min-h-11 items-center gap-1 rounded-lg border border-zinc-300 px-3 text-xs font-medium hover:bg-zinc-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-zinc-600 dark:hover:bg-zinc-800"
                                        x-on:click="navigator.clipboard.writeText(@js($url)).then(() => { copied = true; copyError = false; setTimeout(() => copied = false, 2000) }).catch(() => { copyError = true; setTimeout(() => copyError = false, 3000) })">
                                        <span x-show="!copied && !copyError">Copiar link</span><span x-show="copied" x-cloak role="status">Link copiado</span><span x-show="copyError" x-cloak role="alert">Não foi possível copiar</span>
                                    </button>
                                    @if ($waNum)
                                        <a href="https://wa.me/{{ $waNum }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener noreferrer"
                                            class="inline-flex min-h-9 max-sm:min-h-11 items-center gap-1 rounded-lg border border-zinc-300 px-3 text-xs font-medium hover:bg-zinc-50 dark:border-zinc-600 dark:hover:bg-zinc-800">Enviar por WhatsApp</a>
                                    @elseif ($invite->supplier_id && ($canManageSuppliers ?? false))
                                        <flux:button size="xs" variant="ghost" icon="phone" wire:click="openSupplierPhoneModal({{ $invite->supplier_id }})">
                                            Adicionar WhatsApp
                                        </flux:button>
                                    @endif
                                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-9 max-sm:min-h-11 items-center rounded-lg px-2 text-xs font-medium text-brand-700 hover:underline dark:text-brand-300">Abrir página do fornecedor</a>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="table-stack w-full text-left text-sm">
                    <thead class="border-b bg-zinc-50 text-xs uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                        <tr>
                            <th scope="col" class="px-3 py-2">Item</th>
                            <th scope="col" class="px-3 py-2 text-right">Qtd</th>
                            @foreach ($activeQuote->invites as $inv)
                                <th scope="col" class="px-3 py-2 text-right">{{ $inv->supplier?->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                        @foreach ($activeQuote->items as $item)
                            @php $bestInvId = $comparison['best_price_by_item'][$item->id]['invite_id'] ?? null; @endphp
                            <tr wire:key="quote-item-{{ $item->id }}">
                                <td class="px-3 py-2 font-medium" data-label="Item">{{ $item->stockItem?->name }}</td>
                                <td class="px-3 py-2 num text-right" data-label="Qtd">{{ number_format((float) $item->quantity, 2, ',', '.') }} {{ $item->unit_name }}</td>
                                @foreach ($activeQuote->invites as $inv)
                                    @php $resp = $inv->responses->firstWhere('quote_item_id', $item->id); @endphp
                                    <td class="px-3 py-2 num text-right {{ $bestInvId === $inv->id ? 'font-bold text-emerald-700 dark:text-emerald-400' : '' }}" data-label="{{ $inv->supplier?->name }}">
                                        @if ($resp && $resp->available && $resp->unit_price_cents > 0)
                                            R$ {{ number_format($resp->unit_price_cents / 100, 2, ',', '.') }}@if ($bestInvId === $inv->id) <span class="text-xs font-semibold">· menor</span>@endif
                                        @elseif ($resp && ! $resp->available)
                                            <span class="text-zinc-600 dark:text-zinc-400">Indisponível</span>
                                        @else
                                            <span class="text-zinc-500">—</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t-2 border-zinc-200 bg-zinc-50/60 text-sm dark:border-zinc-700 dark:bg-zinc-800/30">
                        <tr>
                            <td class="px-3 py-2 font-semibold" data-label="Condições">Frete e prazo</td>
                            <td class="px-3 py-2"></td>
                            @foreach ($activeQuote->invites as $inv)
                                <td class="px-3 py-2 text-right text-xs" data-label="{{ $inv->supplier?->name }}">
                                    @if ($inv->responded_at)
                                        Frete R$ {{ number_format($inv->freight_cents / 100, 2, ',', '.') }}<br>
                                        {{ $inv->delivery_days !== null ? 'Entrega em '.$inv->delivery_days.' '.($inv->delivery_days === 1 ? 'dia' : 'dias') : 'Prazo não informado' }}
                                    @else
                                        <span class="text-zinc-500">—</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                        <tr>
                            <td class="px-3 py-2 font-semibold" data-label="Total">Total com frete</td>
                            <td class="px-3 py-2"></td>
                            @foreach ($activeQuote->invites as $inv)
                                <td class="px-3 py-2 num text-right font-semibold {{ $bestInviteId === $inv->id ? 'text-emerald-700 dark:text-emerald-400' : '' }}" data-label="{{ $inv->supplier?->name }}">
                                    @if (isset($totals[$inv->id]))
                                        R$ {{ number_format($totals[$inv->id] / 100, 2, ',', '.') }}
                                        @if (($coverage[$inv->id] ?? 0) < $itemCount)<span class="block text-xs font-normal text-amber-800 dark:text-amber-300">cobre {{ $coverage[$inv->id] ?? 0 }} de {{ $itemCount }} itens</span>@endif
                                        @if ($bestInviteId === $inv->id && count($totals) > 1)<span class="block text-xs">menor total</span>@endif
                                    @else
                                        <span class="font-normal text-zinc-500">—</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>

            @php $notes = $activeQuote->invites->filter(fn ($i) => filled($i->notes) || $i->responses->contains(fn ($r) => filled($r->brand_note))); @endphp
            @if ($notes->isNotEmpty())
                <div class="space-y-2">
                    <p class="text-xs font-semibold uppercase text-zinc-500 dark:text-zinc-400">Observações dos fornecedores</p>
                    @foreach ($notes as $inv)
                        <div wire:key="quote-note-{{ $inv->id }}" class="rounded-lg bg-zinc-50 px-3 py-2 text-sm dark:bg-zinc-800">
                            <p class="font-medium">{{ $inv->supplier?->name }}</p>
                            @if (filled($inv->notes))<p class="whitespace-pre-line text-zinc-700 dark:text-zinc-300">{{ $inv->notes }}</p>@endif
                            @foreach ($inv->responses->filter(fn ($r) => filled($r->brand_note)) as $r)
                                <p class="text-xs text-zinc-600 dark:text-zinc-400">{{ $activeQuote->items->firstWhere('id', $r->quote_item_id)?->stockItem?->name }}: {{ $r->brand_note }}</p>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @elseif (! $canReceive)
        <p class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-600 dark:border-zinc-600 dark:text-zinc-300">Nenhuma cotação criada para esta filial ainda.</p>
    @endif

    @if ($canManageSuppliers ?? false)
        <flux:modal wire:model.self="showPhoneModal" class="w-full max-w-sm">
            <div x-enter-next="$wire.saveSupplierPhone()" class="space-y-4">
                <div>
                    <flux:heading size="lg">WhatsApp do fornecedor</flux:heading>
                    <flux:subheading class="mt-1">Informe o número de <strong>{{ $phoneSupplierName }}</strong> para enviar o link de cotação em 1 clique.</flux:subheading>
                </div>

                <div>
                    <flux:input wire:model="phoneInput" label="Telefone / WhatsApp *" placeholder="(11) 99999-9999" />
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t dark:border-zinc-700">
                    <flux:button variant="ghost" wire:click="$set('showPhoneModal', false)">Cancelar</flux:button>
                    <flux:button variant="primary" wire:click="saveSupplierPhone" wire:loading.attr="disabled" wire:target="saveSupplierPhone">
                        Salvar número
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
