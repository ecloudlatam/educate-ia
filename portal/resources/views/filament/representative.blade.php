@if(isset($institution))<p class="text-lg font-medium">{{ $institution->name }}</p>@endif
<section>
    <h2>Crear cuenta docente</h2>
    <form method="post" action="{{ route('teachers.store') }}">
        @csrf
        <label>Nombre <input name="name" value="{{ old('name') }}" required maxlength="120"></label>
        <label>Correo <input name="email" value="{{ old('email') }}" type="email" required maxlength="255"></label>
        <label>Contraseña inicial <input name="password" type="password" autocomplete="new-password" minlength="12" required></label>
        <label>Confirma la contraseña <input name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required></label>
        <button>Crear cuenta docente</button>
    </form>
</section>
<section>
    <h2>Docentes</h2>
    <ul>
    @forelse ($teachers as $teacher)
        <li>{{ $teacher->name }} ({{ $teacher->email }})</li>
    @empty
        <li>Aún no hay docentes registrados.</li>
    @endforelse
    </ul>
</section>
