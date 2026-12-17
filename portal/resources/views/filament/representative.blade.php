@if(isset($institution))<p class="text-lg font-medium">{{ $institution->name }}</p>@endif
@can('teachers.manage')
<x-filament::section>
    <x-slot name="heading">Invitar docente</x-slot>
    <form method="post" action="{{ route('teachers.store') }}">
        @csrf
        <label>Nombre <x-filament::input.wrapper><x-filament::input name="name" value="{{ old('name') }}" required maxlength="120" /></x-filament::input.wrapper></label>
        <label>Correo <x-filament::input.wrapper><x-filament::input name="email" value="{{ old('email') }}" type="email" required maxlength="255" /></x-filament::input.wrapper></label>
        <label>Grupo opcional <x-filament::input.wrapper><x-filament::input name="teacher_group" maxlength="80" /></x-filament::input.wrapper></label>
        <p>El docente recibirá un correo para crear su contraseña en las próximas 24 horas.</p>
        <x-filament::button type="submit">Invitar docente</x-filament::button>
    </form>
</x-filament::section>
@endcan
<x-filament::section>
    <x-slot name="heading">Docentes</x-slot>
    <ul>
    @forelse ($teachers as $teacher)
        <li class="py-3">
        <strong>{{ $teacher->name }}</strong> · {{ $teacher->email }} · {{ $teacher->pending_activation ? 'Invitación pendiente' : 'Activo' }}
        @can('teachers.manage')
        <form method="post" class="flex items-center gap-3" action="{{ route('teachers.manage',$teacher) }}">@csrf
            <x-filament::input.wrapper><x-filament::input aria-label="Grupo" name="teacher_group" placeholder="Sin grupo" maxlength="80" :value="$teacher->teacher_group" /></x-filament::input.wrapper>
            <x-filament::button color="gray" type="submit">Guardar grupo</x-filament::button>
            @if($teacher->pending_activation)<x-filament::button type="submit" name="action" value="resend">Reenviar invitación</x-filament::button>@endif
        </form>
        @endcan
        </li>
    @empty
        <li>Aún no hay docentes registrados.</li>
    @endforelse
    </ul>
</x-filament::section>
