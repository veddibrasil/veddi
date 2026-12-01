{{-- Barra superior do totem. Variáveis vêm da view pai: $company, $logoMark, $stepNumber, $stepLabels, $withRestart, $step. --}}
<header class="k-top">
    <div class="k-logo">{{ $logoMark() }}<span>{{ $company->name }}</span></div>
    @if ($stepNumber > 0)
        <div class="k-steps" aria-label="Progresso">
            <span class="compact on">Passo {{ $stepNumber }} de 5 · {{ $stepLabels[$stepNumber - 1] }}</span>
            @foreach ($stepLabels as $i => $label)
                @php($n = $i + 1)
                <span class="full {{ $n < $stepNumber ? 'done' : ($n === $stepNumber ? 'on' : '') }}" @if ($n === $stepNumber) aria-current="step" @endif>{{ $n < $stepNumber ? '✓ ' : '' }}{{ $label }}</span>
            @endforeach
        </div>
    @endif
    @if ($withRestart)
        <button type="button" class="k-btn sm ghost" wire:click="restart">Recomeçar</button>
    @else
        <span></span>
    @endif
</header>
