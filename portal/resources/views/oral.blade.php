@extends('layout')
@section('assets')
    @vite('resources/js/app.js')
@endsection
@section('content')
<div id="oral" data-base="{{ $base }}" data-verified="{{ $verified ? 'yes' : 'no' }}">
    <h1>{{ $exam->title }}</h1>
    <x-voice-stage :total="count(json_decode($exam->questions))">
        <div id="intro">
            <h2>Escenario</h2>
            <pre>{{ $exam->scenario }}</pre>
            <p>Activa la cámara y el micrófono. Tienes 60 segundos por pregunta. Cuando el agente te pida confirmar, di «sí» para avanzar o «no» para completar tu respuesta con el tiempo restante.</p>
            <p>@if($publicPractice)Cédula consultada.@else Al ingresar se verifica tu identidad. @endif Durante el examen se analizan imágenes de la cámara para avisarte si sales del encuadre o aparece otra persona.</p>
        </div>
        <div id="session" hidden>
            <h2 id="question"></h2>
            <video playsinline autoplay muted aria-label="Vista previa de tu cámara"></video>
            <p id="warning" class="warning" role="alert"></p>
        </div>
        <p id="status" role="status"></p>
        <div class="voice-controls">
            <x-filament::button type="button" id="verify">{{ $verified ? 'Abrir cámara y continuar' : 'Verificar identidad' }}</x-filament::button>
            <x-filament::button type="button" id="next" hidden>Iniciar examen</x-filament::button>
        </div>
    </x-voice-stage>
    <div id="liveness"></div>
</div>
@endsection
