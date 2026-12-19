@extends('layout')
@section('title', 'Resultado · '.$attempt->title)
@section('content')
@php($tz = 'America/Guayaquil')
<header style="margin-bottom:.75rem;flex-wrap:wrap">
    <a href="{{ \App\Filament\Academic\Results::getUrl(panel: auth()->user()->role) }}">← Volver a Resultados</a>
    <x-filament::button tag="a" icon="heroicon-o-arrow-down-tray" :href="route('attempts.pdf', $attempt->id)">Descargar informe PDF</x-filament::button>
</header>
<h1>{{ $attempt->title }}</h1>
<p>{{ $attempt->name }}@if(!empty($attempt->participant_id)) · Cédula {{ $attempt->participant_id }}@endif</p>
@if(!empty($attempt->suspended_at))
<div role="alert" style="padding:1rem 1.25rem;background:#fef2f2;border:1px solid #fecaca;border-radius:12px;color:#991b1b;margin:1rem 0">
    <strong>Evaluación suspendida automáticamente</strong> · {{ now()->setTimestamp($attempt->suspended_at)->timezone($tz)->format('d/m/Y H:i:s') }} (Ecuador)
    ({{ \App\Services\ProctoringTracker::LABELS[$attempt->suspension_reason] ?? 'Infracción de supervisión' }})
</div>
@endif
<p>{{ count($calls) }} {{ count($calls) === 1 ? 'llamada' : 'llamadas' }} · {{ count($answers) }} {{ count($answers) === 1 ? 'respuesta' : 'respuestas' }}</p>
@foreach ($calls as $start)
    <p>Llamada {{ $loop->iteration }} · {{ now()->setTimestamp($start)->timezone($tz)->format('d/m/Y H:i:s') }} (Ecuador)</p>
@endforeach
<x-filament::section>
    <x-slot name="heading">Resultado de la evaluación</x-slot>
    <div class="grid">
        <p><strong>Nota sugerida por la IA</strong> · {{ $attempt->suggested_grade !== null ? $attempt->suggested_grade.'/100' : 'Sin nota sugerida' }}</p>
        <p><strong>Nota definitiva</strong> · {{ $attempt->grade !== null ? $attempt->grade.'/100' : 'Sin confirmar' }}</p>
    </div>
    <h3>Observaciones de la IA</h3>
    <pre>{{ $attempt->suggestion ?: 'Todavía no hay observaciones para este intento.' }}</pre>
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Rúbrica</x-slot><pre>{{ $attempt->rubric }}</pre>
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Respuestas</x-slot>
    @php($questions = json_decode($attempt->questions, true))
    @php($expected = preg_split('/\R/u',trim($attempt->expected??'')))
    @forelse ($answers as $answer)
        <h3>{{ $answer->position + 1 }}. {{ $questions[$answer->position] ?? 'Pregunta no disponible' }}</h3>
        @if(filled($expected[$answer->position]??null) && $expected[$answer->position]!=='-')
            <p><strong>Respuesta esperada</strong> · {{ $expected[$answer->position] }}</p>
        @endif
        <p><strong>Respuesta oral</strong> · {{ match($answer->closed_by){'confirmed'=>'Confirmada','timeout'=>'Tiempo agotado','suspended'=>'Interrumpida por suspensión',default=>'Turno registrado'} }}</p>
        <pre>{{ $answer->transcript === '' ? 'Sin respuesta transcrita.' : ($answer->transcript ?? 'Transcripción pendiente.') }}</pre>
    @empty
        <p>Aún no se han registrado respuestas.</p>
    @endforelse
    @if ($attempt->finished_at)
        <form method="post" action="{{ route('attempts.transcript', $attempt->id) }}">@csrf <x-filament::button type="submit">Actualizar transcripciones</x-filament::button></form>
    @endif
</x-filament::section>
<x-filament::section>
    <x-slot name="heading">Avisos de cámara ({{ count($warnings) }})</x-slot>
    <ul>@forelse ($warnings as $warning)
        <li>{{ now()->setTimestamp($warning->observed_at)->timezone($tz)->format('H:i:s') }} (Ecuador) · @if(!empty($warning->strike))Aviso {{ $warning->strike }} · @endif{{ \App\Services\ProctoringTracker::LABELS[$warning->kind] ?? $warning->kind }}</li>
    @empty <li>Sin avisos registrados.</li> @endforelse</ul>
</x-filament::section>
@if ($attempt->finished_at)
<x-filament::section>
    <x-slot name="heading">Calificación del docente</x-slot>
    <form method="post" action="{{ route('attempts.grade', $attempt->id) }}">
        @csrf
        <label>Nota sobre 100 <x-filament::input.wrapper><x-filament::input type="number" min="0" max="100" name="grade" :value="$attempt->grade" required /></x-filament::input.wrapper></label>
        <label>Observaciones <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="feedback">{{ $attempt->feedback }}</textarea></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Guardar calificación</x-filament::button>
    </form>
</x-filament::section>
@endif
@endsection
