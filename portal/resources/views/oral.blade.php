@extends('layout')
@section('assets')
    @vite('resources/js/app.js')
@endsection
@section('content')
<div id="oral" data-base="{{ $base }}" data-verified="{{ $verified ? 'yes' : 'no' }}">
    <h1>{{ $exam->title }}</h1>
    <p>{{ $exam->scenario }}</p>
    <p>Activa la cámara y el micrófono. Cada pregunta tiene 60 segundos para responder.</p>
    <p>@if($publicPractice)Cédula consultada.@else Al ingresar se verifica tu identidad. @endif Durante el examen se analizan imágenes de la cámara para avisarte si sales del encuadre o aparece otra persona.</p>
    <x-filament::button type="button" id="verify">{{ $verified ? 'Abrir cámara y continuar' : 'Verificar identidad' }}</x-filament::button>
    <div id="liveness"></div>
    <section id="session" hidden>
        <video playsinline autoplay muted aria-label="Vista previa de tu cámara"></video>
        <h2 id="question"></h2>
        <p id="timer" role="timer"></p>
        <p id="warning" class="warning" role="alert"></p>
        <x-filament::button type="button" id="next">Iniciar examen</x-filament::button>
    </section>
    <p id="status" role="status"></p>
</div>
@endsection
