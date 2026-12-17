@if(isset($institution))<p class="text-lg font-medium">{{ $institution->name }}</p>@endif
@if (session('invite'))
<section><label>Enlace para compartir con el estudiante
    <input readonly value="{{ session('invite') }}" onclick="this.select()">
</label><p>Vence en 48 horas.</p></section>
@endif
<div class="grid">
<section>
    <h2>Crear evaluación</h2>
    <form method="post" action="{{ route('exams.store') }}">
        @csrf
        <label>Título <input name="title" required maxlength="150" value="{{ old('title') }}"></label>
        <label>Temario <textarea name="syllabus" required>{{ old('syllabus') }}</textarea></label>
        <label>Escenario <textarea name="scenario" required>{{ old('scenario') }}</textarea></label>
        <label>Preguntas, una por línea <textarea name="questions" required>{{ old('questions') }}</textarea></label>
        <label>Rúbrica <textarea name="rubric" required>{{ old('rubric') }}</textarea></label>
        <button>Crear evaluación</button>
    </form>
</section>
<section>
    <h2>Registrar estudiante</h2>
    <form method="post" action="{{ route('students.store') }}" enctype="multipart/form-data">
        @csrf
        <label>Nombre <input name="name" required maxlength="120"></label>
        <label>Correo <input name="email" type="email" required></label>
        <label>Foto de referencia validada <input name="reference" type="file" accept="image/jpeg,image/png" required></label>
        <button>Registrar estudiante</button>
    </form>
</section>
</div>
<section>
    <h2>Evaluaciones</h2>
    @forelse ($exams as $exam)
        <article>
            <h3>{{ $exam->title }}</h3>
            <form method="post" action="{{ route('exams.invite', $exam->id) }}">
                @csrf
                <label>Estudiante <select name="student" required>
                    <option value="">Selecciona un estudiante</option>
                    @foreach ($students as $student)
                        <option value="{{ $student->id }}">{{ $student->name }} ({{ $student->email }})</option>
                    @endforeach
                </select></label>
                <button>Generar enlace</button>
                @if (config('services.resend.key') && config('services.resend.from'))
                    <button formaction="{{ route('exams.email', $exam->id) }}">Enviar por correo</button>
                @endif
            </form>
        </article>
    @empty
        <p>Aún no has creado evaluaciones.</p>
    @endforelse
</section>
<section>
    <h2>Intentos</h2>
    <ul>
    @foreach ($attempts as $attempt)
        <li><a href="{{ route('attempts.review', $attempt->id) }}">{{ $attempt->title }} · {{ $attempt->name }}</a>
            ({{ $attempt->finished_at ? 'finalizado' : 'pendiente' }})</li>
    @endforeach
    </ul>
</section>
