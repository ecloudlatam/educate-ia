@extends('layout')
@section('content')
<x-filament::section>
    <x-slot name="heading">{{ $exam->title }}</x-slot>
    <p>Evaluación oral · 60 segundos por pregunta · Entrada hasta {{ now()->setTimestamp($link->expires_at)->timezone('America/Guayaquil')->format('d/m/Y H:i') }} (Ecuador continental)</p>
    <div style="padding:1rem;background:#edf8f5;border-radius:12px;margin:1rem 0">
        <strong>Antes de empezar</strong>
        <p>Prueba el micrófono y el temporizador con una pregunta de ejemplo. No cuenta como intento ni recibe una nota.</p>
        <x-filament::button tag="a" :href="route('practice.demo',$token)">Probar llamada</x-filament::button>
    </div>
    <h2>Evaluación oficial</h2>
    <form method="post">
        @csrf
        <label>Cédula ecuatoriana
            <x-filament::input.wrapper><x-filament::input name="cedula" inputmode="numeric" autocomplete="off" pattern="[0-9]{10}" maxlength="10" required /></x-filament::input.wrapper>
        </label>
        <label><input type="checkbox" style="width:auto" required name="consent" value="1"> Autorizo consultar mi nombre en EcuadorAPI y asociarlo a este intento. ElevenLabs procesa y transcribe la llamada para sugerir una nota que revisará el docente. La cámara se analiza para avisar de cambios de encuadre.</label>
        <x-filament::button type="submit">Ingresar a la evaluación</x-filament::button>
    </form>
</x-filament::section>
@endsection
