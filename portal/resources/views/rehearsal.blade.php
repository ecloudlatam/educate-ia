@extends('layout')
@section('title', 'Simulación · '.$exam->title)
@section('assets')
    @vite('resources/js/app.js')
@endsection
@section('content')
<header>
    <x-filament::link :href="$back">← Volver a evaluaciones</x-filament::link>
    <x-filament::badge>Ensayo privado</x-filament::badge>
</header>
<h1>{{ $exam->title }}</h1>
<p>Ensaya las preguntas sin crear un enlace, registrar un intento ni asignar una nota.</p>
<div id="rehearsal" data-questions="{{ $exam->questions }}" data-voice="{{ route('rehearsal.voice',$exam->id) }}">
    <section>
        <h2>Escenario</h2>
        <pre>{{ $exam->scenario }}</pre>
        <p id="mode"></p>
        <div id="turn" hidden>
            <p id="progress"></p>
            <h2 id="prompt"></h2>
            <strong role="timer" id="clock"></strong>
        </div>
        <p id="message" role="status"></p>
        <div style="display:flex;gap:.75rem;flex-wrap:wrap">
            <x-filament::button id="start" type="button">Iniciar simulación</x-filament::button>
            <x-filament::button id="switchMode" type="button" color="gray">Probar llamada</x-filament::button>
            <x-filament::button id="skip" type="button" hidden>Siguiente pregunta</x-filament::button>
            <x-filament::button id="stop" type="button" color="danger" hidden>Finalizar ensayo</x-filament::button>
        </div>
    </section>
    <x-filament::section>
        <x-slot name="heading">Guía de revisión</x-slot>
        <strong>Temario</strong><pre>{{ $exam->syllabus }}</pre>
        <strong>Rúbrica</strong><pre>{{ $exam->rubric }}</pre>
    </x-filament::section>
</div>
@endsection
