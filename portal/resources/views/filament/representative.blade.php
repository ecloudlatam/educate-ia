@if(isset($institution))<p class="text-lg font-medium">{{ $institution->name }}</p>@endif
@can('teachers.manage')
<x-filament::section>
    <x-slot name="heading">Crear cuenta docente</x-slot>
    <form method="post" action="{{ route('teachers.store') }}">
        @csrf
        <label>Nombre <x-filament::input.wrapper><x-filament::input name="name" value="{{ old('name') }}" required maxlength="120" /></x-filament::input.wrapper></label>
        <label>Correo <x-filament::input.wrapper><x-filament::input name="email" value="{{ old('email') }}" type="email" required maxlength="255" /></x-filament::input.wrapper></label>
        <label>Contraseña inicial <x-filament::input.wrapper><x-filament::input name="password" type="password" autocomplete="new-password" minlength="12" required /></x-filament::input.wrapper></label>
        <label>Confirma la contraseña <x-filament::input.wrapper><x-filament::input name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required /></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Crear cuenta docente</x-filament::button>
    </form>
</x-filament::section>
@endcan
<x-filament::section>
    <x-slot name="heading">Docentes</x-slot>
    <ul>
    @forelse ($teachers as $teacher)
        <li>{{ $teacher->name }} ({{ $teacher->email }})</li>
    @empty
        <li>Aún no hay docentes registrados.</li>
    @endforelse
    </ul>
</x-filament::section>
