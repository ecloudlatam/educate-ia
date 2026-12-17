@if(isset($institution))<p class="text-lg font-medium">{{ $institution->name }}</p>@endif
@if (session('invite'))
<x-filament::section><label>Enlace para compartir con el estudiante
    <x-filament::input.wrapper><x-filament::input readonly value="{{ session('invite') }}" onclick="this.select()" /></x-filament::input.wrapper>
</label><p>Vence en 48 horas.</p></x-filament::section>
@endif
<div class="grid gap-4 lg:grid-cols-2">
@can('exams.manage')
<x-filament::section>
    <x-slot name="heading">Crear evaluación</x-slot>
    <form method="post" action="{{ route('exams.store') }}">
        @csrf
        <label>Título <x-filament::input.wrapper><x-filament::input name="title" required maxlength="150" value="{{ old('title') }}" /></x-filament::input.wrapper></label>
        <label>Temario <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="syllabus" required>{{ old('syllabus') }}</textarea></x-filament::input.wrapper></label>
        <label>Escenario <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="scenario" required>{{ old('scenario') }}</textarea></x-filament::input.wrapper></label>
        <label>Preguntas, una por línea <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="questions" required>{{ old('questions') }}</textarea></x-filament::input.wrapper></label>
        <label>Rúbrica <x-filament::input.wrapper><textarea class="block w-full border-none bg-transparent p-3 dark:text-white" name="rubric" required>{{ old('rubric') }}</textarea></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Crear evaluación</x-filament::button>
    </form>
</x-filament::section>
@endcan
@can('students.manage')
<x-filament::section>
    <x-slot name="heading">Registrar estudiante</x-slot>
    <form method="post" action="{{ route('students.store') }}" enctype="multipart/form-data">
        @csrf
        <label>Nombre <x-filament::input.wrapper><x-filament::input name="name" required maxlength="120" /></x-filament::input.wrapper></label>
        <label>Correo <x-filament::input.wrapper><x-filament::input name="email" type="email" required /></x-filament::input.wrapper></label>
        <label>Foto de referencia validada <x-filament::input.wrapper><x-filament::input name="reference" type="file" accept="image/jpeg,image/png" required /></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Registrar estudiante</x-filament::button>
    </form>
</x-filament::section>
@endcan
</div>
<x-filament::section>
    <x-slot name="heading">Evaluaciones</x-slot>
    @forelse ($exams as $exam)
        <article>
            <h3>{{ $exam->title }}</h3>
            @can('exams.manage')
            <form method="post" action="{{ route('exams.invite', $exam->id) }}">
                @csrf
                <label>Estudiante <x-filament::input.wrapper><x-filament::input.select name="student" required>
                    <option value="">Selecciona un estudiante</option>
                    @foreach ($students as $student)
                        <option value="{{ $student->id }}">{{ $student->name }} ({{ $student->email }})</option>
                    @endforeach
                </x-filament::input.select></x-filament::input.wrapper></label>
                <x-filament::button type="submit">Generar enlace</x-filament::button>
                @if (config('services.resend.key') && config('services.resend.from'))
                    <x-filament::button type="submit" formaction="{{ route('exams.email', $exam->id) }}">Enviar por correo</x-filament::button>
                @endif
            </form>
            @endcan
        </article>
    @empty
        <p>Aún no has creado evaluaciones.</p>
    @endforelse
</x-filament::section>
@can('attempts.review')
<x-filament::section>
    <x-slot name="heading">Intentos</x-slot>
    <ul>
    @foreach ($attempts as $attempt)
        <li><a href="{{ route('attempts.review', $attempt->id) }}">{{ $attempt->title }} · {{ $attempt->name }}</a>
            ({{ $attempt->finished_at ? 'finalizado' : 'pendiente' }})</li>
    @endforeach
    </ul>
</x-filament::section>
@endcan
