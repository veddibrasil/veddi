{{-- O Livewire exige uma tag raiz mesmo quando o cartão fica oculto. --}}
<div>
    @if(!$this->isComplete())
    <div class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700">

        {{-- Header --}}
        <div class="flex items-center justify-between mb-4">
            <div>
                <h2 class="font-semibold text-neutral-800 dark:text-neutral-100">
                    @if ($doneCount < count($steps))
                        Configure sua conta
                    @elseif ($incompleteBranches !== [] && $moduleSteps === [])
                        Configure suas filiais pendentes
                    @else
                        Configure seus módulos adquiridos
                    @endif
                </h2>
                <a href="{{ route('admin.setup') }}" class="tap text-sm font-semibold text-purple-600 hover:underline dark:text-purple-400">Abrir o guia de primeiros passos</a>
                @if ($doneCount < count($steps))
                    <p class="text-sm text-neutral-500 dark:text-neutral-400 mt-0.5">
                        {{ $doneCount }} de {{ count($steps) }} {{ count($steps) === 1 ? 'passo concluído' : 'passos concluídos' }}
                    </p>
                @endif
            </div>
            @if ($doneCount < count($steps))
                <span class="text-sm font-semibold text-purple-600 dark:text-purple-400">
                    {{ count($steps) ? round(($doneCount / count($steps)) * 100) : 0 }}%
                </span>
            @endif
        </div>

        @if ($doneCount < count($steps))
            {{-- Barra de progresso --}}
            <div class="w-full h-1.5 bg-neutral-100 dark:bg-zinc-700 rounded-full mb-5" role="progressbar" aria-label="Progresso dos primeiros passos" aria-valuemin="0" aria-valuemax="{{ count($steps) }}" aria-valuenow="{{ $doneCount }}">
                <div
                    class="h-1.5 rounded-full bg-purple-500 transition-all duration-500"
                    style="width: {{ count($steps) ? round(($doneCount / count($steps)) * 100) : 0 }}%"
                ></div>
            </div>

            {{-- Lista de passos obrigatórios --}}
            <ul class="space-y-4">
                @foreach($steps as $step)
                    <li class="flex items-start gap-4">
                        @if($step['done'])
                            <span class="mt-0.5 flex-shrink-0 w-5 h-5 rounded-full bg-green-100 dark:bg-green-900/40 flex items-center justify-center">
                                <svg class="w-3 h-3 text-green-600 dark:text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                                </svg>
                            </span>
                        @else
                            <span class="mt-0.5 flex-shrink-0 w-5 h-5 rounded-full border-2 border-neutral-400 dark:border-zinc-400" aria-hidden="true"></span>
                        @endif

                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-medium {{ $step['done'] ? 'text-neutral-500 dark:text-neutral-400 line-through' : 'text-neutral-800 dark:text-neutral-100' }}">
                                {{ $step['title'] }}
                            </p>
                            @if(!$step['done'])
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">{{ $step['description'] }}</p>
                            @endif
                        </div>

                        @if(!$step['done'])
                            <a href="{{ $step['actionRoute'] }}"
                               class="tap flex-shrink-0 text-xs font-semibold text-purple-600 hover:text-purple-700 dark:text-purple-400 dark:hover:text-purple-300 whitespace-nowrap hover:underline underline-offset-2">
                                {{ $step['actionLabel'] }} →
                            </a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($incompleteBranches !== [])
            <div class="{{ $doneCount < count($steps) ? 'mt-5 border-t border-neutral-100 pt-4 dark:border-zinc-700' : '' }} space-y-3">
                @if ($doneCount < count($steps) || $moduleSteps !== [])
                    <p class="text-xs font-semibold uppercase tracking-wide text-amber-700 dark:text-amber-300">Filiais pendentes</p>
                @endif
                <ul class="space-y-3">
                    @foreach ($incompleteBranches as $pendingBranch)
                        <li class="flex items-start gap-4">
                            <span class="mt-0.5 flex-shrink-0 w-5 h-5 rounded-full border-2 border-amber-500 dark:border-amber-400" aria-hidden="true"></span>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                    {{ $pendingBranch['name'] }}
                                    <span class="ml-1 text-xs font-normal text-neutral-500 dark:text-neutral-400">
                                        ({{ $pendingBranch['pendingCount'] }} {{ $pendingBranch['pendingCount'] === 1 ? 'passo pendente' : 'passos pendentes' }})
                                    </span>
                                </p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">{{ $pendingBranch['description'] }}</p>
                            </div>
                            <a href="{{ $pendingBranch['actionRoute'] }}"
                               class="tap flex-shrink-0 text-xs font-semibold text-purple-600 hover:text-purple-700 dark:text-purple-400 dark:hover:text-purple-300 whitespace-nowrap hover:underline underline-offset-2">
                                {{ $pendingBranch['actionLabel'] }} →
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($moduleSteps !== [])
            <div class="{{ ($doneCount < count($steps) || $incompleteBranches !== []) ? 'mt-5 border-t border-neutral-100 pt-4 dark:border-zinc-700' : '' }} space-y-3">
                @if ($doneCount < count($steps))
                    <p class="text-xs font-semibold uppercase tracking-wide text-purple-700 dark:text-purple-300">Módulos adquiridos</p>
                @endif
                <ul class="space-y-3">
                    @foreach ($moduleSteps as $modStep)
                        <li class="flex items-start gap-4">
                            <span class="mt-0.5 flex-shrink-0 w-5 h-5 rounded-full border-2 border-purple-500 dark:border-purple-400" aria-hidden="true"></span>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $modStep['title'] }}</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">{{ $modStep['description'] }}</p>
                            </div>
                            <a href="{{ $modStep['actionRoute'] }}"
                               class="tap flex-shrink-0 text-xs font-semibold text-purple-600 hover:text-purple-700 dark:text-purple-400 dark:hover:text-purple-300 whitespace-nowrap hover:underline underline-offset-2">
                                {{ $modStep['actionLabel'] }} →
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
    @endif
</div>
