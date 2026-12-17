@if(isset($institution))<p class="text-lg font-medium">{{ $institution->name }}</p>@endif
<section>
    <h2>Crear institución</h2>
    <form method="post" action="{{ route('institutions.store') }}">
        @csrf
        <label>Nombre de la institución <input name="institution" value="{{ old('institution') }}" required maxlength="255"></label>
        <label>Nombre del representante <input name="name" value="{{ old('name') }}" required maxlength="120"></label>
        <label>Correo del representante <input name="email" value="{{ old('email') }}" type="email" required maxlength="255"></label>
        <label>Contraseña inicial <input name="password" type="password" autocomplete="new-password" minlength="12" required></label>
        <label>Confirma la contraseña <input name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required></label>
        <button>Crear institución y representante</button>
    </form>
</section>
<section>
    <h2>Instituciones registradas</h2>
    <ul>
    @forelse ($institutions as $institution)
        <li>{{ $institution->name }}@if ($institution->representative) · {{ $institution->representative }} ({{ $institution->email }})@endif</li>
    @empty
        <li>Aún no hay instituciones.</li>
    @endforelse
    </ul>
</section>
