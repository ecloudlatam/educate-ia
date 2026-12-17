@extends('layout')
@section('content')
<a href="{{ route('dashboard') }}">Volver al panel</a>
<h1>{{ $attempt->title }}</h1>
<p>{{ $attempt->name }}</p>
<section>
    <h2>Rúbrica</h2><pre>{{ $attempt->rubric }}</pre>
</section>
<section>
    <h2>Respuestas</h2>
    @php($questions = json_decode($attempt->questions, true))
    @foreach ($answers as $answer)
        <h3>{{ $questions[$answer->position] }}</h3>
        <pre>{{ $answer->transcript ?? 'Transcripción pendiente.' }}</pre>
    @endforeach
    @if ($attempt->finished_at)
        <form method="post" action="{{ route('attempts.transcript', $attempt->id) }}">@csrf <button>Actualizar transcripciones</button></form>
    @endif
</section>
<section>
    <h2>Avisos de cámara</h2>
    <ul>@forelse ($warnings as $warning)
        <li>{{ date('H:i:s', $warning->observed_at) }} · {{ $warning->kind === 'out_of_frame' ? 'Fuera de encuadre' : 'Más de una persona' }}</li>
    @empty <li>Sin avisos registrados.</li> @endforelse</ul>
</section>
@if ($attempt->finished_at)
<section>
    <form method="post" action="{{ route('attempts.grade', $attempt->id) }}">
        @csrf
        <label>Nota sobre 100 <input type="number" min="0" max="100" name="grade" value="{{ $attempt->grade }}" required></label>
        <label>Observaciones <textarea name="feedback">{{ $attempt->feedback }}</textarea></label>
        <button>Guardar calificación</button>
    </form>
</section>
@endif
@endsection
