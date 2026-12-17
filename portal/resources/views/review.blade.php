@extends('layout')
@section('content')
<a href="{{ route('dashboard') }}">Volver al panel</a>
<h1>{{ $attempt->title }}</h1>
<p>{{ $attempt->name }}</p>
<x-filament::section>
    <x-slot name="heading">Rúbrica</x-slot><pre>{{ $attempt->rubric }}</pre>
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Respuestas</x-slot>
    @php($questions = json_decode($attempt->questions, true))
    @foreach ($answers as $answer)
        <h3>{{ $questions[$answer->position] }}</h3>
        <pre>{{ $answer->transcript ?? 'Transcripción pendiente.' }}</pre>
    @endforeach
    @if ($attempt->finished_at)
        <form method="post" action="{{ route('attempts.transcript', $attempt->id) }}">@csrf <x-filament::button type="submit">Actualizar transcripciones</x-filament::button></form>
    @endif
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Avisos de cámara</x-slot>
    <ul>@forelse ($warnings as $warning)
        <li>{{ date('H:i:s', $warning->observed_at) }} · {{ match($warning->kind){'out_of_frame'=>'Fuera de encuadre','movement'=>'Cambio de posición','camera_off'=>'Cámara interrumpida',default=>'Más de una persona'} }}</li>
    @empty <li>Sin avisos registrados.</li> @endforelse</ul>
</x-filament::section>
@if ($attempt->finished_at)
<x-filament::section>
    <form method="post" action="{{ route('attempts.grade', $attempt->id) }}">
        @csrf
        <label>Nota sobre 100 <x-filament::input.wrapper><x-filament::input type="number" min="0" max="100" name="grade" :value="$attempt->grade" required /></x-filament::input.wrapper></label>
        <label>Observaciones <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="feedback">{{ $attempt->feedback }}</textarea></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Guardar calificación</x-filament::button>
    </form>
</x-filament::section>
@endif
@endsection
