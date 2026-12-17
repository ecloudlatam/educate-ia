<x-filament::section>
    <x-slot name="heading">Crear institución</x-slot>
    <form method="post" action="{{ route('institutions.store') }}">
        @csrf
        <div class="space-y-4">
            <label>Nombre de la institución
                <x-filament::input.wrapper><x-filament::input name="institution" :value="old('institution')" required maxlength="255" /></x-filament::input.wrapper>
            </label>
            <label>Nombre del representante
                <x-filament::input.wrapper><x-filament::input name="name" :value="old('name')" required maxlength="120" /></x-filament::input.wrapper>
            </label>
            <label>Correo del representante
                <x-filament::input.wrapper><x-filament::input name="email" :value="old('email')" type="email" required maxlength="255" /></x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit">Crear y enviar invitación</x-filament::button>
        </div>
    </form>
</x-filament::section>

<x-filament::section>
    <x-slot name="heading">Instituciones registradas</x-slot>
    <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">Cada enlace dura 24 horas. Puedes reenviar una invitación un minuto después del último envío.</p>
    <ul class="divide-y divide-gray-200 dark:divide-gray-700">
    @forelse ($institutions as $institution)
        <li class="flex flex-wrap items-center justify-between gap-3 py-3">
            <div>
                <p class="font-medium">{{ $institution->name }}</p>
                @if ($institution->representative)
                    <p>{{ $institution->representative }} · {{ $institution->email }}</p>
                @endif
            </div>
            @if ($institution->pending_activation)
                <form method="post" action="{{ route('representatives.resend', $institution->representative_id) }}">
                    @csrf
                    <x-filament::badge color="warning">Pendiente de activación</x-filament::badge>
                    <x-filament::button type="submit" color="gray" size="sm">Reenviar invitación</x-filament::button>
                </form>
            @elseif ($institution->representative_id)
                <x-filament::badge color="success">Cuenta activa</x-filament::badge>
            @endif
        </li>
    @empty
        <li>Aún no hay instituciones.</li>
    @endforelse
    </ul>
</x-filament::section>
