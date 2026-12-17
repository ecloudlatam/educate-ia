@extends('layout')
@section('title', $exam->title.' · Evaluación oral')
@section('assets')
    @vite('resources/js/app.js')
@endsection
@section('content')
@php
    $strikes = (int) ($proctoring['strikes'] ?? 0);
    $maxStrikes = (int) ($proctoring['maxStrikes'] ?? 3);
    $suspended = (bool) ($proctoring['suspended'] ?? false);
    $suspensionReason = (string) ($proctoring['suspensionReason'] ?? '');
@endphp
<div
    id="oral"
    class="oral-shell"
    data-base="{{ $base }}"
    data-verified="{{ $verified ? 'yes' : 'no' }}"
    data-strikes="{{ $strikes }}"
    data-max-strikes="{{ $maxStrikes }}"
    data-suspended="{{ $suspended ? 'yes' : 'no' }}"
    data-suspension-reason="{{ $suspensionReason }}"
>
    <div id="proctoring-banner" class="proctoring-banner" data-level="{{ $suspended ? 'suspended' : 'idle' }}" role="alert" aria-live="assertive" @if(!$suspended) hidden @endif>
        <div class="proctoring-banner-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </div>
        <div class="proctoring-banner-copy">
            <strong id="proctoring-banner-title">
                @if($suspended)
                    Examen suspendido automáticamente ({{ $strikes }} de {{ $maxStrikes }} advertencias)
                @endif
            </strong>
            <p id="proctoring-banner-text">
                @if($suspended)
                    Se detectaron infracciones reiteradas de supervisión durante esta evaluación. El acceso con este enlace quedó suspendido.
                @endif
            </p>
        </div>
        <div class="proctoring-strikes" id="proctoring-banner-strikes" aria-label="Advertencias acumuladas">
            <span class="proctoring-strikes-label" id="proctoring-strikes-label">{{ $strikes }}/{{ $maxStrikes }}</span>
            <div class="proctoring-strikes-dots" id="proctoring-strikes-dots" aria-hidden="true">
                @for ($i = 1; $i <= $maxStrikes; $i++)
                    <span class="strike-dot {{ $i <= $strikes ? 'is-active' : '' }} {{ $i === $maxStrikes ? 'is-final' : '' }}"></span>
                @endfor
            </div>
        </div>
    </div>

    <header class="oral-header">
        <div>
            <div class="oral-eyebrow">
                <span class="oral-eyebrow-dot" aria-hidden="true"></span>
                <span>Evaluación oral supervisada</span>
            </div>
            <h1>{{ $exam->title }}</h1>
        </div>
        <div class="oral-header-meta">
            @if(!empty($participant))
                <span class="oral-meta-pill">
                    {{ $participant }}@if(!empty($participantId)) · {{ $participantId }}@endif
                </span>
            @endif
            <span class="oral-meta-pill oral-meta-pill--strikes" id="header-strikes-pill" data-level="{{ $suspended ? 'suspended' : ($strikes > 0 ? 'warn' : 'ok') }}">
                Avisos: <strong id="header-strikes-count">{{ $strikes }}/{{ $maxStrikes }}</strong>
            </span>
        </div>
    </header>

    <x-voice-stage :total="count(json_decode($exam->questions))" data-camera="idle">
        <x-slot:camera>
            <div class="camera-card" id="camera-card" data-detection="idle">
                <div class="camera-viewport">
                    <video playsinline autoplay muted aria-label="Vista previa de tu cámara"></video>
                    <canvas id="camera-overlay" class="camera-overlay" aria-hidden="true"></canvas>
                    <div class="camera-reticle" aria-hidden="true">
                        <i></i><i></i><i></i><i></i>
                    </div>
                    <div class="camera-hud-top">
                        <span class="camera-pill camera-pill--status" id="camera-detection-pill">
                            <span class="camera-dot" aria-hidden="true"></span>
                            <span id="camera-detection-text">Supervisión activa</span>
                        </span>
                        <span class="camera-pill camera-pill--count" id="camera-people-pill">Analizando…</span>
                    </div>
                    <div class="camera-state-overlay" id="camera-state-overlay" hidden>
                        <strong id="camera-state-title">Cámara interrumpida</strong>
                        <p id="camera-state-message">Reactiva tu cámara para continuar con la evaluación.</p>
                    </div>
                </div>
                <div class="camera-footer">
                    <span class="camera-footer-label">Seguimiento en tiempo real</span>
                    <span class="camera-footer-strikes" id="camera-strikes-text">Avisos: {{ $strikes }}/{{ $maxStrikes }}</span>
                </div>
            </div>
        </x-slot:camera>

        <div id="intro" @if($suspended) hidden @endif>
            <div class="oral-scenario-box">
                <span class="oral-box-kicker">Escenario</span>
                <pre>{{ $exam->scenario }}</pre>
            </div>
            <div class="oral-rules-inline">
                <span class="oral-box-kicker">Antes de activar la cámara</span>
                <ul>
                    <li>Permanece solo en un lugar tranquilo, bien iluminado y siempre centrado frente a la cámara.</li>
                    <li>Tienes 60 segundos por pregunta. Responde con claridad y confirma cuando el evaluador te lo pida.</li>
                    <li>No utilices teléfonos, libros, apuntes ni pantallas adicionales. Si aparecen en cámara, si sales del encuadre, aparece otra persona o se apaga la cámara, se registra una advertencia. A la <strong>{{ $maxStrikes }}.ª advertencia</strong> el examen se suspende automáticamente.</li>
                </ul>
            </div>
        </div>

        <div id="session" @if(!$suspended) hidden @endif>
            <h2 id="question">@if($suspended) Evaluación suspendida @endif</h2>
            <p id="warning" class="warning" role="alert"></p>
        </div>

        <p id="status" role="status">@if($suspended) Tu evaluación fue cerrada automáticamente tras acumular {{ $strikes }} de {{ $maxStrikes }} advertencias de supervisión. @endif</p>

        <div class="voice-controls">
            <x-filament::button type="button" id="verify" :hidden="$suspended">{{ $verified ? 'Abrir cámara y continuar' : 'Verificar identidad' }}</x-filament::button>
            <x-filament::button type="button" id="next" hidden>Iniciar examen</x-filament::button>
        </div>
    </x-voice-stage>
    <div id="liveness"></div>
</div>
@endsection
