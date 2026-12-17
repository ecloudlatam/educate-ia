@extends('layout')
@section('content')
<x-filament::section>
    <x-slot name="heading">{{ $exam->title }}</x-slot>
    <p>Evaluación oral · 60 segundos por pregunta · Entrada hasta {{ now()->setTimestamp($link->expires_at)->timezone('America/Guayaquil')->format('d/m/Y H:i') }} (Ecuador continental)</p>
    <form method="post">
        @csrf
        <label>Cédula ecuatoriana
            <x-filament::input.wrapper><x-filament::input name="cedula" inputmode="numeric" autocomplete="off" pattern="[0-9]{10}" maxlength="10" required /></x-filament::input.wrapper>
        </label>
        <label><input type="checkbox" style="width:auto" required name="consent" value="1"> Autorizo consultar mi nombre en EcuadorAPI y asociarlo a este intento. La llamada se procesa con ElevenLabs y se analizan imágenes de la cámara para detectar cambios de encuadre.</label>
        <x-filament::button type="submit">Consultar y continuar</x-filament::button>
    </form>
</x-filament::section>
@endsection
