{{-- Anel de tempo restante; usa o escopo Alpine kioskCountdown (left, label(), offset()). --}}
<div class="ring" role="timer" aria-label="Tempo restante">
    <svg viewBox="0 0 170 170" width="170" height="170" aria-hidden="true">
        <circle cx="85" cy="85" r="70" fill="none" stroke="var(--k-line)" stroke-width="14"/>
        <circle cx="85" cy="85" r="70" fill="none" stroke="var(--k-ink)" stroke-width="14" stroke-linecap="round" stroke-dasharray="439.82" x-bind:stroke-dashoffset="offset()"/>
    </svg>
    <b x-text="label()"></b>
</div>
