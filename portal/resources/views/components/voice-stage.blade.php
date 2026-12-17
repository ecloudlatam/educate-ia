@props(['total'])
<div {{ $attributes->merge(['class' => 'voice-stage'.(isset($camera) ? ' voice-stage--camera' : '')]) }} data-total="{{ $total }}" data-phase="ready" wire:ignore>
    @isset($camera)
        <div class="voice-camera-column">
            {{ $camera }}
        </div>
    @endisset
    <div class="voice-dial">
        <canvas width="600" height="600" aria-hidden="true"></canvas>
        <svg viewBox="0 0 300 300" aria-hidden="true">
            <circle cx="150" cy="150" r="136" stroke="#264048"/>
            <circle cx="150" cy="150" r="136" class="voice-remaining" pathLength="60" stroke-dasharray="60" transform="rotate(-90 150 150)"/>
        </svg>
        <div>
            <strong role="timer" aria-label="Tiempo de respuesta" class="voice-clock">01:00</strong>
            <span class="voice-caption">Por pregunta</span>
        </div>
    </div>
    <div class="voice-copy">
        <div class="voice-summary">
            <span class="voice-phase" role="status">Listo para iniciar</span>
            <span class="voice-position">{{ $total }} {{ $total === 1 ? 'pregunta' : 'preguntas' }}</span>
        </div>
        <div class="voice-steps" aria-hidden="true">
            @for ($i=0; $i<$total; $i++)<i></i>@endfor
        </div>
        {{ $slot }}
    </div>
</div>
