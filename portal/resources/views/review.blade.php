@extends('layout')
@section('content')
<a href="{{ route('dashboard') }}">Volver al panel</a>
<h1>{{ $attempt->title }}</h1>
<p>{{ $attempt->name }}@if(!empty($attempt->participant_id)) · Cédula {{ $attempt->participant_id }}@endif</p>
@if(!empty($attempt->suspended_at))
<div role="alert" style="padding:1rem 1.25rem;background:#fef2f2;border:1px solid #fecaca;border-radius:12px;color:#991b1b;margin:1rem 0">
    <strong>Evaluación suspendida automáticamente</strong> · {{ date('d/m/Y H:i:s', $attempt->suspended_at) }}
    ({{ match($attempt->suspension_reason){'out_of_frame'=>'Fuera de encuadre','movement'=>'Cambio de posición o alejamiento','camera_off'=>'Cámara interrumpida',default=>'Más de una persona'} }})
</div>
@endif
<x-filament::section>
    <x-slot name="heading">Rúbrica</x-slot><pre>{{ $attempt->rubric }}</pre>
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Respuestas</x-slot>
    @php($questions = json_decode($attempt->questions, true))
    @php($expected = preg_split('/\R/u',trim($attempt->expected??'')))
    @foreach ($answers as $answer)
        <h3>{{ $questions[$answer->position] }}</h3>
        @if(filled($expected[$answer->position]??null) && $expected[$answer->position]!=='-')
            <p><strong>Respuesta esperada</strong> · {{ $expected[$answer->position] }}</p>
        @endif
        <p><strong>Respuesta oral</strong> · {{ match($answer->closed_by){'confirmed'=>'Confirmada','timeout'=>'Tiempo agotado',default=>'Turno registrado'} }}</p>
        <pre>{{ $answer->transcript === '' ? 'Sin respuesta transcrita.' : ($answer->transcript ?? 'Transcripción pendiente.') }}</pre>
    @endforeach
    @if ($attempt->finished_at)
        <form method="post" action="{{ route('attempts.transcript', $attempt->id) }}">@csrf <x-filament::button type="submit">Actualizar transcripciones</x-filament::button></form>
    @endif
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Avisos de cámara ({{ count($warnings) }})</x-slot>
    <ul>@forelse ($warnings as $warning)
        <li>{{ date('H:i:s', $warning->observed_at) }} · @if(!empty($warning->strike))Aviso {{ $warning->strike }} · @endif{{ match($warning->kind){'out_of_frame'=>'Fuera de encuadre','movement'=>'Cambio de posición o alejamiento','camera_off'=>'Cámara interrumpida',default=>'Más de una persona'} }}</li>
    @empty <li>Sin avisos registrados.</li> @endforelse</ul>
</x-filament::section>
@if ($attempt->finished_at)
<x-filament::section>
    @if($attempt->suggested_grade!==null)
        <h2>Nota sugerida · {{ $attempt->suggested_grade }}/100</h2>
        <pre>{{ $attempt->suggestion }}</pre>
        <p>Revisa las evidencias y confirma tu calificación. La sugerencia no se publica automáticamente.</p>
    @endif
    <form method="post" action="{{ route('attempts.grade', $attempt->id) }}">
        @csrf
        <label>Nota sobre 100 <x-filament::input.wrapper><x-filament::input type="number" min="0" max="100" name="grade" :value="$attempt->grade" required /></x-filament::input.wrapper></label>
        <label>Observaciones <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="feedback">{{ $attempt->feedback }}</textarea></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Guardar calificación</x-filament::button>
    </form>
</x-filament::section>
@endif
@endsection
