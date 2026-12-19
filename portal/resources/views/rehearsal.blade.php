@extends('layout')
@section('title', 'Simulación · '.$exam->title)
@section('assets')
    @vite('resources/js/app.js')
@endsection
@section('content')
@php($demo = $demo ?? false)
<header>
    <x-filament::link :href="$back">← {{ $demo ? 'Volver a la evaluación' : 'Volver a evaluaciones' }}</x-filament::link>
    <x-filament::badge>{{ $demo ? 'Sin calificación' : 'Ensayo privado' }}</x-filament::badge>
</header>
<h1>{{ $exam->title }}</h1>
<p>{{ $demo ? 'Esta prueba dura hasta un minuto y no cuenta como intento. Al terminar, vuelve al enlace para iniciar la evaluación.' : 'Ensaya las preguntas sin crear un enlace, registrar un intento ni asignar una nota.' }}</p>
<div id="rehearsal" data-demo="{{ (int)$demo }}" data-questions="{{ $exam->questions }}" data-voice="{{ $voiceUrl ?? route('rehearsal.voice',$exam->id) }}">
    <x-voice-stage :total="count(json_decode($exam->questions))">
        <div id="intro">
            <h2>{{ $demo ? 'Comprueba el audio' : 'Temario a evaluar' }}</h2>
            <pre>{{ $exam->syllabus }}</pre>
            <p id="mode"></p>
        </div>
        <div id="turn" hidden>
            <h2 id="prompt"></h2>
        </div>
        <p id="message" role="status"></p>
        <div class="voice-controls">
            <x-filament::button id="start" type="button">{{ $demo ? 'Iniciar llamada' : 'Iniciar vista previa' }}</x-filament::button>
            <x-filament::button id="switchMode" type="button" :hidden="$demo" class="secondary">Probar llamada</x-filament::button>
            <x-filament::button id="skip" type="button" hidden>Siguiente pregunta</x-filament::button>
            <x-filament::button id="stop" type="button" class="secondary" hidden>Finalizar ensayo</x-filament::button>
        </div>
    </x-voice-stage>
    @if($demo)
        <x-filament::button tag="a" :href="$back">Volver a la evaluación</x-filament::button>
    @else
    <x-filament::section>
        <x-slot name="heading">Guía de revisión</x-slot>
        <strong>Temario</strong><pre>{{ $exam->syllabus }}</pre>
        <strong>Rúbrica</strong><pre>{{ $exam->rubric }}</pre>
    </x-filament::section>
    @endif
</div>
@endsection
